<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;

final class Reconciler
{
    private Accounting $accounting;
    private Ledger $ledger;
    private array $inventoryPreviews = [];
    private string $previewScope;
    public function __construct(private Database $db)
    {
        $this->accounting = new Accounting($db);
        $this->ledger = new Ledger($db);
        $this->previewScope = bin2hex(random_bytes(16));
    }
    public function assertScope(Database $database): void
    {
        if ($this->db !== $database) { throw new RuntimeException('Financial reconciler belongs to another ledger.'); }
    }
    public function invalidate(string $account, ?string $expectedGeneration = null): string
    {
        $generation = FinancialGeneration::advance($this->db, $account, $expectedGeneration);
        $this->accounting->execute('UPDATE exchange_accounts SET reconciled_revision=NULL,reconciled_at=NULL WHERE id=?', [$account]);
        return $generation;
    }
    public function context(string $account, array $settings): array
    {
        $row = $this->accounting->rows('SELECT * FROM exchange_accounts WHERE id=?', [$account])[0] ?? throw new RuntimeException('Unknown exchange account.');
        $baseline = Numbers::decode($row['hard_t0_json']);
        $since = max($settings['history_since_ms'], isset($baseline['cutoff_ms']) ? (int)$baseline['cutoff_ms'] + 1 : 0);
        $orders = [];
        foreach ($this->accounting->rows("SELECT * FROM orders WHERE account_id=? AND status IN ('open','partially_filled')", [$account]) as $order) {
            $meta = Numbers::decode($order['metadata_json']);
            if (($meta['m3']['submission'] ?? 'confirmed') === 'uncertain') {
                continue;
            }
            $market = $this->accounting->rows('SELECT symbol FROM markets WHERE id=?', [$order['market_id']])[0];
            $orders[$order['exchange_order_id']] = $market['symbol'];
        }
        return ['since_ms' => $since,'known_orders' => $orders,'symbols' => array_column($this->accounting->rows('SELECT symbol FROM markets WHERE account_id=?', [$account]), 'symbol')];
    }
    /** Only reuse a completed NDAX order when the fresh account scan reproduces every fill. */
    public function matchingFill(string $account, string $id, string $symbol, array $observed): ?array
    {
        if (!$observed) { return null; }
        $row = $this->accounting->rows("SELECT o.* FROM orders o
            JOIN markets m ON m.id=o.market_id AND m.account_id=o.account_id
            WHERE o.account_id=? AND o.exchange_order_id=? AND m.symbol=? AND o.status='filled'",
            [$account, $id, $symbol])[0] ?? null;
        if (!$row || bccomp($row['quantity'], $row['filled_quantity'], 24) !== 0) { return null; }
        $meta = Numbers::decode($row['metadata_json'])['m3'] ?? [];
        $fills = $meta['fills'] ?? [];
        if (($meta['submission'] ?? null) !== 'confirmed' || count($fills) !== count($observed)) { return null; }
        foreach ($observed as $trade) {
            if (($fills[$trade['id']] ?? null) !== $trade || $trade['side'] !== $row['side']
                || $trade['order'] !== $id || $trade['symbol'] !== $symbol) { return null; }
            unset($fills[$trade['id']]);
        }
        return ['id'=>$id, 'symbol'=>$symbol, 'side'=>$row['side'], 'type'=>$row['order_type'],
            'status'=>'filled', 'amount'=>$row['quantity'], 'filled'=>$row['filled_quantity'],
            'price'=>$row['price'], 'cost'=>$row['cost_amount'], 'timestamp'=>Numbers::ms($row['occurred_at']),
            'client_order_id'=>$meta['client_order_id'] ?? null];
    }

    /** Disposable validation excludes historical checkpoints and unrelated, proven
     * independent currency components. Recovery snapshots remain unchanged. */
    private function inventorySnapshot(string $account,array $batch):array
    {
        return $this->db->transaction(function()use($account,$batch):array {
            $ids=(new ReplayScope($this->db))->previewMarkets($account,$batch);
            if ($ids===null) { return $this->ledger->accountSnapshot($account,isset($batch['movement_input'])); }
            $quoted=implode(',',array_map($this->db->pdo()->quote(...),$ids));
            $snapshot=['account'=>$this->accounting->rows('SELECT * FROM exchange_accounts WHERE id=?',[$account])[0]];
            foreach (['markets','orders','operations','buys_vs_sells','signal_decisions','checkpoints'] as $table) {
                if (in_array($table,['signal_decisions','checkpoints'],true)) { $snapshot[$table]=[];continue; }
                $scope=$table==='markets'?'id': 'market_id';
                $filter=$scope.' IN ('.$quoted.')';
                if ($table==='operations') { $filter='currency IN (SELECT base_currency FROM markets WHERE id IN ('.$quoted.') UNION SELECT quote_currency FROM markets WHERE id IN ('.$quoted.'))'; }
                $snapshot[$table]=$this->accounting->rows('SELECT * FROM '.$table.' WHERE account_id=? AND '.$filter.' ORDER BY id',[$account]);
            }
            return $snapshot;
        });
    }

    /** Quantity attribution is independent of prices; reject it before expensive public lookups. */
    public function validateInventory(string $account, array $batch, array $settings): void
    {
        if (($batch['complete'] ?? false) !== true) { throw new RuntimeException('Incomplete exchange snapshot.'); }
        $batch=(new MovementDecisions($this->db))->prepare($account,$batch);
        $this->reviewUnclassifiedMovements($account, $batch);
        $replay = new AccountingReplay($this->db);
        $key = AccountingReplay::previewKey($this->previewScope, $batch, $settings);
        $before = $replay->current($account);
        if ($replay->previewMatches($account, $key)) {
            (new MovementReviews($this->db))->resolveInventoryGaps($account);
            $this->inventoryPreviews[$account] = [
                'path' => $this->inventoryPreviews[$account]['path'] ?? null, 'status' => 'passed',
                'stage' => 'unchanged', 'reused' => true, 'started_at_ms' => (int) floor(microtime(true) * 1000),
                'finished_at_ms' => (int) floor(microtime(true) * 1000)];
            return;
        }
        $preview = null;
        $this->inventoryPreviews[$account] = ['path' => null, 'status' => 'running',
            'stage' => 'open', 'started_at_ms' => (int)floor(microtime(true) * 1000),
            'finished_at_ms' => null];
        $passed = false;
        try {
            $preview = new InventoryPreview($this->db, $account);
            $this->inventoryPreviews[$account]['path'] = $preview->path;
            $this->inventoryPreviews[$account]['stage'] = 'copy_account';
            $copy = $preview->database();
            (new Ledger($copy))->restoreAccountSnapshot($this->inventorySnapshot($account,$batch));
            $accounting = new Accounting($copy);
            $this->inventoryPreviews[$account]['stage'] = 'ingest';
            $accounting->ingest($account, $batch, $settings);
            $this->inventoryPreviews[$account]['stage'] = 'rebuild';
            $accounting->rebuild($account);
            $this->inventoryPreviews[$account]['stage'] = 'resolve_reviews';
            (new MovementReviews($this->db))->resolveInventoryGaps($account);
            $passed = true;
            $this->inventoryPreviews[$account]['stage'] = 'complete';
            $replay->rememberPreview($account, $key, $before);
        } catch (InventoryEvidenceError $error) {
            // Keep the unresolved source for review outside the disposable ledger.
            (new MovementReviews($this->db))->observeInventoryGap($account, $error);
            throw $error;
        } finally {
            $this->inventoryPreviews[$account]['status'] = $passed ? 'passed' : 'failed';
            $this->inventoryPreviews[$account]['finished_at_ms'] = (int)floor(microtime(true) * 1000);
            unset($accounting, $copy);
            $preview?->close();
        }
    }
    public function inventoryPreview(string $account): ?array { return $this->inventoryPreviews[$account] ?? null; }
    public function apply(string $account, array $batch, array $settings): array
    {
        $generation = $this->invalidate($account);
        if (($batch['complete'] ?? false) !== true) {
            throw new RuntimeException('Incomplete exchange snapshot.');
        }
        $batch=(new MovementDecisions($this->db))->prepare($account,$batch);
        // An observation is useful to review even if financial ingestion below rolls back.
        (new TransferReviews($this->db))->observe($account, $batch);
        $this->reviewUnclassifiedMovements($account, $batch);
        try {
            $result = $this->db->transaction(function () use ($account, $batch, $settings): array {
                $this->accounting->ingest($account, $batch, $settings);
                foreach ($this->accounting->rows('SELECT * FROM markets WHERE account_id=?', [$account]) as $market) {
                    $definition = $batch['markets'][$market['symbol']] ?? null;
                    if (is_array($definition)) {
                        $quantity = Numbers::decimal($definition['limits']['amount']['min'] ?? '0');
                        $notional = Numbers::decimal($definition['limits']['cost']['min'] ?? '0');
                        if ($quantity !== $market['min_quantity'] || $notional !== $market['min_notional']) {
                            $this->accounting->execute('UPDATE markets SET min_quantity=?,min_notional=? WHERE id=?', [$quantity,$notional,$market['id']]);
                            $this->accounting->touch($account, $market['id']);
                        }
                    }
                }
                $this->accounting->rebuildIfChanged($account);
                // Resolve only a unique explicit clientOrderId match. Silence is never evidence of rejection.
                foreach ($this->accounting->rows("SELECT * FROM orders WHERE account_id=? AND json_extract(metadata_json,'$.m3.submission')='uncertain'", [$account]) as $intent) {
                    $meta = Numbers::decode($intent['metadata_json']);
                    if (($meta['m3']['submission'] ?? '') !== 'uncertain') {
                        continue;
                    }
                    $matches = array_filter($batch['orders'], static fn ($o) => $o['client_order_id'] !== null && $o['client_order_id'] === ($meta['m3']['client_order_id'] ?? null));
                    if (count($matches) === 1) {
                        $confirmed = array_values($matches)[0];
                        $meta['m3']['submission'] = 'resolved';
                        $meta['m3']['resolved_exchange_order_id'] = $confirmed['id'];
                        $this->accounting->execute("UPDATE orders SET status='cancelled',metadata_json=? WHERE id=?", [Numbers::json($meta),$intent['id']]);
                        $this->accounting->touch($account, $intent['market_id']);
                    }
                }
                $totals = array_map(static fn ($b) => $b['total'], $batch['balances']);
                $expected = $this->ledger->expectedBalances($account);
                $actual = Ledger::normalizeBalances($totals);
                $discrepancies = [];
                foreach (array_unique(array_merge(array_keys($expected), array_keys($actual))) as $currency) {
                    if (bccomp($expected[$currency] ?? '0', $actual[$currency] ?? '0', 24) !== 0) {
                        $discrepancies[$currency] = BalanceResidual::describe($currency,$expected[$currency]??'0',$actual[$currency]??'0',$batch);
                    }
                }
                if ($discrepancies !== []) {
                    if (!empty($batch['operator_confirmed_postings'])) {
                        throw new RuntimeException('Reviewed movements do not reconcile the wallet.');
                    }
                    return ['reconciled' => false,'discrepancies' => $discrepancies];
                }
                $this->ledger->reconcileAccount($account, $totals);
                foreach ($this->accounting->rows('SELECT id FROM markets WHERE account_id=?', [$account]) as $market) {
                    $state = $this->ledger->marketState($market['id']);
                    if ($state['open_orders'] === 0 && !$state['dust'] && $state['acquisition_cost_known'] && bccomp($state['unmatched_sell_quantity'], '0', 24) === 0) {
                        $this->ledger->createCheckpoint($market['id']);
                    }
                }
                if (!$this->ledger->accountState($account)['financial_semantics_current']) {
                    return ['reconciled'=>false,'discrepancies'=>[],'review_required'=>'financial_semantics_review_required'];
                }
                return ['reconciled' => true,'discrepancies' => []];
            });
        } catch (InventoryEvidenceError $error) {
            // Financial ingestion has rolled back; the review must survive it.
            (new MovementReviews($this->db))->observeInventoryGap($account, $error);
            throw $error;
        }
        (new MovementReviews($this->db))->resolveInventoryGaps($account);
        return $result + ['at_ms' => $batch['at_ms'],'balances' => $batch['balances'], 'invalidation_generation' => $generation];
    }
    private function reviewUnclassifiedMovements(string $account, array $batch): void
    {
        foreach ((new MovementReviews($this->db))->observeLedgerMovements($account, $batch) as $review) {
            if (($review['decision'] === 'reject' && $review['status'] === 'rejected')
                || isset($batch['movement_input'])) {
                throw new UnclassifiedMovementError($review);
            }
        }
    }
    /** Future execution must persist this BEFORE submitting; M3 itself never submits. */
    public function uncertain(array $intent): string
    {
        return $this->db->transaction(function () use ($intent): string {
            $clientId = Normalize::id($intent['client_order_id']);
            $account = $intent['account_id'];
            $market = $intent['market_id'];
            if ($this->ledger->openOrdersCount($account, $market) > 0) {
                throw new RuntimeException('An open or uncertain order already blocks this market.');
            }
            $id = $this->ledger->recordOrder(['account_id' => $account,'market_id' => $market,'exchange_order_id' => 'intent:'.$clientId,'side' => $intent['side'],'quantity' => $intent['quantity'],'price' => $intent['price'],'status' => 'open',
                'metadata' => ['m3' => ['origin' => 'client','submission' => 'uncertain','client_order_id' => $clientId,'fills' => [],'fees' => []]]]);
            $this->invalidate($account);
            return $id;
        });
    }
    public function adjustment(string $account, string $currency, string $actual, ?string $price, string $reason, string $token, ?array $roundingReview=null): array
    {
        return $this->db->transaction(function () use ($account, $currency, $actual, $price, $reason, $token, $roundingReview): array {
            if (trim($reason) === '') {
                throw new RuntimeException('Explicit adjustment requires an audit reason.');
            }
            $expected = $this->ledger->expectedBalances($account)[$currency] ?? '0';
            $delta = bcsub($actual, $expected, 24);
            if (bccomp($delta, '0', 24) === 0) {
                throw new RuntimeException('No discrepancy remains.');
            }
            if($roundingReview!==null){
                if(trim((string)($roundingReview['reference']??''))==='' || strlen($roundingReview['reference'])>2000
                    || ($roundingReview['residual']['review']['snapshot_complete']??false)!==true
                    || bccomp($roundingReview['residual']['expected']??'-1',$expected,24)!==0
                    || bccomp($roundingReview['residual']['actual']??'-1',$actual,24)!==0){throw new RuntimeException('Rounding approval requires a fresh exact residual and an external evidence reference.');}
                if($this->ledger->openOrdersCount($account)>0){throw new RuntimeException('Resolve open orders before a rounding correction.');}
            }
            $kind = str_starts_with($delta, '-') ? 'withdrawal' : 'deposit';
            $amount = ltrim($delta, '-');
            $markets = $this->accounting->rows('SELECT * FROM markets WHERE account_id=? AND base_currency=?', [$account,$currency]);
            if (count($markets) > 1) {
                throw new RuntimeException('Resolve ambiguous inventory attribution before adjustment.');
            }
            $market = $markets[0] ?? null;
            if($roundingReview!==null && $kind==='deposit' && $market!==null && $price===null){throw new RuntimeException('Incoming rounding inventory requires an explicitly reviewed acquisition price.');}
            $op = $this->ledger->recordOperation(['account_id' => $account,'market_id' => $market['id'] ?? null,'exchange_operation_id' => 'user-adjustment:'.Ledger::uuid(),
                'kind' => $kind,'currency' => $currency,'amount' => $amount,'price_basis' => $price === null ? null : Ledger::decimal($price, true),
                'metadata' => ['m3' => ['origin' => $roundingReview===null?'user_adjustment':'rounding_adjustment','fees' => [],'rounding_adjustment'=>$roundingReview,'basis'=>$roundingReview!==null && $price!==null?['source'=>'user','price'=>Ledger::decimal($price,true),'quote'=>$market['quote_currency']??null,'reason'=>$reason,'estimated'=>false]:null,'approval' => ['token' => $token,'reason' => $reason,'at' => gmdate('c'),'expected' => $expected,'actual' => $actual]]]]);
            $this->accounting->rebuild($account);
            $this->invalidate($account);
            return ['operation_id' => $op,'currency' => $currency,'kind' => $kind,'amount' => $amount,'reconciliation_required' => true];
        });
    }
    public function basis(string $operation, string $price, string $reason): array
    {
        if (trim($reason) === '') {
            throw new RuntimeException('A basis correction needs an audit reason.');
        }
        $price = Ledger::decimal($price, true);
        return $this->db->transaction(function () use ($operation, $price, $reason): array {
            $row = $this->accounting->rows("SELECT * FROM operations WHERE id=? AND kind='deposit'", [$operation])[0] ?? throw new RuntimeException('Unknown deposit.');
            $meta = Numbers::decode($row['metadata_json']);
            if (isset($meta['m3']['evidence']['ndax_dust'])) { throw new RuntimeException('Dust basis comes from consumed lots.'); }
            if (isset($meta['m3']['transfer'])) {
                throw new RuntimeException('Linked transfer basis comes from original BUY lots.');
            }
            $meta['m3']['basis_audit'][] = ['at' => gmdate('c'),'previous_basis' => $row['price_basis'],'reason' => $reason,'price' => $price];
            $meta['m3']['basis'] = ['source' => 'user','estimated' => true,'price' => $price,'reason' => $reason];
            $this->accounting->execute('UPDATE operations SET price_basis=?,metadata_json=? WHERE id=?', [$price,Numbers::json($meta),$operation]);
            $this->accounting->touch($row['account_id'], $row['market_id']);
            $this->accounting->rebuild($row['account_id']);
            return ['operation_id' => $operation,'price_basis' => $price,'reconciliation_required' => true];
        });
    }
}
