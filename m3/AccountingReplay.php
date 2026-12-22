<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;

/**
 * Connection-local proofs, stored in SQLite TEMP so savepoint/transaction rollback
 * also rolls back a successful replay marker. No history or wallet state is cached.
 */
final class AccountingReplay
{
    private const TABLE = 'm3_accounting_replay';

    public function __construct(private readonly Database $db) {}

    private function ensure(): void
    {
        $pdo = $this->db->pdo();
        // Installation itself may have been rolled back by the caller. Do not
        // remember its existence in PHP, where transaction rollback cannot reach it.
        if ($pdo->query("SELECT 1 FROM sqlite_temp_master WHERE type='table' AND name='" . self::TABLE . "'")->fetchColumn()) {
            return;
        }
        $this->db->transaction(function () use ($pdo): void {
            $pdo->exec('CREATE TEMP TABLE ' . self::TABLE . ' (
                account_id TEXT PRIMARY KEY, revision INTEGER NOT NULL DEFAULT 0,
                nonce TEXT NOT NULL DEFAULT (hex(randomblob(16))),
                built_key TEXT, preview_key TEXT, preview_state TEXT
            )');
            foreach (['exchange_accounts', 'markets', 'orders', 'operations', 'buys_vs_sells'] as $table) {
                $account = $table === 'exchange_accounts' ? 'id' : 'account_id';
                $columns = array_column($pdo->query('PRAGMA main.table_info(' . $table . ')')->fetchAll(), 'name');
                if ($table === 'exchange_accounts') {
                    // Fresh wallet/readiness observations are still checked on every sync.
                    $columns = array_diff($columns, ['wallet_balances_json', 'reconciled_revision', 'reconciled_at', 'updated_at', 'label']);
                }
                $changed = implode(' OR ', array_map(static fn(string $column): string =>
                    'NEW."' . $column . '" IS NOT OLD."' . $column . '"', $columns));
                $bump = static fn(string $row): string => 'INSERT INTO ' . self::TABLE . '(account_id,revision)
                    VALUES(' . $row . '.' . $account . ',1)
                    ON CONFLICT(account_id) DO UPDATE SET revision=revision+1,nonce=hex(randomblob(16));';
                $pdo->exec('CREATE TEMP TRIGGER ' . self::TABLE . '_' . $table . '_insert AFTER INSERT ON main.' . $table . '
                    BEGIN ' . $bump('NEW') . ' END');
                $pdo->exec('CREATE TEMP TRIGGER ' . self::TABLE . '_' . $table . '_update AFTER UPDATE ON main.' . $table . '
                    WHEN ' . $changed . ' BEGIN ' . $bump('OLD') . $bump('NEW') . ' END');
                $delete = $table === 'exchange_accounts'
                    ? 'DELETE FROM ' . self::TABLE . ' WHERE account_id=OLD.id;' : $bump('OLD');
                $pdo->exec('CREATE TEMP TRIGGER ' . self::TABLE . '_' . $table . '_delete AFTER DELETE ON main.' . $table . '
                    BEGIN ' . $delete . ' END');
            }
        });
    }

    private function row(string $account): array
    {
        $this->ensure();
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT OR IGNORE INTO temp.' . self::TABLE . '(account_id)
            SELECT id FROM main.exchange_accounts WHERE id=?')->execute([$account]);
        $query = $pdo->prepare('SELECT r.* FROM temp.' . self::TABLE . ' r
            JOIN main.exchange_accounts a ON a.id=r.account_id WHERE r.account_id=?');
        $query->execute([$account]);
        $row = $query->fetch();
        if (!$row) { throw new RuntimeException('Unknown accounting replay account.'); }
        // Another connection cannot fire our TEMP triggers. Its commit invalidates
        // these proofs even if it did not advance the application's financial revision.
        // PHP caches outlive a SQL rollback. A later, different write can reuse
        // the same revision number, but must never reuse that abandoned key.
        $row['key'] = Numbers::json([(int) $row['revision'], $row['nonce'],
            (int) $pdo->query('PRAGMA main.data_version')->fetchColumn(), Profit::identity(),FinancialSemantics::VERSION]);
        return $row;
    }

    public function current(string $account): string { return $this->row($account)['key']; }

    /** Call under the financial write transaction, so no external writer can race this decision. */
    public function rebuilt(string $account): bool
    {
        $row = $this->row($account);
        return $row['built_key'] === $row['key'];
    }

    public function forgetRebuild(string $account): void
    {
        $this->ensure();
        $this->db->pdo()->prepare('UPDATE temp.' . self::TABLE . ' SET built_key=NULL WHERE account_id=?')->execute([$account]);
    }

    public function rememberRebuild(string $account): void
    {
        $key = $this->current($account);
        $this->db->pdo()->prepare('UPDATE temp.' . self::TABLE . ' SET built_key=? WHERE account_id=?')->execute([$key, $account]);
    }

    public function previewMatches(string $account, string $key): bool
    {
        $row = $this->row($account);
        return $row['preview_key'] === $key && $row['preview_state'] === $row['key'];
    }

    public function rememberPreview(string $account, string $key, string $before): void
    {
        $this->db->transaction(function () use ($account, $key, $before): void {
            if ($this->current($account) !== $before) { return; }
            $this->db->pdo()->prepare('UPDATE temp.' . self::TABLE . ' SET preview_key=?,preview_state=? WHERE account_id=?')
                ->execute([$key, $before, $account]);
        });
    }

    /** Hash only this incoming batch, not the stored account history. No raw evidence is retained. */
    public static function previewKey(string $scope, array $batch, array $settings): string
    {
        $hash = hash_init('sha256');
        $append = static function (mixed $value) use ($hash): void {
            hash_update($hash, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) . "\n");
        };
        $append([$scope, $settings]);
        // Include exchange-specific validation evidence (for example Kraken
        // fork/posting checks), and conservatively include future batch fields.
        // These four observations are not inputs to inventory ingestion/replay.
        foreach ($batch as $field => $value) {
            if (in_array($field, ['at_ms', 'since_ms', 'balances', 'quotes'], true)) { continue; }
            $append([$field, is_array($value) ? count($value) : $value, is_array($value)]);
            if (is_array($value)) {
                foreach ($value as $key => $entry) { $append([$key, $entry]); }
            }
        }
        return hash_final($hash);
    }
}
