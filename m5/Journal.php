<?php

declare(strict_types=1);

namespace Trademinator\Client\M5;

use PDO;
use RuntimeException;
use Throwable;
use Trademinator\Client\M4\Decimal as D;

/**
 * Separate durable live-order outbox. Never opens the M1/M3 ledger or M4 paper DB.
 * A sending/cancelling state is committed BEFORE the corresponding remote call.
 */
final class Journal
{
    private PDO $db;

    public function __construct(string $directory)
    {
        if (is_link($directory)) { throw new RuntimeException('Live order directory cannot be a symlink.'); }
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cannot create private live-order directory.');
        }
        $path = $directory.'/live-orders.sqlite';
        if (is_link($path)) { throw new RuntimeException('Live order database cannot be a symlink.'); }
        $this->db = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        @chmod($path, 0600);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA synchronous=FULL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS live_orders (
            client_order_id TEXT PRIMARY KEY,
            idempotency_key TEXT NOT NULL UNIQUE,
            account_id TEXT NOT NULL,
            exchange TEXT NOT NULL,
            symbol TEXT NOT NULL,
            role TEXT NOT NULL,
            parent_key TEXT,
            status TEXT NOT NULL,
            intent TEXT NOT NULL,
            exchange_order_id TEXT,
            filled TEXT NOT NULL,
            created_at_ms INTEGER NOT NULL,
            updated_at_ms INTEGER NOT NULL
        )');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS live_order_exchange_id
            ON live_orders(account_id, exchange, symbol, exchange_order_id)
            WHERE exchange_order_id IS NOT NULL');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS live_order_backup_parent
            ON live_orders(parent_key) WHERE parent_key IS NOT NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS live_order_market
            ON live_orders(account_id, exchange, symbol, status)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS live_order_events (
            sequence INTEGER PRIMARY KEY AUTOINCREMENT,
            idempotency_key TEXT NOT NULL,
            event TEXT NOT NULL,
            details TEXT NOT NULL,
            observed_at_ms INTEGER NOT NULL
        )');
    }

    private function transaction(callable $action): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $value = $action();
            $this->db->exec('COMMIT');
            return $value;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private static function normalize(array $value): array
    {
        $required = ['idempotency_key', 'account_id', 'exchange', 'symbol', 'side', 'role', 'price', 'quantity', 'valid_until_ms'];
        $unknown = array_diff(array_keys($value), [...$required, 'parent_key']);
        if ($unknown !== [] || array_diff($required, array_keys($value)) !== []) {
            throw new RuntimeException('Incomplete or unknown live-order intent fields.');
        }
        if (!is_string($value['idempotency_key']) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $value['idempotency_key'])
            || !is_string($value['account_id']) || !preg_match('/^[A-Za-z0-9_-]{1,96}$/D', $value['account_id'])
            || !is_string($value['exchange']) || !preg_match('/^[a-z][a-z0-9]{1,40}$/D', $value['exchange'])
            || !is_string($value['symbol']) || !preg_match('/^[A-Z0-9]{1,16}\\/[A-Z0-9]{1,16}$/D', $value['symbol'])
            || !in_array($value['side'], ['buy', 'sell'], true)
            || !in_array($value['role'], ['main', 'backup'], true)
            || !is_int($value['valid_until_ms']) || $value['valid_until_ms'] <= 0) {
            throw new RuntimeException('Invalid live-order intent identity, side, role or expiry.');
        }
        $parent = $value['parent_key'] ?? null;
        if (($value['role'] === 'main' && $parent !== null)
            || ($value['role'] === 'backup' && (!is_string($parent) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $parent)))) {
            throw new RuntimeException('Backup must reference its Main idempotency key.');
        }
        return [
            'idempotency_key' => $value['idempotency_key'], 'account_id' => $value['account_id'],
            'exchange' => $value['exchange'], 'symbol' => $value['symbol'],
            'side' => $value['side'], 'role' => $value['role'], 'parent_key' => $parent,
            'price' => D::value($value['price'], true), 'quantity' => D::value($value['quantity'], true),
            'valid_until_ms' => $value['valid_until_ms'],
        ];
    }

    private function row(string $key): ?array
    {
        $query = $this->db->prepare('SELECT * FROM live_orders WHERE idempotency_key=?');
        $query->execute([$key]);
        $row = $query->fetch();
        if ($row === false) { return null; }
        $row['intent'] = json_decode($row['intent'], true, 32, JSON_THROW_ON_ERROR);
        return $row;
    }

    public function get(string $key): array
    {
        return $this->row($key) ?? throw new RuntimeException('Unknown live-order idempotency key.');
    }

    private function event(string $key, string $name, array $details, int $nowMs): void
    {
        $query = $this->db->prepare('INSERT INTO live_order_events(idempotency_key,event,details,observed_at_ms) VALUES(?,?,?,?)');
        $query->execute([$key, $name, json_encode($details, JSON_THROW_ON_ERROR), $nowMs]);
    }

    /** Reserve at most a Main and its dependent Backup per market/evaluation. */
    public function reserve(array $value, int $nowMs): array
    {
        $intent = self::normalize($value);
        if ($intent['valid_until_ms'] <= $nowMs) { throw new RuntimeException('Refusing expired live-order intent.'); }
        return $this->transaction(function () use ($intent, $nowMs): array {
            $key = $intent['idempotency_key'];
            $existing = $this->row($key);
            if ($existing !== null) {
                if ($existing['intent'] !== $intent) { throw new RuntimeException('Idempotency-key collision with different order details.'); }
                return $existing;
            }
            $status = 'ready';
            $q = $this->db->prepare("SELECT * FROM live_orders WHERE account_id=? AND exchange=? AND symbol=?
                AND status IN ('ready','waiting_main','submitting','unknown','open','partially_filled','cancelling','cancel_unknown')");
            $q->execute([$intent['account_id'], $intent['exchange'], $intent['symbol']]);
            $active = $q->fetchAll();
            if ($intent['role'] === 'main') {
                if ($active !== []) { throw new RuntimeException('Market has an active or uncertain order; reconcile first.'); }
            } else {
                $parent = $this->row($intent['parent_key']);
                if ($parent === null || $parent['intent']['role'] !== 'main'
                    || $parent['account_id'] !== $intent['account_id']
                    || $parent['exchange'] !== $intent['exchange']
                    || $parent['symbol'] !== $intent['symbol']
                    || $parent['intent']['side'] !== $intent['side']
                    || in_array($parent['status'], ['cancelled', 'rejected', 'expired'], true)) {
                    throw new RuntimeException('Backup requires a matching non-rejected Main order.');
                }
                $cmp = D::cmp($intent['price'], $parent['intent']['price']);
                if (($intent['side'] === 'buy' && $cmp >= 0) || ($intent['side'] === 'sell' && $cmp <= 0)) {
                    throw new RuntimeException('Backup price must improve the averaging price.');
                }
                foreach ($active as $row) {
                    if ($row['idempotency_key'] !== $intent['parent_key']) {
                        throw new RuntimeException('Another live order already occupies this market.');
                    }
                }
                $status = $parent['status'] === 'filled' ? 'ready' : 'waiting_main';
            }
            $clientId = 'tm-'.substr(hash('sha256', implode("\0", [
                $intent['account_id'], $intent['exchange'], $intent['symbol'], $key,
            ])), 0, 32);
            $q = $this->db->prepare('INSERT INTO live_orders
                (client_order_id,idempotency_key,account_id,exchange,symbol,role,parent_key,status,intent,exchange_order_id,filled,created_at_ms,updated_at_ms)
                VALUES(?,?,?,?,?,?,?,?,?,NULL,?,?,?)');
            $q->execute([$clientId, $key, $intent['account_id'], $intent['exchange'], $intent['symbol'],
                $intent['role'], $intent['parent_key'], $status, json_encode($intent, JSON_THROW_ON_ERROR),
                '0', $nowMs, $nowMs]);
            $this->event($key, 'reserved', ['status'=>$status, 'client_order_id'=>$clientId, 'intent'=>$intent], $nowMs);
            return $this->get($key);
        });
    }

    /** Atomic compare-and-set claim: a second worker can never transmit again. */
    public function transition(string $key, array $from, string $to, string $reason, int $nowMs): ?array
    {
        return $this->transaction(function () use ($key, $from, $to, $reason, $nowMs): ?array {
            $row = $this->get($key);
            if (!in_array($row['status'], $from, true)) { return null; }
            if ($to === 'submitting' && $row['parent_key'] !== null) {
                if ($this->get($row['parent_key'])['status'] !== 'filled') {
                    throw new RuntimeException('Backup cannot be submitted before Main is fully filled.');
                }
            }
            $q = $this->db->prepare('UPDATE live_orders SET status=?,updated_at_ms=? WHERE idempotency_key=?');
            $q->execute([$to, $nowMs, $key]);
            $this->event($key, $reason, ['from'=>$row['status'], 'to'=>$to], $nowMs);
            return $this->get($key);
        });
    }

    /** An absence/timeout is never evidence that a remote write did not happen. */
    public function uncertain(string $key, string $reason, int $nowMs): array
    {
        $state = $this->get($key)['status'];
        $target = $state === 'cancelling' ? 'cancel_unknown' : 'unknown';
        return $this->transition($key, ['submitting', 'cancelling', 'open', 'partially_filled'], $target, $reason, $nowMs)
            ?? $this->get($key);
    }

    /** Accept only an authoritative, identity-matching, monotonic order snapshot. */
    public function observe(string $key, array $snapshot, int $nowMs): array
    {
        return $this->transaction(function () use ($key, $snapshot, $nowMs): array {
            $row = $this->get($key);
            $intent = $row['intent'];
            if (($snapshot['client_order_id'] ?? null) !== $row['client_order_id']
                || !is_string($snapshot['exchange_order_id'] ?? null) || $snapshot['exchange_order_id'] === ''
                || ($snapshot['symbol'] ?? null) !== $intent['symbol']
                || ($snapshot['side'] ?? null) !== $intent['side']
                || !isset($snapshot['price'], $snapshot['quantity'], $snapshot['filled'], $snapshot['status'])) {
                throw new RuntimeException('Exchange snapshot is missing or mismatches order identity.');
            }
            $price = D::value($snapshot['price'], true);
            $quantity = D::value($snapshot['quantity'], true);
            $filled = D::value($snapshot['filled']);
            $state = $snapshot['status'];
            if (D::cmp($price, $intent['price']) !== 0 || D::cmp($quantity, $intent['quantity']) !== 0
                || D::cmp($filled, '0') < 0 || D::cmp($filled, $quantity) > 0
                || D::cmp($filled, $row['filled']) < 0
                || !in_array($state, ['open', 'partially_filled', 'filled', 'cancelled', 'rejected', 'expired'], true)
                || ($state === 'filled' && D::cmp($filled, $quantity) !== 0)
                || ($state === 'open' && D::cmp($filled, $quantity) >= 0)
                || ($state === 'partially_filled' && (D::cmp($filled, '0') <= 0 || D::cmp($filled, $quantity) >= 0))
                || ($row['exchange_order_id'] !== null && $row['exchange_order_id'] !== $snapshot['exchange_order_id'])) {
                throw new RuntimeException('Exchange snapshot violates live-order amount, status or monotonicity.');
            }
            if ($state === 'open' && D::cmp($filled, '0') > 0) { $state = 'partially_filled'; }
            // A live readback may race a cancellation already accepted by the exchange.
            // Only authoritative terminal evidence clears an in-flight cancellation.
            if (in_array($row['status'], ['cancelling', 'cancel_unknown'], true)
                && in_array($state, ['open', 'partially_filled'], true)) { $state = 'cancel_unknown'; }
            if (in_array($row['status'], ['filled', 'cancelled', 'rejected', 'expired'], true)) {
                if ($row['status'] !== $state || D::cmp($row['filled'], $filled) !== 0) {
                    throw new RuntimeException('Exchange snapshot contradicts a terminal order.');
                }
                return $row;
            }
            $q = $this->db->prepare('UPDATE live_orders SET status=?,filled=?,exchange_order_id=?,updated_at_ms=? WHERE idempotency_key=?');
            $q->execute([$state, $filled, $snapshot['exchange_order_id'], $nowMs, $key]);
            $this->event($key, 'exchange_observed', [
                'status'=>$state, 'filled'=>$filled, 'exchange_order_id'=>$snapshot['exchange_order_id'],
            ], $nowMs);
            if ($state === 'filled' && $row['role'] === 'main') {
                $q = $this->db->prepare("SELECT idempotency_key,intent FROM live_orders WHERE parent_key=? AND status='waiting_main'");
                $q->execute([$key]);
                foreach ($q->fetchAll() as $backup) {
                    $expiry = json_decode($backup['intent'], true, 32, JSON_THROW_ON_ERROR)['valid_until_ms'];
                    $next = $expiry > $nowMs ? 'ready' : 'expired';
                    $update = $this->db->prepare('UPDATE live_orders SET status=?,updated_at_ms=? WHERE idempotency_key=?');
                    $update->execute([$next, $nowMs, $backup['idempotency_key']]);
                    $this->event($backup['idempotency_key'], 'main_filled_'.$next, ['parent_key'=>$key], $nowMs);
                }
            }
            return $this->get($key);
        });
    }

    /** All these states retain a possible remote order and must block replacements. */
    public function recoverable(): array
    {
        return $this->db->query("SELECT idempotency_key FROM live_orders
            WHERE status IN ('submitting','unknown','open','partially_filled','cancelling','cancel_unknown')
            ORDER BY created_at_ms,idempotency_key LIMIT 1000")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function events(string $key): array
    {
        $q = $this->db->prepare('SELECT sequence,event,details,observed_at_ms FROM live_order_events WHERE idempotency_key=? ORDER BY sequence');
        $q->execute([$key]);
        return $q->fetchAll();
    }
}
