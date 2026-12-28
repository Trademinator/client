<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;

/** Unified financial history. Replays build lot allocations chronologically, never from wallet deltas. */
final class Accounting
{
    private Ledger $ledger;
    public function __construct(private Database $db,private ?InventoryPreview $preview=null)
    {
        if ($preview && $preview->database()!==$db) { throw new RuntimeException('Inventory preview scope mismatch.'); }
        $this->ledger = new Ledger($db,$preview ? $preview->rowId(...) : null);
        if (!$db->readOnly()) { new ReplayScope($db); }
    }
    public function rows(string $sql, array $args = []): array
    {
        $q = $this->db->pdo()->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }
    public function execute(string $sql, array $args = []): void
    {
        $this->db->pdo()->prepare($sql)->execute($args);
    }
    public function market(string $account, string $symbol): array
    {
        [$base,$quote] = explode('/', Normalize::symbol($symbol));
        $id = $this->ledger->registerMarket($account, $symbol, $base, $quote, options: ['allow_currency_roles' => true]);
        return $this->rows('SELECT * FROM markets WHERE id=?', [$id])[0];
    }
    public function currencyMarket(string $account, string $currency, array $settings): ?array
    {
        $matches = $this->rows('SELECT * FROM markets WHERE account_id=? AND base_currency=? ORDER BY symbol', [$account,$currency]);
        $symbol = $settings['currency_markets'][$currency] ?? null;
        if ($symbol !== null) {
            if (explode('/', Normalize::symbol($symbol))[0] !== $currency) {
                throw new RuntimeException('currency_markets must select the same base currency.');
            }
            return $this->market($account, $symbol);
        }
        if ($currency === $settings['valuation_quote'] && $matches === []) {
            return null;
        }
        foreach ($matches as $market) {
            if ($market['quote_currency'] === $settings['valuation_quote']) { return $market; }
        }
        // Ownership determines the denomination of a new lot's basis, not which
        // wallet can spend it. Existing acquisitions retain their own owner.
        return $matches[0] ?? $this->market($account, $currency.'/'.$settings['valuation_quote']);
    }
    public function prepareMarkets(string $account, array $batch): void
    {
        $symbols = array_unique(array_merge(array_column($batch['orders'] ?? [], 'symbol'), array_column($batch['trades'] ?? [], 'symbol')));
        sort($symbols, SORT_STRING);
        foreach ($symbols as $symbol) { $this->market($account, $symbol); }
    }
    public function touch(string $account, ?string $market = null): void
    {
        $this->execute('UPDATE exchange_accounts SET revision=revision+1,reconciled_revision=NULL,updated_at=? WHERE id=?', [gmdate('c'),$account]);
        if ($market !== null) {
            $this->execute('UPDATE markets SET activity_revision=? WHERE id=?', [$this->db->revision($account),$market]);
        }
    }
    /** Call inside one account reconciliation transaction after all pages have been fetched. */
    public function ingest(string $account, array $batch, array $settings): void
    {
        if (isset($batch['movement_input'])) {
            $verified=(new MovementDecisions($this->db))->prepare($account,$batch);
            if ($verified['unclassified_movements']!==[]) { throw new RuntimeException('Operator movement review is incomplete.'); }
        }
        $this->prepareMarkets($account, $batch);
        $groups = [];
        foreach ($batch['trades'] as $trade) {
            $groups[$trade['order']][$trade['id']] = $trade;
        }
        $orders = [];
        foreach ($batch['orders'] as $order) {
            $orders[$order['id']] = $order;
        }
        foreach (array_unique(array_merge(array_keys($orders), array_keys($groups))) as $id) {
            $existing = $this->rows('SELECT * FROM orders WHERE account_id=? AND exchange_order_id=?', [$account,(string)$id])[0] ?? null;
            $meta = $existing === null ? [] : Numbers::decode($existing['metadata_json']);
            $fills = $meta['m3']['fills'] ?? [];
            if ($existing !== null && !isset($meta['m3']) && bccomp($existing['filled_quantity'], '0', 24) > 0 && empty($groups[$id])) {
                throw new RuntimeException('Legacy order needs full exchange fill history.');
            }
            foreach ($groups[$id] ?? [] as $tradeId => $trade) {
                if (isset($fills[$tradeId]) && $fills[$tradeId] !== $trade) {
                    throw new RuntimeException('Conflicting exchange trade identity.');
                }
                $fills[$tradeId] = $trade;
            }
            uasort($fills, static fn ($a, $b) => ($a['timestamp']<=>$b['timestamp'])?:FinancialSemantics::text($a['id'],$b['id']));
            $order = $orders[$id] ?? null;
            if ($order === null) {
                throw new RuntimeException('Trade requires authoritative order details.');
            }
            // Never replace already observed lifecycle details with a history-only summary.
            if ($order['status'] === 'history_only' && $existing !== null && $existing['status'] !== 'history_only') {
                if (in_array($existing['status'], ['open','partially_filled'], true)) {
                    throw new RuntimeException('Historical trade evidence cannot resolve a locally open or uncertain order.');
                }
                $order = array_replace($order, ['status' => $existing['status'], 'amount' => $existing['quantity'],
                    'type' => $existing['order_type'], 'price' => $existing['price'],
                    'client_order_id' => $meta['m3']['client_order_id'] ?? null]);
                unset($order['history_evidence']);
            }
            $market = $this->market($account, $order['symbol']);
            $filled = '0';
            $cost = '0';
            $fees = [];
            foreach ($fills as $fill) {
                if ($fill['symbol'] !== $order['symbol'] || $fill['side'] !== $order['side']) {
                    throw new RuntimeException('Trade/order identity mismatch.');
                }
                $filled = Numbers::add($filled, $fill['amount']);
                $cost = Numbers::add($cost, $fill['cost']);
                foreach ($fill['fees'] as $fee) {
                    $fees[$fee['currency']] = Fees::add($fees[$fee['currency']] ?? '0', $fee['cost']);
                }
            }
            if (bccomp($filled, $order['filled'], 24) !== 0) {
                throw new RuntimeException('Order fills are incomplete; reconciliation required.');
            }
            if ($order['cost'] !== null && bccomp($cost, $order['cost'], 24) !== 0) {
                throw new RuntimeException('Order cumulative cost differs from its fills.');
            }
            ksort($fees);
            $feeRows = array_map(static fn ($c, $n) => ['currency' => $c,'cost' => $n], array_keys($fees), array_values($fees));
            $price = $order['price'];
            if ($price === null || bccomp($price, '0', 24) === 0) {
                $price = bccomp($filled, '0', 24) > 0 ? Numbers::decimal(bcdiv($cost, $filled, 24)) : null;
            }
            if ($price === null) {
                throw new RuntimeException('Unpriced open market order: wait for exchange confirmation.');
            }
            foreach($fills as $rebateFill){foreach($rebateFill['fees'] as $fee){
                if(bccomp($fee['cost'],'0',24)<0 && !in_array($fee['currency'],[$market['base_currency'],$market['quote_currency']],true)) {
                    $owner=$this->currencyMarket($account,$fee['currency'],$settings);
                    if($owner!==null){$meta['m3']['rebate_inventory'][$fee['currency']]=$owner['id'];}
                }
            }
            }
            $meta['m3'] = array_replace($meta['m3'] ?? [], ['origin' => $meta['m3']['origin'] ?? 'manual', 'client_order_id' => $order['client_order_id'],
                'submission' => 'confirmed','fills' => $fills,'fees' => $feeRows]);
            if ($order['status'] === 'history_only') {
                $meta['m3']['history_evidence'] = $order['history_evidence'];
            } else {
                unset($meta['m3']['history_evidence']);
            }
            $this->ledger->recordOrder(['account_id' => $account,'market_id' => $market['id'],'exchange_order_id' => (string)$id,
                'side' => $order['side'],'order_type' => $order['type'],'status' => $order['status'],'quantity' => $order['amount'],
                'filled_quantity' => $filled,'price' => $price,'average_price' => bccomp($filled, '0', 24) > 0 ? Numbers::decimal(bcdiv($cost, $filled, 24)) : $price,
                'cost_amount' => $cost,'occurred_at' => Numbers::iso($order['timestamp']),'updated_at' => Numbers::iso($batch['at_ms']),
                'metadata' => $meta]);
        }
        foreach ($batch['operations'] as $op) {
            if (isset($op['ndax_dust']) || isset($op['ndax_transfer'])) {
                if (($this->rows('SELECT exchange FROM exchange_accounts WHERE id=?',[$account])[0]['exchange']??null)!=='ndax') {
                    throw new RuntimeException('NDAX movement account mismatch.');
                }
            }
            $income=$op['income']??null;
            $event=$op['exchange_event']??null;
            if (($event!==null || preg_match('/^(deposit|withdrawal):exchange-event:/D',$op['id']))
                && !isset($batch['movement_input'])) {
                throw new RuntimeException('Movement decision conflicts with ledger evidence.');
            }
            if ($income!==null || str_starts_with($op['id'],'deposit:kraken-income:')) {
                $exchange=$this->rows('SELECT exchange FROM exchange_accounts WHERE id=?',[$account])[0]['exchange']??null;
                if ($exchange!=='kraken') { throw new RuntimeException('Invalid Kraken income evidence.'); }
                if (($income['kind']??null)==='hard_fork') {
                    KrakenMovements::validateFork($op,$batch);
                    // Each supported child has one distribution. A replacement
                    // ledger ID must never silently recreate the same lot.
                    foreach ($this->rows("SELECT metadata_json FROM operations WHERE account_id=? AND currency=?
                        AND exchange_operation_id LIKE 'deposit:kraken-income:%' AND exchange_operation_id<>?",
                        [$account,$op['currency'],$op['id']]) as $previousCredit) {
                        $prior=Numbers::decode($previousCredit['metadata_json'])['m3']['evidence']['income']??null;
                        if (($prior['kind']??null)==='hard_fork') {
                            throw new RuntimeException('Conflicting acquisition income provenance.');
                        }
                    }
                } else { KrakenMovements::validateIncome($op); }
            }
            if (($op['fee_evidence']['source'] ?? null) === 'operator_bitso_lightning_invoice'
                && ($op['fee_evidence']['operator_confirmation']['account_id'] ?? null) !== $account) {
                throw new RuntimeException('Bitso Lightning operator confirmation belongs to another account.');
            }
            $existing = $this->rows('SELECT * FROM operations WHERE account_id=? AND exchange_operation_id=?', [$account,$op['id']])[0] ?? null;
            if ($existing !== null) {
                $meta = Numbers::decode($existing['metadata_json']);
                $previous = $meta['m3']['evidence'] ?? null;
                if ((isset($op['ndax_dust']) || isset($previous['ndax_dust']) || isset($op['ndax_transfer']) || isset($previous['ndax_transfer']))
                    && $previous!==$op) { throw new RuntimeException('Conflicting NDAX ledger evidence.'); }
                if (($previous['exchange_event']??null)!==$event || ($event!==null && $previous!==$op)) {
                    throw new RuntimeException('Movement decision conflicts with ledger evidence.');
                }
                if (($previous['income']??null)!==$income) {
                    throw new RuntimeException('Conflicting acquisition income provenance.');
                }
                if ($previous !== null && $previous !== $op) {
                    // Exchanges can enrich hash/address after completion, but never silently rewrite money.
                    foreach (['id','kind','currency','amount','fees','timestamp'] as $key) {
                        if ($previous[$key] !== $op[$key]) {
                            throw new RuntimeException('Conflicting transfer financial evidence.');
                        }
                    }
                    if (isset($op['fee_evidence']) || isset($previous['fee_evidence'])) {
                        $meta['m3']['fee_evidence'] ??= $previous['fee_evidence'] ?? $op['fee_evidence'];
                    }
                    $meta['m3']['evidence'] = $op;
                    $this->execute('UPDATE operations SET metadata_json=? WHERE id=?', [Numbers::json($meta),$existing['id']]);
                    $this->touch($account, $existing['market_id']);
                }
                // A first valuation can be unavailable. Retry income basis
                // until historical evidence exists; never overwrite an
                // existing estimated or operator-confirmed price.
                if (($income!==null || $event!==null || (!empty($meta['m3']['basis']['requires_confirmation'])
                        && !isset($meta['m3']['transfer']))) && $op['kind']==='deposit'
                    && $existing['price_basis']===null && $existing['market_id']!==null) {
                    $owner=$this->rows('SELECT * FROM markets WHERE account_id=? AND id=?',
                        [$account,$existing['market_id']])[0];
                    $basis=self::acquisitionBasis($batch,$op,$owner);
                    if ($basis===null || ($meta['m3']['basis']['source']??null)==='user') { continue; }
                    // Pending is a review state. Re-observing the identical estimate
                    // must not advance the account revision or confirm the deposit.
                    $previousBasis=$meta['m3']['basis']??null;
                    if (!empty($previousBasis['requires_confirmation'])) {
                        $basis=self::pendingUpdate($previousBasis,$basis,$settings['exchange']??'');
                        if ($basis===null) { continue; }
                    }
                    $meta['m3']['basis']=$basis;
                    $this->execute('UPDATE operations SET price_basis=?,metadata_json=? WHERE id=?',
                        [!empty($basis['requires_confirmation'])?null:$basis['price'],Numbers::json($meta),$existing['id']]);
                    $this->touch($account,$existing['market_id']);
                }
                continue;
            }
            $market = $this->currencyMarket($account, $op['currency'], $settings);
            $basis=self::acquisitionBasis($batch,$op,$market);
            $this->ledger->recordOperation(['account_id' => $account,'market_id' => $market['id'] ?? null,'exchange_operation_id' => $op['id'],
                'kind' => $op['kind'],'currency' => $op['currency'],'amount' => $op['amount'],'price_basis' => !empty($basis['requires_confirmation'])?null:($basis['price'] ?? null),
                'occurred_at' => Numbers::iso($op['timestamp']),
                'metadata' => ['m3' => ['origin' => 'exchange','evidence' => $op,'fees' => $op['fees'],'basis' => $basis,'fx_rates' => $batch['transfer_rates'][$op['id']] ?? []]
                    + (isset($op['fee_evidence']) ? ['fee_evidence' => $op['fee_evidence']] : [])]]);
        }
        $this->enrichTransferRates($account,$batch['transfer_rates']??[],$settings);
        (new Supplement($this->db))->apply($account,$batch,$settings);
        $this->bindCashOperations($account, $settings);
        $this->bindQuoteMarkets($account, $settings);
    }
    public function enrichTransferRates(string $account,array $updates,array $settings):bool
    {
        $written=false;
        foreach ($updates as $exchangeId => $rates) {
            $op = $this->rows("SELECT * FROM operations WHERE account_id=? AND exchange_operation_id=? AND kind='deposit'", [$account,(string)$exchangeId])[0] ?? null;
            if ($op === null) { continue; }
            $meta = Numbers::decode($op['metadata_json']);
            if (isset($meta['m3']['transfer']) || isset($meta['m3']['evidence']['income'])
                || isset($meta['m3']['evidence']['exchange_event'])) { continue; }
            $changed = false;
            foreach ($rates as $currency => $rate) {
                $old=$meta['m3']['fx_rates'][$currency]??null;
                if ($rate!==null && $old!==null) {
                    $rate=self::pendingUpdate($old,$rate,$settings['exchange']??'');
                }
                if ($rate !== null) {
                    $meta['m3']['fx_rates'][$currency] = $rate;
                    $changed = true;
                }
            }
            if ($changed) {
                $this->execute('UPDATE operations SET metadata_json=? WHERE id=?', [Numbers::json($meta),$op['id']]);
                $this->touch($account, $op['market_id']);
                $written=true;
            }
        }
        return $written;
    }

    /** An outage cannot downgrade an outstanding review or resolve it automatically. */
    private static function pendingUpdate(array $old,array $new,string $exchange):?array
    {
        if (empty($old['requires_confirmation']) || !empty($old['confirmed']) || ($old['source']??null)==='user'
            || ($old['quote']??null)!==($new['quote']??null) || ($old['at_ms']??null)!==($new['at_ms']??null)) { return null; }
        $rank=static function(array $value)use($exchange):int {
            $v=$value['rate']??$value;
            $source=$v['source']??'';
            if (isset($v['via']) && in_array($source,['execution:'.$exchange,'ccxt:'.$exchange],true)) { return 6; }
            return match(true) {
                $source==='execution:'.$exchange=>3, $source==='ccxt:'.$exchange=>4,
                $source==='server:'.$exchange=>5, str_starts_with($source,'server:')=>7,
                str_starts_with($source,'ccxt:')=>8, str_starts_with($source,'coingecko:')=>9,
                default=>10,
            };
        };
        $new['requires_confirmation']=true;
        return $old===$new || $rank($new)>$rank($old) ? null : $new;
    }

    private static function acquisitionBasis(array $batch,array $op,?array $market):?array
    {
        if (isset($op['ndax_dust'])) { return null; }
        $basis=$batch['prices'][$op['id']]??null;
        if (!isset($op['income']) && !isset($op['exchange_event'])) { return $basis; }
        $debit=$op['exchange_event']['debit']??null;
        if ($op['kind']==='withdrawal' || $debit!==null) {
            if ($basis!==null) { throw new RuntimeException('Unexpected price for reviewed conversion.'); }
            if ($op['kind']==='withdrawal' || $market===null) { return null; }
            $quote=$market['quote_currency'];
            $rate=$batch['movement_rates'][$op['id']]??null;
            if ($debit['currency']===$quote) {
                $rate=['source'=>'quote_currency','price'=>'1','quote'=>$quote,'at_ms'=>$debit['timestamp'],
                    'estimated'=>true,'asset'=>$quote];
            } elseif ($rate===null) { return null; }
            if (($rate['asset']??null)!==$debit['currency'] || (($rate['source']??null)==='quote_currency'
                && $debit['currency']!==$quote)) { throw new RuntimeException('Invalid historical conversion evidence.'); }
            $rate=self::incomeBasis($rate,$debit,$market);
            // Use the actual debit and net proceeds. Round an indivisible unit
            // cost up at ledger scale, never infer or subtract an embedded fee.
            $cost=bcmul($debit['amount'],$rate['price'],48);
            $net=$op['amount'];foreach($op['fees']??[] as $fee){if($fee['currency']===$op['currency']){$net=Fees::net($net,$fee['cost']);}}
            if(bccomp($net,'0',24)<=0){throw new RuntimeException('Conversion has no net acquired inventory; review required.');}
            $price=bcdiv($cost,$net,24);
            if (bccomp(bcmul($price,$net,48),$cost,48)<0) {
                $price=bcadd($price,'0.000000000000000000000001',24);
            }
            return ['price'=>Ledger::decimal($price,true),'source'=>'exchange_conversion','rate'=>$rate,
                'quote'=>$quote,'at_ms'=>$op['timestamp'],'estimated'=>$debit['currency']!==$quote,'requires_confirmation'=>$rate['requires_confirmation']??false,'semantics'=>FinancialSemantics::VERSION,'cost_amount'=>Numbers::decimal($cost),'net_quantity'=>$net];
        }
        return $basis===null?null:self::incomeBasis($basis,$op,$market);
    }
    private static function incomeBasis(array $basis,array $op,?array $market):array
    {
        if ($market===null || ($basis['quote']??null)!==$market['quote_currency']
            || ($basis['at_ms']??null)!==$op['timestamp'] || ($basis['estimated']??null)!==true
            || !is_string($basis['source']??null)
            || !preg_match('/^(?:(?:ccxt|execution|server):[a-z0-9_]+|coingecko:[a-z0-9_-]+|quote_currency)$/D',$basis['source'])) {
            throw new RuntimeException('Invalid historical income valuation evidence.');
        }
        $basis['price']=Ledger::decimal($basis['price']??null,true);
        return $basis;
    }
    /** Older cash rows can predate the snapshot that first introduces an inventory role. */
    private function bindCashOperations(string $account, ?array $settings = null): void
    {
        foreach ($this->rows('SELECT * FROM operations WHERE account_id=? AND market_id IS NULL', [$account]) as $op) {
            $matches = $this->rows('SELECT * FROM markets WHERE account_id=? AND base_currency=? ORDER BY symbol', [$account,$op['currency']]);
            if ($matches === []) { continue; }
            $owner = $settings === null ? $matches[0] : $this->currencyMarket($account, $op['currency'], $settings);
            $meta = Numbers::decode($op['metadata_json']);
            $meta['m3']['inventory_attribution'] = ['reason' => 'currency_inventory_role_added',
                'previous_market_id' => null, 'previous_price_basis' => $op['price_basis'],
                'previous_basis' => $meta['m3']['basis'] ?? null];
            // A cash valuation is not an acquisition price in the new owner's quote currency.
            $meta['m3']['basis'] = null;
            $this->execute('UPDATE operations SET market_id=?,price_basis=NULL,metadata_json=? WHERE id=?',
                [$owner['id'],Numbers::json($meta),$op['id']]);
            $this->touch($account, $owner['id']);
        }
    }
    private function bindQuoteMarkets(string $account, ?array $settings = null): void
    {
        foreach ($this->rows("SELECT orders.*,markets.quote_currency FROM orders JOIN markets ON markets.id=orders.market_id WHERE orders.account_id=? AND side='SELL'", [$account]) as $order) {
            $meta = Numbers::decode($order['metadata_json']);
            $matches = $this->rows('SELECT * FROM markets WHERE account_id=? AND base_currency=? ORDER BY symbol', [$account,$order['quote_currency']]);
            if ($matches === []) { continue; }
            $owner = $meta['m3']['quote_inventory_market_id'] ?? null;
            if ($owner !== null) {
                if (!in_array($owner, array_column($matches, 'id'), true)) {
                    throw new RuntimeException('Quote inventory market is missing or has a different currency.');
                }
                continue;
            }
            $owner = ($settings === null ? $matches[0] : $this->currencyMarket($account, $order['quote_currency'], $settings))['id'];
            $meta['m3']['quote_inventory_market_id'] = $owner;
            $this->execute('UPDATE orders SET metadata_json=? WHERE id=?', [Numbers::json($meta),$order['id']]);
            $this->touch($account, $owner);
            $this->touch($account, $order['market_id']);
        }
    }
    /**
     * Quote the profitable prefix of the very same newest-first inventory that
     * rebuild() will consume. This is a read-only Comptability decision.
     * A different quote denomination or unpriced/unprofitable newer lot stops
     * the prefix: the execution layer cannot skip that lot and sell an older one.
     */
    public function profitableSellCapacity(string $account, string $marketId, string $price,
        string $highestFee, string $feeAsset, string $minimumProfit, string $reservedBase='0'): string
    {
        return $this->profitableSellDecision($account,$marketId,$price,$highestFee,$feeAsset,$minimumProfit,$reservedBase)['sell_quantity'];
    }

    public function profitableSellDecision(string $account, string $marketId, string $price,
        string $highestFee, string $feeAsset, string $minimumProfit, string $reservedBase='0'): array
    {
        $market=$this->rows('SELECT * FROM markets WHERE account_id=? AND id=?',[$account,$marketId])[0]
            ?? throw new RuntimeException('Unknown Comptability market.');
        $baseline=Numbers::decode($this->rows('SELECT hard_t0_json FROM exchange_accounts WHERE id=?',[$account])[0]['hard_t0_json']);
        if (in_array($baseline['kind']??null,['HardH0','HardT1'],true) && ($baseline['profit']??null)!=Profit::identity()) {
            throw new RuntimeException('Prepare accounting with its original archives before evaluating a legacy profit baseline.');
        }
        $price=Ledger::decimal($price,true);$highestFee=Ledger::decimal($highestFee);
        $minimumProfit=Ledger::decimal($minimumProfit);$reservedBase=Ledger::decimal($reservedBase);
        if (bccomp($highestFee,'1',24)>=0 || !in_array($feeAsset,['base','quote','either'],true)) {
            throw new RuntimeException('Unsupported conservative SELL fee.');
        }
        // An outstanding order in another market can consume the same LIFO
        // inventory before our order fills; a free balance alone does not
        // establish which lots will remain. Do not guess at allocation order.
        $competing=$this->rows("SELECT o.id FROM orders o JOIN markets m ON m.id=o.market_id
            WHERE o.account_id=? AND o.market_id<>? AND o.status IN ('open','partially_filled')
            AND ((o.side='SELL' AND m.base_currency=?) OR (o.side='BUY' AND m.quote_currency=?)) LIMIT 1",
            [$account,$marketId,$market['base_currency'],$market['base_currency']])!==[];
        $pool=[];
        foreach ($this->rows('SELECT id,quote_currency FROM markets WHERE account_id=? AND base_currency=?',
            [$account,$market['base_currency']]) as $owner) {
            foreach ($this->ledger->marketLots($owner['id']) as $lot) {
                if (isset($pool[$lot['source_key']])) { throw new RuntimeException('Ambiguous acquisition inventory.'); }
                $pool[$lot['source_key']]=$lot+['quote_currency'=>$owner['quote_currency']];
            }
        }
        return Profit::calculator()->capacity(Profit::inventory($pool,$account,$market['base_currency'],$market['quote_currency'])+[
            'price'=>$price,'fee_rate'=>$highestFee,'fee_mode'=>$feeAsset,'minimum_profit'=>$minimumProfit,
            'reserved_base'=>$reservedBase,'competing_spend'=>$competing]);
    }

    /** Reuse only a completed projection whose inputs and output rows have not changed. */
    public function rebuildIfChanged(string $account): bool
    {
        return $this->db->transaction(function () use ($account): bool {
            \Trademinator\Client\M1\HistoryIndex::maintain($this->db->pdo());
            if ((new AccountingReplay($this->db))->rebuilt($account)) { return false; }
            $this->replay($account,null,(new ReplayScope($this->db))->markets($account));
            return true;
        });
    }

    /** Explicit full replay: recovery, hard-point and weekly verification must never skip it. */
    public function rebuild(string $account, ?callable $cooperate=null): void
    {
        $this->replay($account,$cooperate,null);
    }

    public function replayPreview(string $account,?SoftH $soft):void
    {
        if (!$this->preview) { throw new RuntimeException('Soft H requires an isolated inventory preview.'); }
        $this->replay($account,null,null,$soft);
    }

    private function replay(string $account,?callable $cooperate,?array $marketIds,?SoftH $soft=null):void
    {
        // Only an isolated replay may yield while holding a write transaction.
        if ($cooperate!==null && !in_array($this->db->path(),[':memory:',''],true)) {
            throw new RuntimeException('Cannot yield while rebuilding a persistent ledger.');
        }
        $this->db->transaction(function () use ($account,$cooperate,$marketIds,$soft): void {
            \Trademinator\Client\M1\LedgerCache::forget($this->db, $account);
            $replay = new AccountingReplay($this->db);
            $replay->forgetRebuild($account);
            if ($marketIds===null) { $this->bindCashOperations($account);$this->bindQuoteMarkets($account); }
            $scope='';$opScope='';
            if ($marketIds!==null) {
                $quoted=implode(',',array_map($this->db->pdo()->quote(...),$marketIds));
                $scope=' AND market_id IN ('.$quoted.')';
                $opScope=' AND currency IN (SELECT base_currency FROM markets WHERE id IN ('.$quoted.') UNION SELECT quote_currency FROM markets WHERE id IN ('.$quoted.'))';
            }
            $markets = $this->rows('SELECT * FROM markets WHERE account_id=?'.($marketIds===null?'':' AND id IN ('.$quoted.')').' ORDER BY symbol', [$account]);
            $marketMap = array_column($markets, null, 'id');
            $byCurrency = [];
            foreach ($markets as $market) { $byCurrency[$market['base_currency']][] = $market['id']; }
            $old = $this->rows('SELECT * FROM buys_vs_sells WHERE account_id=?'.$scope.' ORDER BY allocation_key', [$account]);
            $previousDebits = [];
            $previousWithdrawals = [];
            $previousProfit = [];
            $profitEvents = [];
            $this->execute('DELETE FROM buys_vs_sells WHERE account_id=?'.$scope, [$account]);
            foreach (['orders','operations'] as $table) {
                foreach ($this->rows('SELECT * FROM '.$table.' WHERE account_id=?'.($table==='orders'?$scope:$opScope), [$account]) as $row) {
                    $meta = Numbers::decode($row['metadata_json']);
                    if (isset($meta['m3']['profit_accounting'])) {
                        $previousProfit[$table.':'.$row['id']]=array_map(fn($receipt)=>isset($receipt['receipt_ref'])?$receipt:ReceiptStore::store($this->db->pdo(),$account,$receipt),$meta['m3']['profit_accounting']);
                        unset($meta['m3']['profit_accounting'],$meta['m3']['financial_semantics'],$meta['m3']['receipt_storage']);
                        $this->execute('UPDATE '.$table.' SET metadata_json=? WHERE id=?',[Numbers::json($meta),$row['id']]);
                    }
                    if (isset($meta['m3']['inventory_debits'])) {
                        $previousDebits[$table.':'.$row['id']] = $meta['m3']['inventory_debits'];
                        unset($meta['m3']['inventory_debits']);
                        $this->execute('UPDATE '.$table.' SET metadata_json=? WHERE id=?', [Numbers::json($meta),$row['id']]);
                    }
                    if ($table === 'operations' && $row['kind'] === 'withdrawal') {
                        $previousWithdrawals[$row['id']] = Numbers::decode($row['lot_consumptions_json']);
                    }
                }
            }
            $this->execute("UPDATE operations SET lot_consumptions_json='{}' WHERE account_id=? AND kind='withdrawal'".$opScope, [$account]);
            $pool = [];
            foreach ($markets as $market) {
                foreach ($this->ledger->marketLots($market['id'], false) as $lot) {
                    if (isset($pool[$lot['source_key']])) { throw new RuntimeException('Acquisition lot has ambiguous inventory ownership.'); }
                    $lot['market_id'] = $market['id'];
                    $lot['currency'] = $market['base_currency'];
                    $lot['quote_currency'] = $market['quote_currency'];
                    $origin = $lot['origin'] ?? [];
                    if (in_array($origin['kind'] ?? '', ['fill','quote_fill','order'], true)) {
                        $tradeId = $origin['trade_id'] ?? 'legacy:'.$origin['exchange_order_id'];
                        $lot['execution'] = 'order:'.$origin['order_id'].':'.$tradeId;
                    }
                    if (isset($origin['exchange_event']['debit']) && $lot['source_type']==='operation') {
                        $lot['execution']='exchange-event:'.$origin['exchange_event']['id'];
                    }
                    if(($origin['kind']??null)==='maker_rebate'){$lot['execution']='order:'.$origin['order_id'].':'.$origin['trade_id'];}
                    $pool[$lot['source_key']] = $lot;
                }
            }
            $dust = new NdaxDustBasis();
            $events = new ReplayEvents();
            foreach ($this->rows('SELECT * FROM orders WHERE account_id=?'.$scope, [$account]) as $order) {
                if ($cooperate) { $cooperate(); }
                $market = $marketMap[$order['market_id']];
                $meta = Numbers::decode($order['metadata_json']);
                $fills = $meta['m3']['fills'] ?? [['id' => 'legacy:'.$order['exchange_order_id'],
                    'timestamp' => Numbers::ms($order['occurred_at']), 'amount' => $order['filled_quantity'],
                    'cost' => $order['cost_amount'], 'fees' => Lots::fees($order)]];
                foreach ($fills as $fill) {
                    $event = ['at' => Numbers::iso($fill['timestamp']), 'sequence' => [$fill['id'],$market['symbol']],
                        'priority' => 1, 'table' => 'orders', 'row' => $order, 'symbol' => $market['symbol'],
                        'execution' => 'order:'.$order['id'].':'.$fill['id']];
                    $baseFee = '0'; $quoteFee = '0'; $otherFee = '0';
                    foreach ($fill['fees'] as $fee) {
                        if ($fee['currency'] === $market['base_currency']) { $baseFee = Fees::add($baseFee, $fee['cost']); }
                        elseif ($fee['currency'] === $market['quote_currency']) { $quoteFee = Fees::add($quoteFee, $fee['cost']); }
                        else {
                            if (bccomp($fee['cost'],'0',24)>0) { $otherFee=null; }
                            if(bccomp($fee['cost'],'0',24)<0){continue;}
                            $events->add($event + ['key' => 'fee:'.$order['id'].':'.$fill['id'].':'.$fee['currency'],
                                'kind' => 'fee', 'currency' => $fee['currency'], 'quantity' => $fee['cost']]);
                        }
                    }
                    if ($order['side'] === 'SELL') {
                        $events->add($event + ['key' => 'sell:'.$order['id'].':'.$fill['id'], 'kind' => 'sell',
                            'market' => $market['id'], 'currency' => $market['base_currency'],
                            'quantity' => Numbers::add($fill['amount'], $baseFee),
                            'sale'=>['sold_base'=>Fees::net($fill['amount'],Fees::credit($baseFee)),'base_fee'=>Fees::charge($baseFee),'gross_quote_proceeds'=>Numbers::add($fill['cost'],Fees::credit($quoteFee)),
                                'quote_fee'=>Fees::charge($quoteFee),'other_fee_quote_cost'=>$otherFee]]);
                    } else {
                        $events->add($event + ['key' => 'quote:'.$order['id'].':'.$fill['id'], 'kind' => 'quote_spend',
                            'currency' => $market['quote_currency'], 'quantity' => Numbers::add($fill['cost'], $quoteFee)]);
                    }
                }
            }
            foreach ($this->rows('SELECT * FROM operations WHERE account_id=?'.$opScope, [$account]) as $op) {
                $conversion=Numbers::decode($op['metadata_json'])['m3']['evidence']['ndax_dust']??null;
                if ($conversion && $op['kind']==='deposit') { $dust->register($op,$conversion,$marketMap); }
                $event = ['at' => $op['occurred_at'], 'sequence' => [$op['exchange_operation_id']],
                    'priority' => 2, 'table' => 'operations', 'row' => $op];
                if ($op['kind'] === 'withdrawal') {
                    $economicEvent=Numbers::decode($op['metadata_json'])['m3']['evidence']['exchange_event']??null;
                    if ($economicEvent!==null) { $event['execution']='exchange-event:'.$economicEvent['id']; }
                    $events->add($event + ['key' => 'withdrawal:'.$op['id'], 'kind' => 'withdrawal',
                        'currency' => $op['currency'], 'quantity' => Numbers::add($op['amount'], Lots::fee($op, $op['currency']))]);
                }
                foreach (Lots::fees($op) as $fee) {
                    if ($fee['currency'] !== $op['currency']) {
                        $events->add($event + ['key' => 'fee:'.$op['id'].':'.$fee['currency'], 'kind' => 'fee',
                            'currency' => $fee['currency'], 'quantity' => $fee['cost']]);
                    }
                }
            }

            // Each currency has its own inventory; unrelated currencies cannot
            // create an ambiguous same-timestamp key group for one another.
            $ordered=[];
            foreach ($byCurrency as $currency=>$currencyMarkets) {
                $inventory=array_filter($pool,static fn(array $lot):bool=>$lot['currency']===$currency);
                $ordered+=Profit::ordered($inventory,$account,$currency,$marketMap[$currencyMarkets[0]]['quote_currency']);
            }
            $pool=$ordered;
            $active=new ActiveLots($pool);
            $allocations = []; $withdrawals = []; $debits = [];
            $completed = [];
            $available = static fn (array $lot, string $at, array $done): bool =>
                ($lot['available_at'] ?? $lot['acquired_at']) <= $at
                && (!isset($lot['execution']) || isset($done[$lot['execution']]));
            foreach ($events->groups() as $at => $pending) {
                $soft?->begin($at,$pending);
                $groupSize=count($pending);
                if ($cooperate) { $cooperate(); }
                $active->advance($at,$completed);
                // Trade IDs do not establish chronology across markets. At one
                // timestamp, release an execution's credits only after all its
                // debits are funded. Deferred executions may then become funded;
                // a cycle without preexisting inventory cannot bootstrap itself.
                while ($pending !== []) {
                    $progress = false;
                    $blocked = [];
                    foreach ($pending as $execution => $executionEvents) {
                        $required = [];
                        foreach ($executionEvents as $event) {
                            if (isset($byCurrency[$event['currency']])) {
                                $required[$event['currency']] = Numbers::add($required[$event['currency']] ?? '0', $event['quantity']);
                            }
                        }
                        $required = array_filter($required, static fn ($n) => bccomp($n, '0', 24) > 0);
                        $required=$active->shortfalls($required);
                        if ($required !== []) { $blocked[$execution] = $required; continue; }
                        foreach ($executionEvents as $event) {
                            // Quote-only cash has no acquisition market. Its money still
                            // reconciles through expectedBalances, including all fees.
                            if (!isset($byCurrency[$event['currency']]) || bccomp($event['quantity'], '0', 24) === 0) { continue; }
                            // The chronological funding gate above proves the complete newest-first
                            // consumption prefix. Keep only that prefix in the durable normalized receipt.
                            $prefix=$active->prefix($event['currency'],$event['quantity']);
                            $quote=isset($event['market'])?$marketMap[$event['market']]['quote_currency']:$prefix[0]['quote_currency'];
                            $input=Profit::inventory($prefix,$account,$event['currency'],$quote);
                            $sale=$event['kind']==='sell';
                            $input+=$sale ? $event['sale'] : ['base_debit'=>$event['quantity']];
                            $result=$soft?->result($event['key'],$event['kind'],$input)
                                ?? ($sale ? Profit::calculator()->sale($input) : Profit::calculator()->consume($input));
                            $soft?->record($event['key'],$result);
                            $fkey=$event['table'].':'.$event['row']['id'];
                            $profitEvents[$fkey][$event['key']]=ReceiptStore::store($this->db->pdo(),$account,$result);
                            $remaining=array_column($result['remaining_lots'],null,'lot_id');
                            $taken=[];
                            foreach ($result['matches'] as $match) {
                                $key=$match['lot_id'];$take=$match['quantity'];$lot=&$pool[$key];
                                $active->consumed($key,$take);
                                $lot['quantity']=$remaining[$key]['remaining_quantity']??'0';
                                $lot['cost_amount']=$remaining[$key]['remaining_cost']??($lot['acquisition_cost']===null?null:'0');
                                $taken[$key]=$take;
                                if ($event['kind'] === 'sell') {
                                    $sourceId = $lot['source_id'] ?? $lot['id'];
                                    $keyId = hash('sha256', $event['key'].'|'.$key);
                                    $allocations[] = ['id' => $keyId, 'account_id' => $account, 'market_id' => $event['market'],
                                        'inventory_market_id' => $lot['market_id'], 'allocation_key' => 'm3:'.$keyId,
                                        'buy_order_id' => $lot['source_type'] === 'order' ? $sourceId : null,
                                        'buy_operation_id' => $lot['source_type'] === 'operation' ? $sourceId : null,
                                        'baseline_lot_id' => $lot['source_type'] === 'baseline' ? $sourceId : null,
                                        'sell_order_id' => $event['row']['id'], 'quantity' => $take, 'created_at' => $event['at'], 'buy_lot_key' => $key];
                                } elseif ($event['kind'] !== 'withdrawal') {
                                    $fkey = $event['table'].':'.$event['row']['id'];
                                    $debits[$fkey] ??= ['table' => $event['table'], 'row' => $event['row'], 'debits' => []];
                                    $previous = $debits[$fkey]['debits'][$lot['market_id']][$key] ?? '0';
                                    $debits[$fkey]['debits'][$lot['market_id']][$key] = Numbers::add($previous, $take);
                                }
                            }
                            unset($lot);
                            if ($event['kind']==='withdrawal') {
                                $conversion=Numbers::decode($event['row']['metadata_json'])['m3']['evidence']['ndax_dust']??null;
                                if ($conversion) { $dust->consume($this,$pool,$event['row'],$conversion,$result['matches']); }
                            }
                            if ($event['kind'] === 'withdrawal') { $withdrawals[$event['row']['id']] = $taken; }
                        }
                        $completed[$execution] = true;
                        $active->complete($execution);
                        unset($pending[$execution]);
                        $progress = true;
                    }
                    if (!$progress) {
                        $execution = array_key_first($blocked);
                        $currency = array_key_first($blocked[$execution]);
                        $matching = array_values(array_filter($pending[$execution], static fn ($event) => $event['currency'] === $currency));
                        $required = '0';
                        foreach ($matching as $event) { $required = Numbers::add($required, $event['quantity']); }
                        throw new InventoryEvidenceError($matching[0], $required, $blocked[$execution][$currency], $pool, $completed, $groupSize > 1);
                    }
                }
                $soft?->complete($at);
            }
            $dust->finish();
            foreach ($allocations as $a) {
                if ($cooperate) { $cooperate(); }
                $columns = array_keys($a);
                $this->execute('INSERT INTO buys_vs_sells('.implode(',', $columns).') VALUES('.implode(',', array_fill(0, count($a), '?')).')', array_values($a));
            }
            foreach ($withdrawals as $id => $taken) {
                $this->execute('UPDATE operations SET lot_consumptions_json=? WHERE id=?', [Numbers::json((object)$taken),$id]);
            }
            $currentDebits = [];
            foreach ($debits as $key => $entry) {
                $meta = Numbers::decode($entry['row']['metadata_json']);
                $meta['m3']['inventory_debits'] = $entry['debits'];
                $currentDebits[$key] = $entry['debits'];
                $this->execute('UPDATE '.$entry['table'].' SET metadata_json=? WHERE id=?', [Numbers::json($meta),$entry['row']['id']]);
            }
            foreach ($profitEvents as $key=>$receipts) {
                if ($cooperate) { $cooperate(); }
                [$table,$id]=explode(':',$key,2);
                $meta=Numbers::decode($this->rows('SELECT metadata_json FROM '.$table.' WHERE id=?',[$id])[0]['metadata_json']);
                $meta['m3']['profit_accounting']=$receipts;$meta['m3']['financial_semantics']=FinancialSemantics::VERSION;$meta['m3']['receipt_storage']=1;
                $this->execute('UPDATE '.$table.' SET metadata_json=? WHERE id=?',[Numbers::json($meta),$id]);
            }
            $canonical = static function (array $rows): array {
                foreach ($rows as &$r) { unset($r['id'],$r['created_at']); ksort($r); } unset($r);
                usort($rows, static fn ($a, $b) => $a['allocation_key'] <=> $b['allocation_key']);
                return $rows;
            };
            $nonempty = static fn(array $rows): array => array_filter($rows, static fn(array $row): bool => $row !== []);
            // Every owner's checkpoint reflects all currency legs. Repeating
            // the same evidence must leave revisions and checkpoints intact.
            if ($canonical($old) !== $canonical($allocations) || $previousDebits != $currentDebits
                || $nonempty($previousWithdrawals) != $nonempty($withdrawals) || $previousProfit != $profitEvents) {
                foreach ($markets as $market) { $this->touch($account, $market['id']); }
            }
            if ($cooperate === null) { (new ReplayScope($this->db))->remember($account,$marketIds!==null);$replay->rememberRebuild($account); }
        });
    }
}
