<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;

/** Durable transfer classifications and proposals, independent of the financial ledger. */
final class TransferReviews
{
    private const REASONS = ['bitso_user_transfer_route', 'ndax_transfer_reference', 'coinbase_off_blockchain',
        'exchange_internal_flag', 'supported_exchange_without_external_evidence'];
    private const EVIDENCE = ['exchange_supports_user_transfers', 'internal_flag', 'peer_route',
        'counterparty_present', 'external_evidence_present'];

    public function __construct(private Database $db) {}

    /** Observe before financial validation, which can fail or roll back for missing history. */
    public function observe(string $account, array $batch): void
    {
        if (($batch['complete'] ?? false) !== true || (empty($batch['transfer_labels']) && empty($batch['ndax_cad_tickets']))) { return; }
        $q = $this->db->pdo()->prepare('SELECT exchange FROM exchange_accounts WHERE id=?');
        $q->execute([$account]);
        $exchange = $q->fetchColumn();
        if (!is_string($exchange) || !MovementClassifier::supportsUserTransfers($exchange)) { return; }
        $this->db->transaction(function () use ($account, $batch, $exchange): void {
            foreach ($batch['operations'] ?? [] as $op) {
                $proposal = $batch['transfer_labels'][$op['id']] ?? null;
                $kind = $op['kind'] ?? null;
                $ticket = $exchange === 'ndax' && $kind === 'deposit' && ($op['currency'] ?? null) === 'CAD'
                    && !isset($op['ndax_transfer']) && ($batch['ndax_cad_tickets'][$op['id']] ?? false) === true;
                if ($proposal === null && !$ticket) { continue; }
                if (!in_array($kind, ['deposit','withdrawal'], true)) { throw new RuntimeException('Invalid transfer label evidence.'); }
                $label = $proposal === null ? null : self::safeLabel($proposal, $kind);
                if ($label !== null && $label['status'] === 'confirmed'
                    && (strtolower($exchange) !== 'bitso' || $label['reason'] !== 'bitso_user_transfer_route'
                        || !$label['evidence']['peer_route'])) {
                    throw new RuntimeException('Invalid transfer label evidence.');
                }
                // Normalize::operation prefixes an already validated exchange ID;
                // its full length can exceed the 200-byte raw-ID limit.
                $identity = $op['id'];
                if (!is_string($identity) || !str_starts_with($identity, $kind.':')) {
                    throw new RuntimeException('Invalid transfer label identity.');
                }
                Normalize::id(substr($identity, strlen($kind) + 1));
                $currency = Normalize::currency($op['currency'] ?? null);
                $amount = Numbers::decimal($op['amount'] ?? null);
                if (bccomp($amount, '0', 24) <= 0) { throw new RuntimeException('Invalid transfer label amount.'); }
                $at = Normalize::timestamp($op);
                $fingerprint = hash('sha256', Numbers::json([$identity, $kind, $currency, $amount,
                    Normalize::fees($op), $at]));
                $previous = (new ReviewArchive($this->db))->transfer($account, $identity);
                if ($previous !== false && $previous['financial_fingerprint'] !== $fingerprint) {
                    throw new RuntimeException('Conflicting transfer financial evidence.');
                }
                if ($label === null) {
                    // Retire only the old absence-of-routing guess, preserving its audit record.
                    if ($previous && $previous['status'] === 'pending_confirmation'
                        && $previous['reason'] === 'supported_exchange_without_external_evidence') {
                        $this->db->pdo()->prepare("UPDATE transfer_labels SET status='superseded',reason='ndax_cad_deposit_ticket',updated_at=? WHERE id=?")
                            ->execute([gmdate('c'), $previous['id']]);
                    }
                    continue;
                }
                $evidence = Numbers::json($label['evidence']);
                if ($previous !== false) {
                    // Fresh native evidence can confirm an old suggestion. Never downgrade
                    // an established classification or overwrite a human explanation.
                    if (($previous['status'] === 'pending_confirmation' || ($exchange === 'ndax'
                        && $previous['status'] === 'superseded' && $previous['reason'] === 'ndax_cad_deposit_ticket'))
                        && ($previous['status'] !== $label['status'] || $previous['reason'] !== $label['reason']
                            || $previous['evidence_json'] !== $evidence)) {
                        (new ReviewArchive($this->db))->activate('transfer_labels',$previous);
                        $this->db->pdo()->prepare('UPDATE transfer_labels SET status=?,reason=?,evidence_json=?,updated_at=? WHERE id=?')
                            ->execute([$label['status'], $label['reason'], $evidence, gmdate('c'), $previous['id']]);
                    }
                    continue;
                }
                $now = gmdate('c');
                $this->db->pdo()->prepare('INSERT INTO transfer_labels(id,account_id,exchange_operation_id,kind,currency,amount,occurred_at,financial_fingerprint,label,status,reason,evidence_json,first_observed_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([hash('sha256', Numbers::json([$account, $identity])), $account, $identity, $kind, $currency,
                        $amount, Numbers::iso($at), $fingerprint, $label['label'], $label['status'], $label['reason'], $evidence, $now, $now]);
            }
        });
    }

    /** A bounded, redacted projection for today's CLI and the future user interfaces. */
    public function pending(string $account, int $limit = 100): array
    {
        return $this->projection($account, 'pending_confirmation', $limit);
    }

    /** Acknowledges an observed credit only. Never infer its origin or edit financial records. */
    public function acknowledgeNdax(string $account, string $ref): array
    {
        $q=$this->db->pdo()->prepare("UPDATE transfer_labels SET status='explained',reason='ndax_receipt_origin_unknown',updated_at=?
            WHERE id=? AND account_id=? AND kind='deposit' AND status='pending_confirmation'
            AND reason='ndax_transfer_reference' AND exchange_operation_id LIKE 'deposit:ndax-transfer:%'
            AND EXISTS (SELECT 1 FROM exchange_accounts WHERE id=? AND exchange='ndax')");
        $q->execute([gmdate('c'),$ref,$account,$account]);
        if ($q->rowCount()!==1) { throw new RuntimeException('Pending NDAX receipt required.'); }
        return ['ref'=>$ref,'receipt_acknowledged'=>true,'origin'=>'unknown','financial_records_changed'=>false];
    }

    public function confirmed(string $account, int $limit = 100): array
    {
        return $this->projection($account, 'confirmed', $limit);
    }

    private function projection(string $account, string $status, int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        if ($status === 'confirmed') {
            $history=(new ReviewArchive($this->db))->confirmedTransfers($account,$limit);
            $count=$history['count'];$rows=$history['rows'];
        } else {
            // Unresolved reviews cannot enter the archive; readiness always reads live state.
            $q = $this->db->pdo()->prepare('SELECT COUNT(*) FROM transfer_labels WHERE account_id=? AND status=?');
            $q->execute([$account, $status]);
            $count = (int) $q->fetchColumn();
            $q = $this->db->pdo()->prepare('SELECT * FROM transfer_labels WHERE account_id=? AND status=? ORDER BY occurred_at,id LIMIT '.$limit);
            $q->execute([$account, $status]);$rows=$q->fetchAll();
        }
        $items = [];
        foreach ($rows as $row) {
            $safe = self::safeLabel(['label' => $row['label'], 'status' => $row['status'],
                'reason' => $row['reason'], 'evidence' => Numbers::decode($row['evidence_json'])], $row['kind']);
            $items[] = ['ref' => $row['id'], 'kind' => $row['kind'], 'currency' => $row['currency'],
                'amount' => $row['amount'], 'occurred_at' => $row['occurred_at']] + $safe;
        }
        return ['count' => $count, 'items' => $items, 'truncated' => $count > count($items)];
    }

    private static function safeLabel(array $proposal, string $kind): array
    {
        if (($proposal['label'] ?? null) !== 'user_'.$kind
            || !in_array($proposal['status'] ?? null, ['pending_confirmation', 'confirmed'], true)
            || !in_array($proposal['reason'] ?? null, self::REASONS, true) || !is_array($proposal['evidence'] ?? null)) {
            throw new RuntimeException('Invalid transfer label evidence.');
        }
        $evidence = [];
        foreach (self::EVIDENCE as $key) {
            if (!is_bool($proposal['evidence'][$key] ?? null)) { throw new RuntimeException('Invalid transfer label evidence.'); }
            $evidence[$key] = $proposal['evidence'][$key];
        }
        if (!$evidence['exchange_supports_user_transfers'] || $evidence['external_evidence_present']) {
            throw new RuntimeException('Invalid transfer label evidence.');
        }
        return ['label' => 'user_'.$kind, 'status' => $proposal['status'], 'reason' => $proposal['reason'], 'evidence' => $evidence];
    }
}
