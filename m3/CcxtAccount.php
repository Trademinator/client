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
    private array $options;
    private ?HistorySpool $historySpool=null;
    public function historyIdentity():string{return hash('sha256',Numbers::json([$this->exchange,$this->account['account_id']??null,$this->rest->apiKey??null,$this->rest->uid??null]));}
    public function historyDirectory(string $directory):void{$this->historySpool=new HistorySpool($directory);}
    private array $requestContext = [];
    private array $progress = [];
    private ?\WeakMap $failureContexts = null;
    public function __construct(private string $exchange, private array $settings, private array $account, ?object $rest = null, ?object $pro = null)
    {
        if (!preg_match('/^[a-z][a-z0-9]{1,40}$/D', $exchange)) {
            throw new RuntimeException('Invalid exchange ID.');
        }
        $this->options = ['enableRateLimit' => true,'timeout' => $settings['timeout_ms'],'newUpdates' => true,'number' => 'strval','options' => ['defaultType' => 'spot']];
        if ($rest === null) {
            $class = match ($exchange) { 'bitso' => BitsoReadClient::class, 'kraken' => KrakenReadClient::class,
                'cryptocom' => CryptocomReadClient::class, default => '\\ccxt\\async\\'.$exchange };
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
    public function watch(string $channel, ?string $symbol = null): PromiseInterface
    {
        return match($channel) {
            'balance' => $this->pro->watch_balance(),'orders' => $this->pro->watch_orders($symbol),
            'trades' => $this->pro->watch_my_trades($symbol),'ticker' => $this->pro->watch_ticker($symbol),default => throw new RuntimeException('Unsupported watch channel.')
        };
    }
    public function publicClient(): object
    {
        return $this->rest;
    }
    /** The daemon supplies a checkpoint only while it owns the financial lease. */
    public function snapshot(array $context, ?\Closure $ndaxCheckpoint = null): PromiseInterface
    {
        return async(function () use ($context, $ndaxCheckpoint): array {
            $started = (int)floor(microtime(true) * 1000);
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
                $cryptoHistory = new CryptocomHistory(
                    fn (string $method, array $args, array $meta): mixed => $this->read($method, $args, $meta),
                    $this->settings['history_limit'], $this->settings['history_max_pages']);
            }
            $loaded = $this->read('load_markets');
            $balanceBefore = Normalize::balances($this->read('fetch_balance', [], ['phase' => 'opening_balance']));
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
                $walletLedger = $this->krakenHistory('ledger', $tradeSince, $started);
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
                if ($this->exchange === 'ndax' && isset($context['startup_match'])
                    && !isset($orders[$id]) && !isset($context['known_orders'][$id])) {
                    $match = $context['startup_match']((string)$id, $symbol, $observedByOrder[$id] ?? []);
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
                if (isset($loaded[$symbol]) && $this->supports('fetchTicker')) {
                    try {
                        $quotes[$symbol] = Normalize::quote($this->read('fetch_ticker', [$symbol], ['symbol' => $symbol]));
                    } catch (\Throwable) {/* Quote failure does not invent a price or authorize future execution. */
                    }
                }
            }
            $at = (int)floor(microtime(true) * 1000);
            return ['at_ms' => $at,'started_at_ms' => $started,'since_ms' => $since,'balances' => $balance,'orders' => array_values($orders),'trades' => array_values($trades),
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
            $this->progress=['requests_started'=>0,'requests_finished'=>0];
            $since=$context['since_ms'];
            $until=$context['cutoff_ms']+1;
            $loaded=$this->read('load_markets');
            $trades=$operations=$reviews=$extra=[];
            if ($this->rest instanceof CryptocomReadClient) {
                CryptocomHistory::requireCoverage($since,$until);
                $this->rest->cryptocom_begin_capture();
                $history=new CryptocomHistory(fn($method,$args,$meta)=>$this->read($method,$args,$meta),
                    $this->settings['history_limit'],$this->settings['history_max_pages']);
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
            return ['history_complete'=>true,'since_ms'=>$since,'at_ms'=>(int)floor(microtime(true)*1000),
                'trades'=>array_values(array_filter($trades,$within)),'operations'=>array_values(array_filter($operations,$within)),
                'unclassified_movements'=>array_values(array_filter($reviews,$within)),
                'movement_scope'=>['account'=>$this->account['account_id'],'exchange'=>$this->exchange,'since_ms'=>$since]]+$extra;
        })();
    }

    private function scanTradesAndOpenOrders(array $symbols, int $since): array
    {
        $trades = $orders = [];
        foreach ($symbols as $symbol) {
            foreach ($this->history('fetch_my_trades', $symbol, $since) as $row) {
                $trade = Normalize::trade($row);
                $key = $trade['symbol'].'|'.$trade['id'];
                if ($this->exchange === 'ndax' && isset($trades[$key]) && $trades[$key] !== $trade) {
                    throw new RuntimeException('Conflicting exchange trade identity.');
                }
                $trades[$key] = $trade;
            }
            foreach ($this->history('fetch_open_orders', $symbol, null) as $row) {
                $order = Normalize::order($row);
                $orders[$order['id']] = $order;
            }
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
        $this->progress['request'] = $this->requestContext + ['started_at_ms' => $started, 'in_flight' => true];
        try {
            return await($this->rest->$method(...$arguments));
        } finally {
            ++$this->progress['requests_finished'];
            $this->progress['request']['in_flight'] = false;
            $this->progress['request']['elapsed_ms'] = max(0, (int)floor(microtime(true) * 1000) - $started);
        }
    }
    /** Safe metadata only; elapsed time includes CCXT rate-limit waiting. */
    public function snapshotProgress(?int $now = null): array
    {
        $progress = $this->progress;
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
    private function krakenHistory(string $kind,int $since,int $until):array
    {
        $cursor=null;$cursors=[];$seen=[];$result=[];
        // No custom filters or legacy cursors may narrow account history.
        $method=$kind==='trades'?'fetch_my_trades':'fetch_ledger';
        if (($this->account['history_params'][$method]??[])!==[]) {
            throw new RuntimeException('Kraken account history requires the built-in cursor policy.');
        }
        for ($page=1;$page<=$this->settings['history_max_pages'];++$page) {
            $batch=$this->read('kraken_history_page',[$kind,$since,$until,$cursor],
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
    private function history(string $method, ?string $symbol, ?int $since, ?string $orderId = null): array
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
        $stage=$this->historySpool!==null && in_array($mode,['time','forward_id'],true) && $method==='fetch_my_trades'
            ?hash('sha256',Numbers::json([$this->historyIdentity(),$method,$symbol,$since,$mode,$params,$config,Profit::identity()])):null;
        if($stage!==null && ($saved=$this->historySpool->load($stage))!==null){
            $cursor=$saved['cursor'];$params=$saved['params'];$result=$saved['rows'];
            foreach($result as $row){$seen[Normalize::id($row['id']??null)]=$row;}
        }
        for ($page = 0;$page < $this->settings['history_max_pages'];$page++) {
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
            $new = 0;
            $min = PHP_INT_MAX;
            $max = 0;
            $edge = null;
            foreach ($rows as $row) {
                $id = Normalize::id($row['id'] ?? null);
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
                if($stage!==null && isset($seen[$id]) && $seen[$id]!==$row){throw new RuntimeException('Conflicting resumed trade history.');}
                if ($bitsoTrades && isset($seen[$id]) && $seen[$id] !== $evidence) {
                    throw new RuntimeException('Conflicting exchange trade identity.');
                }
                if (!isset($seen[$id])) {
                    $seen[$id] = $evidence;
                    $new++;
                    if ($since === null || $timestamp >= $since) {
                        $result[] = $row;
                    }
                }
            }
            if ($mode === 'all' || count($rows) < $limit || ($mode === 'backward_id' && $since !== null && $min < $since)) {
                if($stage!==null){$this->historySpool->discard($stage);}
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
            if($stage!==null){$this->historySpool->page($stage,$cursor,$params,array_values(array_filter($rows,static fn($row)=>$since===null || Normalize::timestamp($row)>=$since)));}
        }
        throw new RuntimeException($stage!==null?'History page budget exhausted; saved forward pages will resume on retry; reconciliation remains incomplete.':'History page budget exhausted; history is incomplete.');
    }
    public function resetWebSocket(): void
    {
        $this->pro?->close();
        $this->pro = null;
        $class = '\\ccxt\\pro\\'.$this->exchange;
        if (class_exists($class)) {
            $this->pro = new $class($this->options);
        }
    }
    public function resetRest(): void
    {
        $this->rest->marketsLoading = null;
        $this->rest->reloadingMarkets = false;
    }
    public function close(): void
    {
        $this->pro?->close();
        $this->rest->close();
    }
}
