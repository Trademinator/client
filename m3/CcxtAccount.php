<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use React\Promise\PromiseInterface;
use RuntimeException;

use function React\Async\async;
use function React\Async\await;

/** Read-only capability surface. No order submission, cancellation, transfer or withdrawal methods. */
final class CcxtAccount
{
    private const MAX_NDAX_FUNDING_RETRIES = 2;
    private object $rest;
    private ?object $pro = null;
    private bool $proMarketsShared = false;
    private array $proWatches = [];
    private int $proWatchSequence = 0;
    private array $options;
    private ?HistorySpool $historySpool=null;
    private ?string $historyDir=null;
    private ?NdaxCoverage $ndaxCoverage=null;
    private int $ndaxBase=0, $ndaxStarted=0;
    private bool $closing=false;
    private array $captureScans=[];
    private array $captureRanges=[];
    private string $captureBoundary='';
    /** Called only after the owner has accepted exact reconciliation. */
    public function acceptCapture(array $batch):void
    {
        if(($batch['complete']??false)!==true || ($batch['capture_identity']??null)!==$this->historyIdentity()){return;}
        if (($batch['started_at_ms']??null)===$this->ndaxStarted) { $this->ndaxCoverage?->accept(); }
        foreach($batch['capture_scans']??[] as $id){$this->historySpool?->discard($id);}
        foreach($batch['capture_ranges']??[] as $id){$this->historySpool?->acceptRange($id);}
    }
    private function beginCapture(array $context):void
    {
        $this->captureScans=$this->captureRanges=[];
        $this->historySpool?->cleanup();
        $this->captureBoundary=hash('sha256',Numbers::json([$context['since_ms']??null,$context['transfer_since_ms']??null,
            $context['history_proof']['boundary']??null,isset($context['cutoff_ms'])?'weekly':'wallet',$this->account,$this->settings,Profit::identity(),FinancialSemantics::VERSION]));
    }
    public function historyIdentity():string{return hash('sha256',Numbers::json([$this->exchange,$this->account['account_id']??null,$this->rest->apiKey??null,$this->rest->uid??null]));}
    public function historyDirectory(string $directory):void{$this->historySpool=new HistorySpool($directory);$this->historyDir=$directory;}
    private array $requestContext = [];
    private array $progress = [];
    private array $httpStart = [];
    private ?\WeakMap $failureContexts = null;
    public function __construct(private string $exchange, private array $settings, private array $account, ?object $rest = null, ?object $pro = null)
    {
        if (!preg_match('/^[a-z][a-z0-9]{1,40}$/D', $exchange)) {
            throw new RuntimeException('Invalid exchange ID.');
        }
        $this->options = ['enableRateLimit' => true,'timeout' => $settings['timeout_ms'],'newUpdates' => true,'number' => 'strval','options' => ['defaultType' => 'spot']];
        if ($rest === null) {
            $class = match ($exchange) { 'bitso' => BitsoReadClient::class, 'kraken' => KrakenReadClient::class,
                'cryptocom' => CryptocomReadClient::class, 'ndax' => NdaxReadClient::class, default => '\\ccxt\\async\\'.$exchange };
            if (!class_exists($class)) {
                throw new RuntimeException('Exchange is unavailable in installed CCXT.');
            }
            $this->options += Settings::ccxtCredentials($exchange, $account);
            $rest = new $class($this->options);
            $class = '\\ccxt\\pro\\'.$exchange;
            if (class_exists($class)) {
                $pro = new $class($this->options);
            }
        }
        $this->rest = $rest;
        $this->pro = $pro;
    }
    public function supports(string $method): bool
    {
        return in_array($this->rest->has[$method] ?? false, [true,'emulated'], true);
    }
    public function wsCapabilities(): array
    {
        $out = [];
        foreach (['watchBalance' => 'balance','watchOrders' => 'orders','watchMyTrades' => 'trades','watchTicker' => 'ticker'] as $key => $value) {
            if (($this->pro->has[$key] ?? false) === true) {
                $out[] = $value;
            }
        }return $out;
    }
    /** Historical inventory markets can be delisted. Kraken's executions
     * stream covers the entire wallet without a per-symbol filter. */
    public function watchScope(string $channel,array $symbols):array
    {
        if ($this->exchange!=='kraken') { return $symbols; }
        if (in_array($channel,['orders','trades'],true)) { return [null]; }
        if ($channel!=='ticker') { return $symbols; }
        $markets=$this->rest->markets??[];
        return array_values(array_filter($symbols,static fn($s)=>isset($markets[$s])
            && ($markets[$s]['spot']??false) && ($markets[$s]['active']??true)));
    }

    public function watch(string $channel, ?string $symbol = null): PromiseInterface
    {
        $pro=$this->pro;
        return async(function()use($channel,$symbol,$pro) {
            if($pro===null || $this->closing){throw new RuntimeException('Account WebSocket is closed.');}
            if(!$this->proMarketsShared && method_exists($pro,'set_markets_from_exchange')) {
                // CCXT coalesces concurrent REST loads. Share its complete catalogue,
                // including non-spot history and exchange helper maps; never filter it.
                await($this->rest->load_markets());
                if($this->closing || $pro!==$this->pro){throw new RuntimeException('Account WebSocket was replaced.');}
                if(!$this->proMarketsShared){$this->shareProMarkets();}
                if(!$this->proMarketsShared){throw new RuntimeException('Account market catalogue is unavailable.');}
            }
            $pending=match($channel) {
                'balance' => $pro->watch_balance(),'orders' => $pro->watch_orders($symbol),
                'trades' => $pro->watch_my_trades($symbol),'ticker' => $pro->watch_ticker($symbol),default => throw new RuntimeException('Unsupported watch channel.')
            };
            $id=++$this->proWatchSequence;$this->proWatches[$id]=$pending;
            try{return await($pending);}
            finally{unset($this->proWatches[$id]);}
        })();
    }

    private function shareProMarkets():void
    {
        if($this->pro!==null && method_exists($this->pro,'set_markets_from_exchange') && !empty($this->rest->markets)) {
            $this->pro->set_markets_from_exchange($this->rest);
            $this->proMarketsShared=true;
        }
    }
    public function publicClient(): object
    {
        return $this->rest;
    }
    /** Share CCXT throttling and credentials without altering capture cursors or progress. */
    public function wallet():PromiseInterface
    {
        return async(function():array {
            return Normalize::balances(await($this->rest->fetch_balance()));
        })();
    }

    public function snapshot(array $context, ?\Closure $ndaxCheckpoint = null): PromiseInterface
    {
        return async(function () use ($context, $ndaxCheckpoint): array {
            $started = (int)floor(microtime(true) * 1000);
            $this->ndaxCoverage=null;
            $this->ndaxStarted=$started;
            $this->ndaxBase=$context['transfer_since_ms']??$context['since_ms'];
            $this->httpStart=($this->rest instanceof NdaxReadClient || $this->rest instanceof BitsoReadClient) ? $this->rest->httpCounters() : [];
            $this->beginCapture($context);
            $this->requestContext = [];
            $this->progress = ['requests_started' => 0, 'requests_finished' => 0];
            $cryptocom = $this->rest instanceof CryptocomReadClient;
            $cryptoOrders = $cryptoReport = [];
            if ($cryptocom) {
                // Full order totals and late-settling funding require the original
                // configured/Hard H0 boundary, not an incremental overlap cursor.
                $cryptoSince = $context['transfer_since_ms'] ?? $context['since_ms'];
                $cryptoUntil = $started + 1;
                $this->requestContext = ['operation' => 'cryptocom_history_coverage',
                    'phase' => 'history_configuration', 'since_ms' => $cryptoSince, 'until_ms' => $cryptoUntil];
                CryptocomHistory::requireCoverage($cryptoSince, $cryptoUntil);
                foreach (['fetch_my_trades','fetch_open_orders','fetch_order_trades','fetch_ledger',
                    'fetch_deposits','fetch_withdrawals'] as $method) {
                    if (($this->account['history_params'][$method] ?? []) !== []) {
                        throw new RuntimeException('Crypto.com account history requires the built-in unfiltered policy.');
                    }
                }
                $this->rest->cryptocom_begin_capture();
                $cryptoHistory = $this->cryptoCollector($cryptoSince,$cryptoUntil);
            }
            $loaded = $this->read('load_markets');
            $balanceBefore = Normalize::balances($this->read('fetch_balance', [], ['phase' => 'opening_balance']));
            $startupGuard=$context['startup_guard']??null;
            $startupGuard?->__invoke();
            $symbols = $context['symbols'];
            // Some exchanges require a symbol for private trade history. Scan all spot markets
            // to include manual activity outside the subscription list; CCXT limits every call.
            foreach ($loaded as $market) {
                if (($market['spot'] ?? false) && !empty($market['symbol'])) {
                    $symbols[] = $market['symbol'];
                }
            }
            $symbols = array_values(array_unique(array_filter($symbols, static fn ($symbol) => isset($loaded[$symbol]))));
            $trades = [];
            $orders = [];
            $open = [];
            $operations = [];
            $transferLabels = [];
            $unclassifiedMovements = [];
            $since = $context['since_ms'];
            $kraken = $this->rest instanceof KrakenReadClient;
            $accountWide = $this->rest instanceof BitsoReadClient || $kraken || $cryptocom;
            if ($kraken) {
                // Complete trade identities are needed to verify every order's
                // fills. Keep the original H0/configured boundary for both scans.
                // Do not silently substitute the incremental overlap cursor.
                $tradeSince = $context['transfer_since_ms'] ?? $since;
                $rawTrades = $this->krakenHistory('trades', $tradeSince, $started);
                $startupGuard?->__invoke();
                $walletLedger = $this->krakenHistory('ledger', $tradeSince, $started);
                $startupGuard?->__invoke();
                $feeLedger = array_values(array_filter($walletLedger,static fn($row)=>$row['type']==='trade'));
                $this->requestContext = ['operation'=>'kraken_fee_matching','phase'=>'ledger_reconciliation'];
                foreach (KrakenReadClient::actualFees($rawTrades, $feeLedger) as $trade) {
                    $trades[$trade['symbol'].'|'.$trade['id']] = $trade;
                }
                $rawOrders = $this->read('fetch_open_orders', [null,null,null,['trades'=>true]],
                    ['phase'=>'kraken_account_open_orders']);
                if (!is_array($rawOrders) || !array_is_list($rawOrders)) {
                    throw new RuntimeException('Invalid Kraken open-order list.');
                }
                foreach ($rawOrders as $row) {
                    $row['cost']=null;
                    $o = Normalize::order($row);
                    if (isset($orders[$o['id']]) || !in_array($o['status'],['open','partially_filled'],true)) {
                        throw new RuntimeException('Invalid Kraken open-order list.');
                    }
                    // CCXT derives order cost from average price; the verified
                    // ledger gross quote movements are authoritative instead.
                    $o['cost'] = null;
                    $orders[$o['id']] = $o;
                    $open[$o['id']] = $row;
                }
            } elseif ($cryptocom) {
                foreach ($cryptoHistory->collect('trades', $cryptoSince, $cryptoUntil) as $entry) {
                    $trade = $entry['data'];
                    $trades[$trade['symbol'].'|'.$trade['id']] = $trade;
                }
                $startupGuard?->__invoke();
                foreach ($this->read('cryptocom_open_orders', [], ['phase' => 'cryptocom_account_open_orders']) as $entry) {
                    $order = $entry['order'];
                    if (isset($orders[$order['id']]) || !in_array($order['status'], ['open','partially_filled'], true)) {
                        throw new RuntimeException('Invalid Crypto.com open-order list.');
                    }
                    $orders[$order['id']] = $order;
                    $cryptoOrders[$order['id']] = $entry;
                    $open[$order['id']] = $entry;
                }
            } else {
                $historySymbols = $accountWide ? [null] : $symbols;
                [$trades, $orders] = $this->scanTradesAndOpenOrders($historySymbols, $since);
                $open = array_fill_keys(array_keys($orders), true);
                if ($ndaxCheckpoint !== null && $this->exchange === 'ndax') {
                    // Save only a digest of the two lists before adding per-order details.
                    $scan = self::scanDigest($trades, $orders);
                }
            }
            $historicalSymbols = [];
            $historyOnlyCount = 0;
            $wanted = $context['known_orders'];
            $observedByOrder = [];
            foreach ($trades as $trade) {
                $wanted[$trade['order']] = $trade['symbol'];
                $observedByOrder[$trade['order']][] = $trade;
            }
            foreach ($orders as $order) {
                $wanted[$order['id']] = $order['symbol'];
            }
            foreach ($wanted as $id => $symbol) {
                $startupGuard?->__invoke();
                if (in_array($this->exchange,['ndax','binance','bitso'],true) && (isset($context['terminal_match']) || ($this->exchange==='ndax' && isset($context['startup_match'])))
                    && !isset($orders[$id]) && !isset($context['known_orders'][$id])) {
                    $match = ($context['terminal_match']??$context['startup_match'])((string)$id, $symbol, $observedByOrder[$id] ?? []);
                    if ($match !== null) {
                        $orders[$id] = $match;
                        $this->progress['orders_reused'] = ($this->progress['orders_reused'] ?? 0) + 1;
                        continue;
                    }
                }
                // Absence from open-orders never means filled or cancelled.
                if (!isset($orders[$id])) {
                    try {
                        if ($cryptocom) {
                            $cryptoOrders[$id] = $this->read('cryptocom_order', [(string)$id],
                                ['symbol' => $symbol, 'phase' => 'cryptocom_order_verification']);
                            $orders[$id] = $cryptoOrders[$id]['order'];
                        } else {
                            $rawOrder = $this->read('fetch_order', [(string)$id, $symbol], ['symbol' => $symbol]);
                            if ($kraken) { $rawOrder['cost']=null; }
                            $orders[$id] = Normalize::order($rawOrder);
                        }
                        if ($kraken) {
                            $orders[$id]['cost'] = null;
                            KrakenReadClient::verifyOrder($rawOrder, $orders[$id], $observedByOrder[$id] ?? []);
                        }
                    } catch (\Throwable $error) {
                        // Bitso removes terminal order details after about one hour. Verify
                        // ownership and amounts using full order trades; never invent FILLED.
                        $missing = $this->exchange === 'bitso' &&
                            (is_a($error, 'ccxt\\OrderNotFound') || (SyncDiagnostics::describe($error, 'bitso')['exchange_code'] ?? null) === '0312');
                        $observed = $observedByOrder[$id] ?? [];
                        if (!$missing || is_a($error, 'ccxt\\AuthenticationError') || is_a($error, 'ccxt\\PermissionDenied')
                            || is_a($error, 'ccxt\\AccountSuspended') || isset($context['known_orders'][$id]) || $observed === [] || !$this->supports('fetchOrderTrades')) {
                            throw $error;
                        }
                        // The documented order-trades endpoint returns the full set; no
                        // limit/since/cursor or configurable origin_id can truncate/redirect it.
                        $rows = $this->read('fetch_order_trades', [(string)$id, $symbol, null, null, []],
                            ['symbol' => $symbol, 'phase' => 'historical_order_verification']);
                        if (!is_array($rows)) { throw new RuntimeException('Invalid history page.'); }
                        $history = HistoricalOrder::summarize((string)$id, $symbol, $observed, array_map(Normalize::trade(...), $rows), $started);
                        $orders[$id] = $history['order'];
                        foreach ($history['trades'] as $trade) {
                            $trades[$trade['symbol'].'|'.$trade['id']] = $trade;
                        }
                        $historicalSymbols[$accountWide ? '' : $symbol][] = (string)$id;
                        ++$historyOnlyCount;
                    }
                }
                $o = $orders[$id];
                if ($o['id'] !== (string)$id || $o['symbol'] !== $symbol) {
                    throw new RuntimeException('Trade/order identity mismatch.');
                }
                if ($o['status'] === 'history_only') { continue; }
                if ($cryptocom) { continue; } // Verify complete capture against order aggregates below.
                if ($kraken) {
                    if (isset($open[$id])) {
                        KrakenReadClient::verifyOrder($open[$id], $o, $observedByOrder[$id] ?? []);
                    }
                    continue;
                }
                if (bccomp($o['filled'], '0', 24) > 0 && $this->supports('fetchOrderTrades')) {
                    // Only the verified native NDAX scan proves full account coverage.
                    // Never infer cancellation from absence in the open list.
                    if ($this->exchange==='ndax' && $o['status']==='cancelled' && isset($context['cancelled_match'])
                        && !isset($open[$id]) && !isset($context['known_orders'][$id])
                        && $since===$this->ndaxBase && ($this->account['history_params']['fetch_order_trades']??[])===[]
                        && in_array($this->progress['ndax_scans'][0]['strategy']??null,['account_verified','compared_equal'],true)
                        && ($context['cancelled_match'])($o,$observedByOrder[$id]??[])) {
                        $this->progress['cancelled_fill_lists_saved']=($this->progress['cancelled_fill_lists_saved']??0)+1;
                        continue;
                    }
                    foreach ($this->history('fetch_order_trades', $symbol, null, (string)$id) as $row) {
                        $trade = Normalize::trade($row);
                        if (isset($trades[$trade['symbol'].'|'.$trade['id']]) && $trades[$trade['symbol'].'|'.$trade['id']] !== $trade) {
                            throw new RuntimeException('Conflicting exchange trade identity.');
                        }
                        $trades[$trade['symbol'].'|'.$trade['id']] = $trade;
                    }
                }
            }
            foreach ($historicalSymbols as $symbol => $ids) {
                // Confirm the complete open-order list again after the history fetch.
                foreach ($this->history('fetch_open_orders', $symbol === '' ? null : $symbol, null) as $row) {
                    if (in_array((string)($row['id'] ?? ''), $ids, true)) {
                        throw new RuntimeException('Historical order appeared in the open-order confirmation; retry synchronization.');
                    }
                }
            }
            $ledgerFallback = !$this->supports('fetchWithdrawals') || !$this->supports('fetchDeposits');
            if ($ledgerFallback && !$this->supports('fetchLedger')) {
                throw new RuntimeException('CCXT lacks complete transfer history for this exchange.');
            }
            if ($cryptocom) {
                foreach (['deposits' => 'deposit', 'withdrawals' => 'withdrawal'] as $kind => $operationKind) {
                    foreach ($cryptoHistory->collect($kind, $cryptoSince, $cryptoUntil) as $entry) {
                        $op = Normalize::operation($entry['data'], $operationKind);
                        if ($op !== null) { $operations[$op['id']] = $op; }
                    }
                }
                $journal = array_column($cryptoHistory->collect('ledger', $cryptoSince, $cryptoUntil), 'data');
                $this->requestContext = ['operation' => 'cryptocom_ledger_audit', 'phase' => 'ledger_reconciliation'];
                CryptocomLedgerEvidence::verifyOrders($cryptoOrders, array_values($trades));
                $cryptoReport = CryptocomLedgerEvidence::audit($journal, array_values($trades), array_values($operations));
                $afterOpen = [];
                foreach ($this->read('cryptocom_open_orders', [], ['phase' => 'cryptocom_confirm_open_orders']) as $entry) {
                    $order = $entry['order'];
                    if (isset($afterOpen[$order['id']]) || !in_array($order['status'], ['open','partially_filled'], true)) {
                        throw new RuntimeException('Invalid Crypto.com open-order list.');
                    }
                    $afterOpen[$order['id']] = $entry;
                }
                ksort($open); ksort($afterOpen);
                if ($open !== $afterOpen) { throw new RuntimeException('Crypto.com open orders changed during reconciliation.'); }
                $cryptoReport['cryptocom_history_coverage'] = $cryptoHistory->report($cryptoSince, $cryptoUntil);
            } elseif ($ledgerFallback) {
                $ledgerSince=$context['transfer_since_ms']??$since;
                [$operations,$transferLabels,$unclassifiedMovements]=$this->ledgerTransfers($ledgerSince);
            } elseif (isset($scan)) {
                // No history cache survives this call. Before reusing the verified
                // orders, repeat both account-wide lists and compare every field.
                $transferSince = $context['transfer_since_ms'] ?? $since;
                $changed = $ndaxCheckpoint();
                for ($attempt = 0; ; ++$attempt) {
                    if ($changed) {
                        $this->progress['ndax_history_rechecks'] = ($this->progress['ndax_history_rechecks'] ?? 0) + 1;
                        $fresh = $this->scanTradesAndOpenOrders($historySymbols, $since);
                        if (self::scanDigest(...$fresh) !== $scan) {
                            throw new RuntimeException('NDAX trades or open orders changed during history verification.');
                        }
                        unset($fresh);
                        // Another wallet may have invalidated during the list scan.
                        // Start the all-account guard BEFORE reading fresh funding.
                        $ndaxCheckpoint();
                        $opening = Normalize::balances($this->read('fetch_balance', [], ['phase' => 'funding_balance']));
                        if ($opening !== $balanceBefore) {
                            throw new RuntimeException('NDAX wallet changed during history verification.');
                        }
                    }
                    [$operations, $transferLabels, $tickets] = $this->readTransfers($transferSince);
                    $balance = $this->closingBalance($balanceBefore);
                    // Discard both funding lists on a late foreign invalidation.
                    // Leave the final comparison to Runtime if the retry budget is spent.
                    if ($attempt >= self::MAX_NDAX_FUNDING_RETRIES || !$ndaxCheckpoint()) { break; }
                    $changed = true;
                }
            } else {
                // Transfer status may settle long after its creation timestamp.
                $transferSince = $context['transfer_since_ms'] ?? $since;
                [$operations, $transferLabels, $tickets] = $this->readTransfers($transferSince);
            }
            if ($kraken) {
                $this->requestContext=['operation'=>'kraken_ledger_audit','phase'=>'ledger_reconciliation'];
                $audit=KrakenMovements::audit($walletLedger,$operations,$balanceBefore,$tradeSince);
                $operations+=$audit['credits'];
                foreach ($audit['reviews'] as $movement) {
                    $unclassifiedMovements[$movement['source_ref']]=$movement;
                }
                $confirmed = $this->read('fetch_open_orders', [null,null,null,['trades'=>true]],
                    ['phase'=>'kraken_confirm_open_orders']);
                if (!is_array($confirmed) || !array_is_list($confirmed)) {
                    throw new RuntimeException('Invalid Kraken open-order list.');
                }
                $afterOpen=[];
                foreach ($confirmed as $raw) {
                    $raw['cost']=null;$order=Normalize::order($raw);
                    if (isset($afterOpen[$order['id']])) { throw new RuntimeException('Invalid Kraken open-order list.'); }
                    KrakenReadClient::verifyOrder($raw,$order,$observedByOrder[$order['id']]??[]);
                    $afterOpen[$order['id']]=$order;
                }
                $beforeOpen=array_intersect_key($orders,$open);
                ksort($beforeOpen);ksort($afterOpen);
                if ($beforeOpen!==$afterOpen) { throw new RuntimeException('Kraken open orders changed during reconciliation.'); }
            }
            if (!isset($balance)) { $balance = $this->closingBalance($balanceBefore); }
            $quotes = [];
            foreach ($context['symbols'] as $symbol) {
                $startupGuard?->__invoke();
                if (isset($loaded[$symbol]) && $this->supports('fetchTicker')) {
                    try {
                        $quotes[$symbol] = Normalize::quote($this->read('fetch_ticker', [$symbol], ['symbol' => $symbol]));
                    } catch (\Throwable) {/* Quote failure does not invent a price or authorize future execution. */
                    }
                }
            }
            $at = (int)floor(microtime(true) * 1000);
            return ['capture_identity'=>$this->historyIdentity(),'capture_scans'=>array_keys($this->captureScans),'capture_ranges'=>array_keys($this->captureRanges),'at_ms' => $at,'started_at_ms' => $started,'since_ms' => $since,'balances' => $balance,'orders' => array_values($orders),'trades' => array_values($trades),
                'ndax_cad_tickets' => $tickets ?? [],
                'operations' => array_values($operations),'transfer_labels' => $transferLabels,
                'unclassified_movements' => array_values($unclassifiedMovements),
                'movement_scope'=>['account'=>$this->account['account_id']??null,'exchange'=>$this->exchange,
                    'since_ms'=>$kraken?$tradeSince:($cryptoSince??$ledgerSince??$since)],
                'markets' => $loaded,'quotes' => $quotes,'complete' => true,'prices' => [],'history_only_orders' => $historyOnlyCount]
                + ($kraken ? $audit['report']
                    + ['kraken_trade_ledger_verified'=>true,
                    'kraken_transfer_history_verified'=>$audit['funding_verified'] && $audit['reviews']===[],
                    'kraken_funding_ledger_verified'=>$audit['funding_verified'],
                    'kraken_fork_fingerprints'=>$audit['fork_fingerprints'],
                    'kraken_ledger_entry_count'=>$audit['entry_count'],'kraken_ledger_summary'=>$audit['summary'],
                    'kraken_income_credit_count'=>count($audit['credits']),
                    'kraken_ledger_review_count'=>count($audit['reviews']),
                    'kraken_ledger_reviews'=>array_map(KrakenMovements::project(...),array_slice($audit['reviews'],0,100))] : $cryptoReport);
        })()->then(null, function (\Throwable $error): never {
            $this->failureContexts ??= new \WeakMap();
            $this->failureContexts[$error] = array_merge($this->requestContext,
                $this->rest instanceof BitsoReadClient ? $this->rest->failureContext($error) : []);
            // Preserve the exact exception class for existing authentication/retry handling.
            throw $error;
        });
    }
    private function ledgerTransfers(int $ledgerSince):array
    {
        $operations=$transferLabels=$unclassifiedMovements=[];
        $ledgerRows=$this->history('fetch_ledger', null, $ledgerSince);
        if(!is_array($ledgerRows)){$ledgerRows=iterator_to_array($ledgerRows,false);}
        $referenceCounts=[];
        foreach ($ledgerRows as $row) {
            if (is_string($row['referenceId']??null) && $row['referenceId']!=='') {
                $ref=hash('sha256',$row['referenceId']);
                $referenceCounts[$ref]=($referenceCounts[$ref]??0)+1;
            }
        }
        foreach ($ledgerRows as $row) {
            $kind = MovementClassifier::safeKind($row['type'] ?? null);
            if (!in_array($kind, ['transaction','deposit','withdrawal'], true)) {
                if (($row['status'] ?? null) === 'ok'
                    && MovementClassifier::classify($this->exchange, $kind)['decision'] !== 'recognized') {
                    $amount = $row['amount'] ?? null;
                    if (is_float($amount) || is_int($amount)) { $amount = abs($amount); }
                    elseif (is_string($amount) && str_starts_with($amount, '-')) { $amount = substr($amount, 1); }
                    $amount = Numbers::decimal($amount);
                    if (bccomp($amount, '0', 24) <= 0) { throw new RuntimeException('Unclassified movement amount must be positive.'); }
                    $ref = hash('sha256', Normalize::id($row['id'] ?? null));
                    $movement = ['source_ref' => $ref, 'kind' => $kind,
                        'currency' => Normalize::currency($row['currency'] ?? null), 'amount' => $amount,
                        'timestamp' => Normalize::timestamp($row),
                        'direction' => in_array($row['direction'] ?? null, ['in','out'], true) ? $row['direction'] : null];
                    // A missing fee is unknown. Only an explicitly fee-free
                    // pair with one authoritative reference can be proposed.
                    if ($kind==='transfer' && is_string($row['referenceId']??null) && $row['referenceId']!==''
                        && isset($row['fee']['cost']) && Numbers::decimal($row['fee']['cost'])==='0'
                        && Normalize::fees($row)===[]) {
                        $group=hash('sha256',$row['referenceId']);
                        $movement+=['reference_hash'=>$group,'reference_group_size'=>$referenceCounts[$group],
                            'fee_present'=>false];
                    }
                    if (isset($unclassifiedMovements[$ref]) && $unclassifiedMovements[$ref] !== $movement) {
                        throw new RuntimeException('Conflicting unclassified movement financial evidence.');
                    }
                    $unclassifiedMovements[$ref] = $movement;
                }
                continue;
            }
            $direction = $row['direction'] ?? null;
            if (in_array($kind, ['deposit','withdrawal'], true)) {
                $expectedDirection = $kind === 'deposit' ? 'in' : 'out';
                if ($direction !== null && $direction !== $expectedDirection) {
                    throw new RuntimeException('Ledger transfer direction conflicts with its type.');
                }
                $direction = $expectedDirection;
            }
            if (!in_array($direction, ['in','out'], true)) {
                throw new RuntimeException('Ledger transfer direction is unknown.');
            }
            $row['id'] = $row['referenceId'] ?? $row['id'];
            $row['amount'] = ltrim((string)$row['amount'], '-');
            $op = Normalize::operation($row, $direction === 'in' ? 'deposit' : 'withdrawal');
            if ($op !== null) {
                $operations[$op['id']] = $op;
                $label = TransferLabels::suggest($this->exchange, $row, $op['kind']);
                if ($label !== null) { $transferLabels[$op['id']] = $label; }
            }
        }
        return [$operations,$transferLabels,$unclassifiedMovements];
    }

    /** Immutable-event evidence only. Never supply this result to live wallet reconciliation. */
    public function weeklyHistory(array $context):PromiseInterface
    {
        return async(function () use ($context):array {
            $this->beginCapture($context);
            $this->progress=['requests_started'=>0,'requests_finished'=>0];
            $since=$context['since_ms'];
            $until=$context['cutoff_ms']+1;
            $loaded=$this->read('load_markets');
            $trades=$operations=$reviews=$extra=[];
            if ($this->rest instanceof CryptocomReadClient) {
                CryptocomHistory::requireCoverage($since,$until);
                $this->rest->cryptocom_begin_capture();
                $history=$this->cryptoCollector($since,$until);
                $trades=array_column($history->collect('trades',$since,$until),'data');
                foreach (['deposits'=>'deposit','withdrawals'=>'withdrawal'] as $kind=>$type) {
                    foreach ($history->collect($kind,$since,$until) as $entry) {
                        $op=Normalize::operation($entry['data'],$type);
                        if ($op!==null) { $operations[]=$op; }
                    }
                }
                $journal=array_column($history->collect('ledger',$since,$until),'data');
                CryptocomLedgerEvidence::audit($journal,$trades,$operations);
            } else {
                $kraken=$this->rest instanceof KrakenReadClient;
                if ($kraken) {
                    $wallet=$context['cutoff_balances'];
                    $raw=$this->krakenHistory('trades',$since,$until);
                    $ledger=$this->krakenHistory('ledger',$since,$until);
                    $fees=array_values(array_filter($ledger,static fn($row)=>$row['type']==='trade'));
                    $trades=KrakenReadClient::actualFees($raw,$fees);
                } else {
                    $symbols=[];
                    foreach ($loaded as $market) {
                        if (($market['spot']??false) && !empty($market['symbol'])) { $symbols[]=$market['symbol']; }
                    }
                    if ($this->rest instanceof BitsoReadClient) { $symbols=[null]; }
                    elseif (!$symbols || array_diff($context['symbols'],$symbols)) {
                        throw new RuntimeException('Incomplete weekly market coverage.');
                    }
                    foreach (array_unique($symbols) as $symbol) {
                        foreach ($this->history('fetch_my_trades',$symbol,$since) as $row) {
                            $trades[]=Normalize::trade($row);
                        }
                    }
                }
                if ($this->supports('fetchDeposits') && $this->supports('fetchWithdrawals')) {
                    [$operations]=$this->readTransfers($since);
                } elseif ($this->supports('fetchLedger')) {
                    [$operations,,$reviews]=$this->ledgerTransfers($since);
                } else { throw new RuntimeException('Incomplete weekly funding history.'); }
                if ($kraken) {
                    $operations=array_filter($operations,fn($op)=>$op['timestamp']<$until);
                    $audit=KrakenMovements::audit($ledger,$operations,$wallet,$since);
                    if (!$audit['funding_verified']) { throw new RuntimeException('Unverified weekly funding.'); }
                    $operations+=$audit['credits'];
                    $reviews=$audit['reviews'];
                    $extra=$audit['report']+['kraken_funding_ledger_verified'=>true,'kraken_trade_ledger_verified'=>true,
                        'kraken_fork_fingerprints'=>$audit['fork_fingerprints'],'kraken_ledger_review_count'=>count($reviews)];
                }
            }
            $within=static fn($row)=>$row['timestamp']>=$since && $row['timestamp']<$until;
            return ['capture_identity'=>$this->historyIdentity(),'capture_scans'=>array_keys($this->captureScans),'capture_ranges'=>array_keys($this->captureRanges),'history_complete'=>true,'since_ms'=>$since,'at_ms'=>(int)floor(microtime(true)*1000),
                'trades'=>array_values(array_filter($trades,$within)),'operations'=>array_values(array_filter($operations,$within)),
                'unclassified_movements'=>array_values(array_filter($reviews,$within)),
                'movement_scope'=>['account'=>$this->account['account_id'],'exchange'=>$this->exchange,'since_ms'=>$since]]+$extra;
        })();
    }

    /** CCXT's pinned NDAX adapter already traverses all 100-row pages for a
     * non-null since. A null unified limit keeps it from slicing the result
     * back to the first 100 fills and downloading each remaining page again. */
    private function ndaxList(?string $symbol,int $since,array $catalogue):array
    {
        $rows=$this->read('fetch_my_trades',[$symbol,$since,null,[]],
            ['symbol'=>$symbol,'since_ms'=>$since,'pagination_mode'=>'ndax_native']);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Invalid NDAX history list.');
        }
        $out=[];
        foreach ($rows as $row) {
            $fill=Normalize::trade($row);
            $pair=$fill['symbol'];
            $id=$pair.'|'.$fill['id'];
            if (!isset($catalogue[$pair]) || ($symbol!==null && $symbol!==$pair)
                || (string)($row['info']['InstrumentId']??'')!==$catalogue[$pair]
                || $fill['timestamp']<$since || isset($out[$id])) {
                throw new RuntimeException('Invalid NDAX trade identity or coverage.');
            }
            $out[$id]=$fill;
        }
        return $out;
    }

    private function ndaxTrades(array $symbols,int $since,string &$strategy):array
    {
        $catalogue=[];
        foreach ($symbols as $symbol) {
            $id=(string)($this->rest->markets[$symbol]['id']??'');
            if ($id==='') { throw new RuntimeException('Missing NDAX instrument identity.'); }
            $catalogue[$symbol]=$id;
        }
        ksort($catalogue,SORT_STRING);
        $base=$this->ndaxBase;
        $wide=null;
        $strategy='per_market';
        if ($base<=$since && $catalogue && count(array_unique($catalogue))===count($catalogue)) {
            $scope=hash('sha256',serialize(['ndax-v1',$this->historyIdentity(),$base,$catalogue,
                $this->account,$this->rest->options['accountId']??null,$this->rest->options['omsId']??1,
                \Composer\InstalledVersions::getReference('ccxt/ccxt'),FinancialSemantics::VERSION]));
            $this->ndaxCoverage??=new NdaxCoverage($this->historyDir,$scope,$this->account['account_id']);
            try {
                $this->rest->startWideRead();
                $wide=$this->ndaxList(null,$base,$catalogue);
            } catch (NdaxWideLimit|\ccxt\NotSupported $unavailable) {
                // Only an explicit capability/size limit can replace the wide
                // request. Authentication, transport and malformed data propagate.
                $strategy='per_market_limit';
            } finally {
                $this->rest->endWideRead();
            }
        }
        if ($wide!==null) {
            $digest=self::scanDigest($wide,[]);
            if ($this->ndaxCoverage->matches($digest)) {
                $strategy='account_verified';
                // Preserve the Client's market order and CCXT's within-market order.
                $byMarket=[];
                foreach ($wide as $key=>$fill) {
                    if ($fill['timestamp']>=$since) { $byMarket[$fill['symbol']][$key]=$fill; }
                }
                $ordered=[];
                foreach ($symbols as $symbol) { $ordered+=$byMarket[$symbol]??[]; }
                return $ordered;
            }
        }
        $reference=[];
        foreach ($symbols as $symbol) {
            $reference+=$this->ndaxList($symbol,$wide===null?$since:$base,$catalogue);
        }
        if ($wide!==null) {
            $strategy=$this->ndaxCoverage->compare($wide,$reference,$digest)
                ? 'compared_equal' : 'per_market_incomplete';
        }
        return array_filter($reference,static fn($t)=>$t['timestamp']>=$since);
    }

    private function scanTradesAndOpenOrders(array $symbols, int $since): array
    {
        $before=$this->rest instanceof NdaxReadClient ? $this->rest->httpCounters() : [];
        $trades = $orders = [];
        // NDAX GetOpenOrders is account-wide. CCXT applies symbol and limit locally.
        // Always read a fresh, untruncated list, including on checkpoint retries.
        $wide=$this->exchange==='ndax' && ($this->account['history_params']['fetch_open_orders']??[])===[];
        $strategy='configured';
        $native=$wide && $this->rest instanceof NdaxReadClient
            && ($this->account['history_params']['fetch_my_trades']??[])===[]
            && method_exists($this->rest,'ndaxTradePages');
        if ($native) { $trades=$this->ndaxTrades($symbols,$since,$strategy); }
        foreach ($native?[]:$symbols as $symbol) {
            foreach ($this->history('fetch_my_trades', $symbol, $since) as $row) {
                $trade = Normalize::trade($row);
                $key = $trade['symbol'].'|'.$trade['id'];
                if ($this->exchange === 'ndax' && isset($trades[$key]) && $trades[$key] !== $trade) {
                    throw new RuntimeException('Conflicting exchange trade identity.');
                }
                $trades[$key] = $trade;
            }
            if ($wide) { continue; }
            foreach ($this->history('fetch_open_orders', $symbol, null) as $row) {
                $order = Normalize::order($row);
                $orders[$order['id']] = $order;
            }
        }
        if ($wide) {
            $rows=$this->read('fetch_open_orders',[null,null,null,[]],['phase'=>'ndax_account_open_orders']);
            if (!is_array($rows) || !array_is_list($rows)) { throw new RuntimeException('Invalid NDAX open-order list.'); }
            foreach ($rows as $row) {
                $order=Normalize::order($row);
                if (!in_array($order['symbol'],$symbols,true) || isset($orders[$order['id']])
                    || !in_array($order['status'],['open','partially_filled'],true)) {
                    throw new RuntimeException('Invalid NDAX open-order identity or status.');
                }
                $orders[$order['id']]=$order;
            }
        }
        if ($before) {
            $this->progress['ndax_scans'][]=$this->rest->sinceCounters($before)+[
                'strategy'=>$strategy,'markets'=>count($symbols),'fills'=>count($trades)];
        }
        return [$trades, $orders];
    }

    private static function scanDigest(array $trades, array $orders): string
    {
        ksort($trades, SORT_STRING);
        ksort($orders, SORT_STRING);
        return hash('sha256', serialize([$trades, $orders]));
    }

    private function readTransfers(int $transferSince): array
    {
        $tickets = $operations = $transferLabels = [];
        foreach (['fetch_deposits' => 'deposit','fetch_withdrawals' => 'withdrawal'] as $method => $kind) {
            foreach ($this->history($method, null, $transferSince) as $row) {
                $op = Normalize::operation($row, $kind);
                if ($op !== null) {
                    $operations[$op['id']] = $op;
                    // Bitso has already classified before scrubbing native metadata.
                    // A null result must not become a guess from the redacted row.
                    $label = $this->rest instanceof BitsoReadClient
                        ? ($row['m3_transfer_label'] ?? null)
                        : TransferLabels::suggest($this->exchange, $row, $kind);
                    if ($this->exchange === 'ndax' && TransferLabels::cadTicket($row, $kind)) {
                        $tickets[$op['id']] = true;
                    }
                    if ($label !== null) { $transferLabels[$op['id']] = $label; }
                }
            }
        }
        if ($this->exchange==='ndax') {
            $rows=$this->read('fetch_ledger',[null,null,null,['Depth'=>10000,'rejectAtDepth'=>true]],
                ['phase'=>'ndax_account_ledger']);
            NdaxMovements::collect($rows,$transferSince,$operations,$transferLabels);
        }
        return [$operations, $transferLabels, $tickets];
    }

    private function closingBalance(array $balanceBefore): array
    {
        $balance = Normalize::balances($this->read('fetch_balance', [], ['phase' => 'closing_balance']));
        if ($balanceBefore !== $balance) {
            throw new RuntimeException('Wallet changed during reconciliation; repeat the account snapshot.');
        }
        return $balance;
    }

    /** Request metadata only; never persist/return credentials, IDs, params or signed URLs. */
    private function read(string $method, array $arguments = [], array $context = []): mixed
    {
        $this->requestContext = ['operation' => $method] + $context;
        $started = (int)floor(microtime(true) * 1000);
        ++$this->progress['requests_started'];
        $this->progress['reader_calls'][$method]=($this->progress['reader_calls'][$method]??0)+1;
        $this->progress['request'] = $this->requestContext + ['started_at_ms' => $started, 'in_flight' => true];
        try {
            return await($this->rest->$method(...$arguments));
        } finally {
            ++$this->progress['requests_finished'];
            $this->progress['request']['in_flight'] = false;
            $this->progress['request']['elapsed_ms'] = max(0, (int)floor(microtime(true) * 1000) - $started);
            $this->progress['reader_ms'][$method]=($this->progress['reader_ms'][$method]??0)+$this->progress['request']['elapsed_ms'];
        }
    }
    /** Safe metadata only; elapsed time includes CCXT rate-limit waiting. */
    public function snapshotProgress(?int $now = null): array
    {
        $progress = $this->progress;
        if ($this->httpStart && ($this->rest instanceof NdaxReadClient || $this->rest instanceof BitsoReadClient)) { $progress[$this->exchange.'_http']=$this->rest->sinceCounters($this->httpStart); }
        if ($progress['request']['in_flight'] ?? false) {
            $now ??= (int)floor(microtime(true) * 1000);
            $progress['request']['elapsed_ms'] = max(0, $now - $progress['request']['started_at_ms']);
        }
        return $progress;
    }
    public function failureContext(\Throwable $error): array
    {
        return $this->failureContexts[$error] ?? [];
    }
    /** Continue a mutable source in the SAME fresh capture, never from old statuses. */
    private function fundingQuantum():void
    {
        if($this->closing){throw new RuntimeException('History capture stopped.');}
        $deferred=new \React\Promise\Deferred();
        \React\EventLoop\Loop::futureTick(static fn()=>$deferred->resolve(null));
        await($deferred->promise());
        if($this->closing){throw new RuntimeException('History capture stopped.');}
    }
    private function cryptoCollector(int $since,int $until):CryptocomHistory
    {
        $prefix=$this->capturePrefix('cryptocom',$since,$until);$requests=[];
        return new CryptocomHistory(function($method,$args,$meta)use($since,$prefix,&$requests){
            $kind=$args[0];$requests[$kind]??=0;
            if(in_array($kind,['trades','ledger'],true) && bccomp($args[2],bcmul((string)$prefix,'1000000',0),0)<=0){
                return $this->cachedHistoryRead('cryptocom:'.$kind.':'.$since.':'.$prefix,$method,$args,$meta,$requests[$kind]);
            }
            // Funding status and page offsets can change. Never reuse these as fresh evidence.
            if($requests[$kind] >= $this->settings['history_max_pages']){
                if($this->historySpool!==null && in_array($kind,['deposits','withdrawals'],true)){$this->fundingQuantum();$requests[$kind]=0;}
                else{throw new RuntimeException('Crypto.com history page budget exhausted; history is incomplete.');}
            }
            ++$requests[$kind];
            return $this->read($method,$args,$meta);
        },$this->settings['history_limit'],$this->settings['history_max_pages'],$prefix,true);
    }
    /** Cache only immutable trade/ledger ranges. Open orders and funding remain fresh. */
    private function capturePrefix(string $kind,int $since,int $until):int
    {
        if($this->historySpool===null){return $until;}
        $id=hash('sha256',Numbers::json([$this->historyIdentity(),$this->captureBoundary,$kind,$since]));
        $this->captureRanges[$id]=true;
        return $this->historySpool->range($id,$until);
    }
    private function cachedHistoryRead(string $source,string $method,array $args,array $meta,int &$requests):mixed
    {
        $stage=$this->historySpool?->active(hash('sha256',Numbers::json([$this->historyIdentity(),$this->captureBoundary,$source])));
        $id=hash('sha256',Numbers::json([$method,$args]));
        if($stage!==null){
            $this->captureScans[$stage]=true;
            $cached=$this->historySpool->record($stage,$id);
            if($cached!==null){return $cached['response'];}
        }
        if($requests >= $this->settings['history_max_pages']){throw new RuntimeException('History page budget exhausted; history is incomplete.');}
        ++$requests;$result=$this->read($method,$args,$meta);
        if($stage!==null){$this->historySpool->page($stage,null,[],[['id'=>$id,'response'=>$result]]);}
        return $result;
    }
    private function krakenHistory(string $kind,int $since,int $until):array
    {
        $prefix=$this->capturePrefix('kraken:'.$kind,$since,$until);
        $rows=$this->krakenRange($kind,$since,$prefix,true);
        if($prefix<$until){
            // Kraken rounds endpoints to seconds. Re-fetch the boundary and verify overlap.
            $byId=[];foreach($rows as $row){$byId[$row['id']]=$row;}
            foreach($this->krakenRange($kind,max($since,$prefix-2000),$until,false) as $row){
                if(isset($byId[$row['id']]) && $byId[$row['id']]!==$row){throw new RuntimeException('Conflicting Kraken capture boundary.');}
                $byId[$row['id']]=$row;
            }
            $rows=array_values($byId);
        }
        return $rows;
    }
    private function stagedKrakenRange(string $kind,int $since,int $until):array
    {
        $method=$kind==='trades'?'fetch_my_trades':'fetch_ledger';
        if(($this->account['history_params'][$method]??[])!==[]){throw new RuntimeException('Kraken account history requires the built-in cursor policy.');}
        $logical=hash('sha256',Numbers::json([$this->historyIdentity(),$this->captureBoundary,'kraken-records-v1',$kind,$since,$until]));
        $stage=$this->historySpool->active($logical);$this->captureScans[$stage]=true;
        $state=$this->historySpool->load($stage)['params'];$cursor=$state['next']??null;
        if(!($state['complete']??false)){
            for($page=0;$page<$this->settings['history_max_pages'];$page++){
                $batch=$this->read('kraken_history_page',[$kind,$since,$until,$cursor],['phase'=>'kraken_'.$kind,'page'=>$page+1,'pagination_mode'=>'cursor','cursor_present'=>$cursor!==null]);
                $records=[];$seen=[];
                foreach($batch['rows'] as $row){$id='row:'.$row['id'];
                    if(isset($seen[$id]) || $this->historySpool->record($stage,$id)!==null){throw new RuntimeException('Kraken history pagination repeated an identity.');}
                    $seen[$id]=true;$records[]=['id'=>$id,'record'=>$row];
                }
                $next=$batch['next'];
                if($next!==null){
                    $marker='cursor:'.$next;
                    if(!$records || $next===$cursor || $this->historySpool->record($stage,$marker)!==null){throw new RuntimeException('Kraken history pagination made no progress.');}
                    $records[]=['id'=>$marker];
                }
                $state=['next'=>$next,'complete'=>$next===null];
                $this->historySpool->page($stage,null,$state,$records);$cursor=$next;
                if($next===null){break;}
            }
            if(!$state['complete']){throw new RuntimeException('History page budget exhausted; history is incomplete.');}
        }
        $rows=[];foreach($this->historySpool->rows($stage) as $saved){if(isset($saved['record']) && $saved['record']['timestamp']>=$since){$rows[]=$saved['record'];}}
        return $rows;
    }
    private function krakenRange(string $kind,int $since,int $until,bool $cache):array
    {
        if($cache && $this->historySpool!==null){return $this->stagedKrakenRange($kind,$since,$until);}
        $requests=0;
        $cursor=null;$cursors=[];$seen=[];$result=[];
        // No custom filters or legacy cursors may narrow account history.
        $method=$kind==='trades'?'fetch_my_trades':'fetch_ledger';
        if (($this->account['history_params'][$method]??[])!==[]) {
            throw new RuntimeException('Kraken account history requires the built-in cursor policy.');
        }
        for ($page=1;;++$page) {
            $reader=$cache ? function($method,$args,$meta)use($kind,$since,$until,&$requests){return $this->cachedHistoryRead('kraken:'.$kind.':'.$since.':'.$until,$method,$args,$meta,$requests);}
                : function($method,$args,$meta)use(&$requests){if($requests++ >= $this->settings['history_max_pages']){throw new RuntimeException('History page budget exhausted; history is incomplete.');}return $this->read($method,$args,$meta);};
            $batch=$reader('kraken_history_page',[$kind,$since,$until,$cursor],
                ['phase'=>$kind==='trades'?'kraken_trades':'kraken_wallet_ledger','page'=>$page,
                    'limit'=>$kind==='trades'?KrakenReadClient::TRADE_LIMIT:KrakenReadClient::LEDGER_LIMIT,
                    'pagination_mode'=>'cursor','cursor_present'=>$cursor!==null]);
            $new=0;
            foreach ($batch['rows'] as $row) {
                $id=$row['id'];
                if (isset($seen[$id])) {
                    if ($seen[$id]!==$row) { throw new RuntimeException('Conflicting Kraken history identity.'); }
                    // Cursor pages must be disjoint. A repeated identity means
                    // a changing snapshot or a broken cursor, not a safe skip.
                    throw new RuntimeException('Kraken history pagination repeated an identity.');
                }
                $seen[$id]=$row;++$new;
                if ($row['timestamp']>=$since) { $result[]=$row; }
            }
            $next=$batch['next'];
            if ($next===null) { return $result; }
            if ($new===0 || isset($cursors[$next]) || $next===$cursor) {
                throw new RuntimeException('Kraken history pagination made no progress.');
            }
            $cursors[$next]=true;$cursor=$next;
        }
        throw new RuntimeException('History page budget exhausted; history is incomplete.');
    }

    /** Bounded overlapping pagination; full or non-progressing pages never become a complete history. */
    private function history(string $method, ?string $symbol, ?int $since, ?string $orderId = null): iterable
    {
        $config = $this->account['history_params'][$method] ?? [];
        $mode = $config['mode'] ?? 'time';
        $params = $config['params'] ?? [];
        $limit = $this->settings['history_limit'];
        $bitso = $this->rest instanceof BitsoReadClient;
        if ($bitso && in_array($method, ['fetch_open_orders', 'fetch_order_trades'], true)) {
            $this->requestContext = ['operation' => $method, 'phase' => 'history_configuration'];
            $openOrders = $method === 'fetch_open_orders';
            // Accept the old example's open-order policy, but do not send its
            // undocumented marker/sort. Neither endpoint supports pagination.
            if (($openOrders && (array_diff(array_keys($params), ['sort']) || ($params['sort'] ?? 'desc') !== 'desc'
                    || !in_array($config['mode'] ?? 'all', ['all', 'backward_id'], true)
                    || ($config['cursor_param'] ?? 'marker') !== 'marker'))
                || (!$openOrders && ($params !== [] || ($config['mode'] ?? 'all') !== 'all'))) {
                throw new RuntimeException($openOrders ? 'Bitso open orders require an unfiltered account-wide list.'
                    : 'Bitso order trade verification requires the complete unfiltered order history.');
            }
            $arguments = $openOrders ? [null, null, null, []] : [$orderId, $symbol, null, null, []];
            $rows = $this->read($method, $arguments, ['symbol' => $symbol, 'page' => 1, 'limit' => $openOrders ? 500 : null,
                'pagination_mode' => 'all', 'since_ms' => null, 'cursor_present' => false]);
            if (!is_array($rows)) { throw new RuntimeException('Invalid history page.'); }
            return $rows;
        }
        $bitsoTrades = $bitso && $method === 'fetch_my_trades';
        $bitsoTransfers = $this->rest instanceof BitsoReadClient && in_array($method, ['fetch_deposits', 'fetch_withdrawals'], true);
        if ($bitsoTransfers || $bitsoTrades) {
            $this->requestContext = ['operation' => $method, 'phase' => 'history_configuration'];
            $mode = $config['mode'] ?? 'backward_id';
            if ($mode !== 'backward_id' || ($config['cursor_param'] ?? 'marker') !== 'marker' || array_key_exists('marker', $params)) {
                throw new RuntimeException($bitsoTrades ? 'Bitso trade history requires unfiltered backward marker pagination.'
                    : 'Bitso transfer history requires unfiltered backward marker pagination.');
            }
            $limit = min(100, $limit);
        }
        $result = [];
        $seen = [];
        $cursor = $since;
        $mutable=in_array($method,['fetch_deposits','fetch_withdrawals','fetch_ledger'],true);
        $stage=$this->historySpool!==null && ($mutable || ((in_array($mode,['time','forward_id'],true) || $bitsoTrades) && $method==='fetch_my_trades'))
            ?hash('sha256',Numbers::json([$this->historyIdentity(),$this->captureBoundary,$method,$symbol,$since,$mode,$params,$config,Profit::identity(),$mutable?bin2hex(random_bytes(16)):null])):null;
        $resumeParams=null;
        if($stage!==null){$stage=$this->historySpool->active($stage);}
        if($stage!==null && ($saved=$this->historySpool->load($stage))!==null){
            if($saved['cursor']!==null || $saved['params']!==[]){
                $cursor=$saved['cursor'];
                if($bitsoTrades && isset($saved['params']['marker'])){$resumeParams=$saved['params'];}
                else{$params=$saved['params'];}
            }
        }
        if($stage!==null){$this->captureScans[$stage]=true;}
        $headRequests=0;$historyRequests=0;$head=$resumeParams!==null?new RecordIndex():null;
        for ($page = 0;;$page++) {
            // Fresh-head validation cannot consume the older-history work budget.
            // Head traversal yields between quanta; older work has its own budget.
            if($resumeParams!==null){
                if($headRequests >= $this->settings['history_max_pages']){$this->fundingQuantum();$headRequests=0;}
                ++$headRequests;
            }else{
                if($historyRequests >= $this->settings['history_max_pages']){
                    if($mutable && $stage!==null){$this->fundingQuantum();$historyRequests=0;}else{break;}
                }
                ++$historyRequests;
            }
            $requestSince = $mode === 'time' ? $cursor : null;
            $arguments = $orderId === null ? [$symbol, $requestSince, $limit, $params]
                : [$orderId, $symbol, $requestSince, $limit, $params];
            $rows = $this->read($method, $arguments, [
                'symbol' => $symbol, 'page' => $page + 1, 'limit' => $limit,
                'pagination_mode' => $mode, 'since_ms' => $requestSince,
                'cursor_present' => isset($params[$config['cursor_param'] ?? 'marker']),
            ]);
            if (!is_array($rows)) {
                throw new RuntimeException('Invalid history page.');
            }
            $joined=false;
            $new = 0;
            $min = PHP_INT_MAX;
            $max = 0;
            $edge = null;
            foreach ($rows as $row) {
                $id = Normalize::id($row['id'] ?? null);
                if($stage!==null && !isset($seen[$id])){$old=$this->historySpool->record($stage,$id);if($old!==null){$seen[$id]=$bitsoTrades?Normalize::trade($old):$old;$joined=true;}}
                if($resumeParams!==null && isset($head[$id]) && !isset($seen[$id])){$seen[$id]=Normalize::trade($head[$id]);}
                $timestamp = Normalize::timestamp($row);
                $min = min($min, $timestamp);
                $max = max($max, $timestamp);
                if ($bitsoTransfers || $bitsoTrades || $edge === null || ($mode === 'backward_id' ? [$timestamp,$id] < [$edge['timestamp'],$edge['id']] : [$timestamp,$id] > [$edge['timestamp'],$edge['id']])) {
                    $edge = ['id' => $id,'timestamp' => $timestamp];
                }
                if ($bitsoTransfers && isset($seen[$id]) && $seen[$id] !== $row) {
                    throw new RuntimeException('Bitso transfer changed during pagination; repeat the account snapshot.');
                }
                $evidence = $bitsoTrades ? Normalize::trade($row) : (($bitsoTransfers || $stage!==null) ? $row : true);
                if($stage!==null && !$bitsoTrades && isset($seen[$id]) && $seen[$id]!==$row){throw new RuntimeException('Conflicting staged history identity.');}
                if ($bitsoTrades && isset($seen[$id]) && $seen[$id] !== $evidence) {
                    throw new RuntimeException('Conflicting exchange trade identity.');
                }
                if (!isset($seen[$id])) {
                    $seen[$id] = $evidence;
                    $new++;
                    if ($since === null || $timestamp >= $since) {
                        if($stage===null){$result[] = $row;}
                    }
                }
            }
            if($resumeParams!==null){
                // Reconnect a freshly fetched backward head to the durable older prefix.
                foreach($rows as $row){$id=Normalize::id($row['id']??null);
                    if(isset($head[$id]) && Normalize::trade($head[$id])!==Normalize::trade($row)){throw new RuntimeException('Conflicting exchange trade identity.');}
                    $head[$id]=$row;
                }
                if($joined){
                    // Publish only after connection is proven, oldest first. A crash
                    // cannot make an unconnected fresh head look like covered history.
                    $chunk=[];foreach($head->reverse() as $row){$chunk[]=$row;if(count($chunk)===64){$this->historySpool->page($stage,$cursor,$resumeParams,$chunk);$chunk=[];}}
                    if($chunk){$this->historySpool->page($stage,$cursor,$resumeParams,$chunk);}
                    $seen=[];$params=$resumeParams;$resumeParams=null;continue;
                }
                if($new===0 || count($rows)<$limit || $edge===null){throw new RuntimeException('Bitso history no longer joins the saved capture.');}
                $seen=[];$params['marker']=$edge['id'];continue;
            }
            if ($mode === 'all' || count($rows) < $limit || ($mode === 'backward_id' && $since !== null && $min < $since)) {
                if($stage!==null){
                    // Preserve the last full-page cursor: retry re-reads the mutable tail.
                    $this->historySpool->page($stage,$cursor,$params,$rows);
                    return $this->historySpool->rows($stage,$since);
                }
                return $result;
            }
            if ($new === 0 || $edge === null) {
                throw new RuntimeException('History pagination made no progress.');
            }
            if (in_array($mode, ['backward_id','forward_id'], true)) {
                $params[$config['cursor_param'] ?? 'marker'] = $edge['id'];
            } elseif ($mode === 'time') {
                if ($cursor !== null && $max <= $cursor) {
                    throw new RuntimeException('History timestamp boundary is full; configure cursor pagination.');
                }
                $cursor = $max; // overlap boundary; identities deduplicate, including equal timestamps
            } else {
                throw new RuntimeException('Unsupported history pagination mode.');
            }
            if($stage!==null){$this->historySpool->page($stage,$cursor,$params,$rows);$seen=[];}
        }
        throw new RuntimeException($stage!==null && !$mutable?'History page budget exhausted; saved trade pages will resume on retry; reconciliation remains incomplete.':'History page budget exhausted; history is incomplete.');
    }
    public function resetWebSocket(): void
    {
        $retired=$this->pro;
        $this->pro = null;
        $this->proMarketsShared=false;
        // Authentication can still be awaiting REST before a socket exists.
        // Cancel those Pro subscriptions as well as closing existing sockets.
        // The shared REST catalogue load is deliberately not in this list.
        $pending=$this->proWatches;$this->proWatches=[];
        foreach($pending as $watch){try{$watch->cancel();}catch(\Throwable){}}
        unset($pending,$watch);
        if($retired instanceof \ccxt\async\Exchange) {
            // close() alone retains catalogues and the fulfilled market-load promise.
            // This instance will never be reused; release both after closing sockets.
            try{$retired->close(true);}
            finally{$retired->marketsLoading=null;}
        } else {$retired?->close();}
        // CCXT callbacks (for example streaming.ping) can reference their owner.
        // Collect retired cycles at this infrequent boundary before allocating again.
        unset($retired);
        gc_collect_cycles();
        if($this->closing){return;}
        $class = '\\ccxt\\pro\\'.$this->exchange;
        if (class_exists($class)) {
            $this->pro = new $class($this->options);
            $this->shareProMarkets();
        }
    }
    public function resetRest(): void
    {
        $this->rest->marketsLoading = null;
        $this->rest->reloadingMarkets = false;
    }
    public function close(): void
    {
        $this->closing=true;
        $this->resetWebSocket();
        $this->rest->close();
    }
}
