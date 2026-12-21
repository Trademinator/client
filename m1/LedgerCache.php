<?php
declare(strict_types=1);

namespace Trademinator\Client\M1;

use Closure;
use WeakMap;
use Trademinator\Client\M3\{AccountingReplay,Numbers,Profit};

/** Bounded financial projections; never stores wallet readiness or checkpoints. */
final class LedgerCache
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_ENTRY_BYTES = 1024 * 1024;
    public const MAX_ENTRIES = 128;

    /** @var WeakMap<Database,self>|null Values must not retain their Database key. */
    private static ?WeakMap $connections = null;
    private static int $clock = 0;
    private array $entries = [];
    private int $bytes = 0;

    private static function version(Database $db, string $account): string
    {
        // Observer workers open query-only connections: no TEMP writes or
        // writer lock is needed there. External commits still invalidate reuse.
        if ($db->readOnly()) {
            return Numbers::json(['read-only',
                (int) $db->pdo()->query('PRAGMA main.data_version')->fetchColumn(), Profit::identity()]);
        }
        return (new AccountingReplay($db))->current($account);
    }

    public static function remember(Database $db, string $account, string $name, Closure $compute): array
    {
        if (strlen($account) + strlen($name) > 512) { return $compute(); }
        self::$connections ??= new WeakMap();
        $cache = self::$connections[$db] ??= new self();
        $key = $account . "\0" . $name;
        $version = self::version($db, $account);
        if (isset($cache->entries[$key]) && $cache->entries[$key]['version'] === $version) {
            $cache->entries[$key]['used'] = ++self::$clock;
            // Store strings rather than PHP array trees. Returned arrays are
            // independent, and serialized payload bytes have an enforceable cap.
            return unserialize($cache->entries[$key]['payload'], ['allowed_classes' => false]);
        }
        $cache->remove($key);
        $value = $compute(); // Exceptions must never create a cache entry.
        if (self::version($db, $account) !== $version) { return $value; }
        $budget = self::MAX_ENTRY_BYTES;
        if (!self::fits($value, $budget)) { return $value; }
        $payload = serialize($value);
        $size = strlen($payload);
        if ($size > self::MAX_ENTRY_BYTES) { return $value; }
        self::makeRoom($size);
        $cache->entries[$key] = ['version' => $version, 'payload' => $payload, 'used' => ++self::$clock];
        $cache->bytes += $size;
        return $value;
    }

    /** Conservative preflight avoids serializing a huge result merely to reject it. */
    private static function fits(mixed $value, int &$budget, int $depth = 0): bool
    {
        $budget -= 64;
        if ($budget < 0 || $depth > 64) { return false; }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $budget -= 64 + (is_string($key) ? strlen($key) : 24);
                if (!self::fits($item, $budget, $depth + 1)) { return false; }
            }
        } elseif (is_string($value)) {
            $budget -= strlen($value);
        } elseif (!is_scalar($value) && $value !== null) {
            return false;
        }
        return $budget >= 0;
    }

    private function remove(string $key): void
    {
        if (!isset($this->entries[$key])) { return; }
        $this->bytes -= strlen($this->entries[$key]['payload']);
        unset($this->entries[$key]);
    }

    private static function makeRoom(int $size): void
    {
        do {
            $bytes = 0; $entries = 0; $oldest = PHP_INT_MAX; $owner = null; $key = null;
            foreach (self::$connections as $cache) {
                $bytes += $cache->bytes; $entries += count($cache->entries);
                foreach ($cache->entries as $candidate => $entry) {
                    if ($entry['used'] < $oldest) {
                        $oldest = $entry['used']; $owner = $cache; $key = $candidate;
                    }
                }
            }
            if ($bytes + $size <= self::MAX_BYTES && $entries < self::MAX_ENTRIES) { return; }
            $owner->remove($key);
        } while (true);
    }

    /** Explicit reconstruction can require fresh calculations even for identical rows. */
    public static function forget(Database $db, ?string $account = null): void
    {
        if (self::$connections === null || !isset(self::$connections[$db])) { return; }
        if ($account === null) { unset(self::$connections[$db]); return; }
        $cache = self::$connections[$db];
        foreach (array_keys($cache->entries) as $key) {
            if (str_starts_with($key, $account . "\0")) { $cache->remove($key); }
        }
    }

    /** Aggregate bounds, with no account identifiers or financial values. */
    public static function usage(): array
    {
        $bytes = 0; $entries = 0;
        foreach (self::$connections ?? [] as $cache) {
            $bytes += $cache->bytes; $entries += count($cache->entries);
        }
        return ['bytes' => $bytes, 'entries' => $entries];
    }
}
