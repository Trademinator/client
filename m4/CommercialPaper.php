<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\{Config, Database, Ledger, Paths};
use Trademinator\Client\M2\CommercialState;

/** Copies confirmed available inventory into a separate simulation; never writes the real ledger. */
final class CommercialPaper
{
    public static function token(Config $config, array $snapshot, string $exchange): string
    {
        $dir = CommercialState::directory($config->dataDir);
        $file = $dir.'/paper-cycles.json';
        $cycles = CommercialState::read($file);
        $free = array_filter($snapshot['markets'], static fn(array $row): bool => $row['exchange'] === $exchange
            && $row['owned_by_this_instance'] && ($row['free_fallback'] ?? false));
        $hasAccount = false;
        if (is_file($config->dataDir.'/client.sqlite')) {
            $db = new Database($config->dataDir.'/client.sqlite', readOnly: true);
            $query = $db->pdo()->prepare('SELECT 1 FROM exchange_accounts WHERE exchange=? LIMIT 1');
            $query->execute([$exchange]); $hasAccount = (bool)$query->fetchColumn();
        }
        // Paper-only users retain their existing simulation even when funded credits expire.
        $mode = $free && $hasAccount && ($snapshot['ever_funded'] ?? false) ? 'funded_free' : 'regular';
        if (($cycles[$exchange]['mode'] ?? null) !== $mode) {
            $cycles[$exchange] = ['mode' => $mode, 'token' => $mode === 'funded_free' ? bin2hex(random_bytes(8)) : ''];
            Paths::atomicJson($file, $cycles);
        }
        return $cycles[$exchange]['token'];
    }
    public static function initialQuote(string $quote, object $feed, ?int $now = null): string
    {
        if ($quote === 'USD') { return '1000'; }
        $fx = $feed->conversion('USD', $quote);
        if ($fx === null && $quote === 'CAD' && method_exists($feed, 'initialCadConversion')) {
            $fx = $feed->initialCadConversion();
        }
        $now ??= (int)floor(microtime(true) * 1000);
        if (!is_array($fx) || !is_int($fx['observed_at_ms'] ?? null) || $fx['observed_at_ms'] > $now + 5000
            || $now - $fx['observed_at_ms'] > 86400000) { throw new RuntimeException('A current USD conversion is required for the initial paper balance.'); }
        return Decimal::mul('1000', Decimal::value($fx['rate'] ?? null, true));
    }
    public static function inventory(Config $config, string $exchange, array $symbols): ?array
    {
        $file = $config->dataDir.'/client.sqlite';
        if (!is_file($file)) { return null; }
        $db = new Database($file, readOnly: true);
        $pdo = $db->pdo();
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT * FROM exchange_accounts WHERE exchange=?'); $q->execute([$exchange]);
            $accounts = $q->fetchAll();
            if ($accounts === []) { return null; }
            if (count($accounts) !== 1) { throw new RuntimeException('Select one reconciled exchange account before creating funded paper fallback.'); }
            $account = $accounts[0];
            if ($account['reconciled_revision'] === null || $account['reconciled_revision'] !== $account['revision']
                || strtotime($account['reconciled_at'] ?? '') < time() - 300) { throw new RuntimeException('Funded paper fallback is waiting for current wallet reconciliation.'); }
            $observed = CommercialState::read(CommercialState::directory($config->dataDir).'/wallet-'.hash('sha256', $account['id']).'.json');
            if (($observed['account_id'] ?? null) !== $account['id'] || ($observed['revision'] ?? null) !== (int)$account['revision']
                || ($observed['at_ms'] ?? 0) < (time() - 300) * 1000) { throw new RuntimeException('Funded paper fallback is waiting for confirmed available balances.'); }
            $wallet = $observed['balances'];
            $balances = []; $lots = []; $ledger = new Ledger($db);
            foreach ($symbols as $symbol) {
                [$base, $quote] = explode('/', $symbol);
                foreach ([$base,$quote] as $currency) {
                    $entry = $wallet[$currency] ?? null;
                    if (!is_array($entry) || !isset($entry['free'])) { throw new RuntimeException('Confirmed available balances are required for funded paper fallback.'); }
                    $balances[$currency] = Decimal::value($entry['free']);
                }
                $left = $balances[$base];
                $q = $pdo->prepare('SELECT id, quote_currency FROM markets WHERE account_id=? AND base_currency=?');
                $q->execute([$account['id'], $base]);
                $pool = [];
                foreach ($q->fetchAll() as $market) {
                    foreach ($ledger->marketLots($market['id']) as $lot) { $pool[] = $lot + ['quote_currency' => $market['quote_currency']]; }
                }
                usort($pool, static fn(array $a,array $b): int => [$b['acquired_at'],$b['source_key']] <=> [$a['acquired_at'],$a['source_key']]);
                foreach ($pool as $lot) {
                    if (Decimal::cmp($left, '0') <= 0) { break; }
                    if ($lot['quote_currency'] !== $quote || $lot['unit_cost'] === null) { throw new RuntimeException('Acquisition cost must be confirmed in the fallback quote currency.'); }
                    $quantity = Decimal::min($left, $lot['quantity']);
                    $lots[] = ['symbol' => $symbol, 'quantity' => $quantity, 'unit_cost' => Decimal::value($lot['unit_cost'], true)];
                    $left = Decimal::sub($left, $quantity);
                }
                if (Decimal::cmp($left, '0') > 0) { throw new RuntimeException('Available inventory does not have complete acquisition costs.'); }
            }
            return ['balances' => $balances, 'opening_lots' => array_reverse($lots)];
        } finally { $pdo->rollBack(); }
    }
}
