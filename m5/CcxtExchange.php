<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Closure;
use Throwable;
use Trademinator\Client\M1\EventRecord;
use Trademinator\Client\M4\Server;
use Trademinator\Client\M4\ServerRequestFailed;
use Trademinator\Client\M3\Normalize;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M3\Settings;
use Trademinator\Client\M3\SyncDiagnostics;
use Trademinator\Client\M4\Decimal as D;

/** No native endpoints, raw signed requests, generated order IDs, or polling loop. */
final class CcxtExchange implements ExchangePort
{
    private array $cache=[];
    private ?array $blocked=null;
    private int $retryAt=0;
    private readonly Closure $clock;
    private const RETRY_SECONDS=300;
    private const TARGETS=['bitso','kraken','ndax','binance','cryptocom'];

    public function __construct(private readonly object $ccxt,private readonly array $account,
        private readonly Authorization $authorization=new Authorization(),
        private readonly Qualification $qualification=new Qualification(),
        private readonly ?ExchangeInformation $information=null,
        private readonly ?Closure $warning=null,?Closure $clock=null,
        private readonly ?Closure $lifecycle=null,private readonly ?TrialPermit $trial=null,
        private readonly ?Server $ruleServer=null)
    {
        $this->clock=$clock??static fn():int=>time();
        if (!in_array($account['exchange']??null,self::TARGETS,true) || ($ccxt->id??null)!==$account['exchange']) {
            throw new RuntimeException('Unsupported or mismatched CCXT account.');
        }
    }

    /** Only the qualified supervised worker constructs a production write adapter. */
    public static function create(array $account,int $timeout,Authorization $authorization,Qualification $qualification,Server $server,
        ?Closure $warning=null,?Closure $lifecycle=null,?TrialPermit $trial=null): self
    {
        return new self(self::client($account,$timeout),$account,$authorization,$qualification,
            ExchangeInformation::fromServer($server),$warning,lifecycle:$lifecycle,trial:$trial,ruleServer:$server);
    }

    /** Intentionally retain the default-deny write gates and omit all Server dependencies. */
    public static function observer(array $account,int $timeout): self
    {
        return new self(self::client($account,$timeout),$account);
    }

    private static function client(array $account,int $timeout): object
    {
        $exchange=$account['exchange']??null;
        if (!in_array($exchange,self::TARGETS,true)) { throw new RuntimeException('Unsupported execution exchange.'); }
        $class='\\ccxt\\'.$exchange;
        if (!class_exists($class)) { throw new RuntimeException('CCXT exchange unavailable.'); }
        return new $class(Settings::ccxtCredentials($exchange, $account)+[
            'enableRateLimit'=>true,'timeout'=>$timeout,'number'=>'strval',
            'options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0,'defaultTimeInForce'=>'GTC'],
        ]);
    }

    private function scope(array $m): array
    {
        $m=Journal::market($m);
        if ($m['account_id']!==($this->account['account_id']??null) || $m['exchange']!==$this->account['exchange']) {
            throw new RuntimeException('CCXT adapter cannot access a different account.');
        }
        return $m;
    }

    private function writeScope(array $m,string $operation,array|string $intent,bool $consume=false): array
    {
        if ($this->lifecycle!==null) { ($this->lifecycle)($m); }
        $m=$this->scope($m);
        if ($this->trial!==null) { $this->trial->check($m,$operation,$intent,$consume); }
        else { $this->authorization->requireWrite($m);$this->qualification->requireQualified($m); }
        return $m;
    }

    /** Safe structured diagnostic; never log raw CCXT or HTTP response messages. */
    private function block(array $m,string $reason,string $ccxtReason,string $serverReason,array $details=[]):never
    {
        $this->cache=[];
        $this->retryAt=($this->clock)()+self::RETRY_SECONDS;
        $this->blocked=$m+['reason'=>$reason,'ccxt_reason'=>$ccxtReason,'server_reason'=>$serverReason,
            'retry_after_seconds'=>self::RETRY_SECONDS,
            'action'=>$reason==='ip_not_whitelisted'?'Update the Crypto.com API key IP allowlist and reload the account.':(in_array($reason,['market_rules_incomplete','market_metadata_missing','market_availability_unverified'],true)
                ?'Check CCXT market precision and limits; obtain authoritative evidence for missing restrictions. Do not substitute zero.'
                :'Check CCXT capabilities/credentials and the Server /api/v1/client/exchanges endpoint; review config/exchange_fees.php.')]+$details;
        $error=new ExchangeInformationUnavailable($this->blocked);
        try {
            if ($this->warning!==null) {
                ($this->warning)('warning','exchange_information_unavailable',$this->blocked,$error->getMessage());
            } else {
                $record=EventRecord::create('warning','exchange_information_unavailable',$this->blocked,'m5',$error->getMessage());
                error_log(json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            }
        } catch (Throwable) { /* Diagnostics cannot authorize a trade. */ }
        throw $error;
    }

    /** Preserve every valid higher fee rate, even when a source is only partially usable. */
    private static function mergeRates(array $fees,array ...$sources):array
    {
        foreach (['maker','taker'] as $kind) {
            $values=[];
            foreach ([$fees,...$sources] as $source) {
                if (!isset($source[$kind])) { continue; }
                try { $values[]=Rules::rate($source[$kind]); } catch (Throwable) {}
            }
            if ($values!==[]) { $fees[$kind]=D::max(...$values); }
            else { unset($fees[$kind]); }
        }
        return $fees;
    }

    private function feeEvidence(array $m,array $definition,array $static):array
    {
        $accountFees=[];$ccxtReason='authenticated_fee_endpoint_unavailable';
        try {
            if (($this->ccxt->has['fetchTradingFee']??false)===true) {
                $accountFees=$this->ccxt->fetch_trading_fee($m['symbol']);
                $ccxtReason='incomplete_authenticated_fee_evidence';
            } elseif (($this->ccxt->has['fetchTradingFees']??false)===true) {
                $accountFees=$this->ccxt->fetch_trading_fees()[$m['symbol']]??[];
                $ccxtReason='incomplete_authenticated_fee_evidence';
            }
        } catch (Throwable $error) {
            $specific=SyncDiagnostics::describe($error,$m['exchange']);
            if (($specific['reason']??null)==='ip_not_whitelisted') {
                // A public fee fallback is not proof of private API access.
                $this->block($m,'ip_not_whitelisted',$specific['reason'],'private_api_access_required',
                    ['exchange_code'=>$specific['exchange_code'],'detail'=>$specific['detail']]);
            }
            $accountFees=[];$ccxtReason='authenticated_fee_request_failed:'.get_class($error);
        }
        if (!is_array($accountFees)) { $accountFees=[]; }
        $metadata=$definition;
        $metadata['feeSide']??=$static['feeSide']??null;
        $metadata['percentage']??=$static['percentage']??null;
        // Kraken is a documented variable-denomination venue. Its fee API
        // has complete percentages but no guaranteed fee currency. Require
        // the authenticated rates AND the existing reviewed Server ceiling.
        if ($m['exchange']==='kraken') {
            try {
                Rules::feeRules($metadata,array_replace($accountFees,['feeSide'=>'quote']));
                if (($accountFees['feeSide']??$metadata['feeSide']??null)!==null
                    && !in_array($accountFees['feeSide']??$metadata['feeSide'],['base','quote','get','give'],true)) {
                    throw new RuntimeException('Unsupported Kraken fee denomination.');
                }
                if ($this->information===null) { throw new RuntimeException('Missing reviewed Kraken fee ceiling.'); }
                $published=$this->information->fees($m['exchange'],$m['symbol']);
                $fees=self::mergeRates($accountFees,$definition,$static,$published);
                $fees['percentage']=true;
                return [$metadata,$fees,'server_published_fallback'];
            } catch (Throwable $error) {
                $reason=$error instanceof ServerRequestFailed?'http_'.$error->status:'incomplete_or_unavailable_published_fee_evidence';
                $this->block($m,'fee_information_missing',$ccxtReason,$reason);
            }
        }
        // A complete account fee response needs no additional Server request.
        try {
            Rules::feeRules($metadata,$accountFees);
            $fees=self::mergeRates($accountFees,$definition,$static);
            return [$metadata,$fees,'ccxt_authenticated'];
        } catch (Throwable) {}
        // CCXT explicitly reporting a non-percentage or unsupported denomination
        // cannot be repaired by substituting a published percentage fee.
        $percentage=$accountFees['percentage']??$metadata['percentage']??null;
        $side=$accountFees['feeSide']??$metadata['feeSide']??null;
        if ($percentage!==null && $percentage!==true
            || $side!==null && !in_array($side,['base','quote','get','give'],true)) {
            $this->block($m,'unsupported_fee_model',$ccxtReason,'published_percentage_not_applicable');
        }

        if ($this->information===null) {
            $this->block($m,'fee_information_missing',$ccxtReason,'server_information_provider_unavailable');
        }
        try {
            $published=$this->information->fees($m['exchange'],$m['symbol']);
            // A missing account-specific maker/taker rate needs an explicitly
            // published bound for that same rate, not a guessed zero or static tier.
            $coverage=self::mergeRates($accountFees,$published);
            if (!isset($coverage['maker'],$coverage['taker'])) { throw new RuntimeException('Missing published maker or taker bound.'); }
            $fees=self::mergeRates($coverage,$definition,$static);
            $fees['percentage']=$percentage??$published['percentage'];
            if ($side!==null && isset($published['feeSide']) && $side!==$published['feeSide']) {
                throw new RuntimeException('Conflicting CCXT and Server fee denominations.');
            }
            $fees['feeSide']=$side??$published['feeSide']??null;
            if ($side===null && isset($published['fee_side_evidence'])) {
                $fees['fee_side_evidence']=$published['fee_side_evidence'];
            }
            Rules::feeRules($metadata,$fees);
            return [$metadata,$fees,'server_published_fallback'];
        } catch (Throwable $error) {
            $serverReason=$error instanceof ServerRequestFailed?'http_'.$error->status:'incomplete_or_unavailable_published_fee_evidence';
            $this->block($m,'fee_information_missing',$ccxtReason,$serverReason);
        }
    }

    /** Bitso's pinned CCXT market metadata may omit active. Never override false. */
    private function marketAvailability(array $m,array $definition):?string
    {
        $active=$definition['active']??null;
        if (($definition['spot']??false)!==true || ($active!==true && ($active!==null || $m['exchange']!=='bitso'))) {
            $this->block($m,'market_availability_unverified','active_spot_market_not_established','server_cannot_supply_live_market_status');
        }
        if ($active===true) { return null; }

        // A two-sided book is provisional evidence, not proof of acceptance.
        $this->bestAsk($m);
        return 'provisional_order_book';
    }

    private function bestAsk(array $m):string
    {
        try {
            if (($this->ccxt->has['fetchOrderBook']??null)!==true) { throw new RuntimeException('Missing CCXT order book capability.'); }
            $book=$this->ccxt->fetch_order_book($m['symbol']);
            if (!is_array($book) || ($book['symbol']??null)!==$m['symbol']) {
                throw new RuntimeException('Incorrect CCXT order book symbol.');
            }
            $bid=$book['bids'][0]??null;$ask=$book['asks'][0]??null;
            if (!is_array($bid) || !is_array($ask)) { throw new RuntimeException('Empty CCXT order book side.'); }
            $bp=D::value(Numbers::decimal($bid[0]??null),true);
            $ap=D::value(Numbers::decimal($ask[0]??null),true);
            D::value(Numbers::decimal($bid[1]??null),true);
            D::value(Numbers::decimal($ask[1]??null),true);
            if (D::cmp($bp,$ap)>0) { throw new RuntimeException('Crossed CCXT order book.'); }
            return $ap;
        } catch (Throwable $error) {
            $this->block($m,'market_availability_unverified','required_order_book_unavailable_or_invalid','server_cannot_supply_live_market_status');
        }
    }

    public function rules(array $market): array
    {
        $m=$this->scope($market);$symbol=$m['symbol'];$now=($this->clock)();
        if ($this->blocked!==null && $now<$this->retryAt) { throw new ExchangeInformationUnavailable($this->blocked); }
        if (isset($this->cache[$symbol]) && $this->cache[$symbol]['until']>$now) {
            $r=$this->cache[$symbol]['rules'];
            // Never reuse an old best ask from the five-minute metadata cache.
            return ($r['minimum_price_basis']??null)==='limit_or_best_ask_buy'
                ?Rules::refreshBestAsk($r,$this->bestAsk($m)):$r;
        }
        foreach (['createOrder','cancelOrder','fetchOpenOrders','fetchOrder','fetchMyTrades','fetchBalance'] as $method) {
            if (($this->ccxt->has[$method]??null)!==true) {
                $this->block($m,'mandatory_ccxt_capability_missing',$method,'server_cannot_supply_exchange_operations');
            }
        }
        try {
            $this->ccxt->load_markets(true);
            $definition=$this->ccxt->market($symbol);
            if (($definition['symbol']??null)!==$symbol) { throw new RuntimeException('Exact CCXT market unavailable.'); }
        } catch (Throwable $error) {
            $this->block($m,'market_metadata_missing',get_class($error),'server_does_not_supply_market_metadata');
        }
        $availability=$this->marketAvailability($m,$definition);
        [$definition,$fees,$source]=$this->feeEvidence($m,$definition,$this->ccxt->fees['trading']??[]);
        if ($m['exchange']==='cryptocom' && !str_ends_with($symbol,'/USD')) {
            $this->block($m,'market_rules_incomplete','cryptocom_minimum_notional_requires_usd_quote_conversion','server_does_not_supply_market_limits_or_precision');
        }
        // Missing CCXT minima may be filled only by the authenticated Server
        // catalogue. Never override present CCXT values or bypass fresh limits.
        if ($this->ruleServer!==null
            && (($definition['limits']['amount']['min']??null)===null
                || ($definition['limits']['cost']['min']??null)===null
                || ($definition['precision']['amount']??null)===null
                || ($definition['precision']['price']??null)===null)) {
            try {
                $fallback=$this->ruleServer->request('', 'exchange-market-rules', null,
                    ['exchange'=>$m['exchange'],'symbol'=>$symbol]);
                $definition=ServerMarketRuleFallback::merge($definition,$fallback,$m['exchange'],$symbol,$this->ccxt->precisionMode);
            } catch (Throwable) {
                // Normal qualification below will fail closed on any unresolved
                // limit; a Server error cannot turn an unknown into zero.
            }
        }
        $ask=$m['exchange']==='cryptocom'?$this->bestAsk($m):null;
        try {
            $rules=$m['exchange']==='kraken'?Rules::krakenSpot($definition,$this->ccxt->precisionMode,$fees)
                :($ask!==null?Rules::cryptoComUsd($definition,$this->ccxt->precisionMode,$fees,$ask)
                :Rules::from($definition,$this->ccxt->precisionMode,$fees,$availability));
        } catch (MarketRulesUnavailable $error) {
            $this->block($m,'market_rules_incomplete',$error->getMessage(),'server_does_not_supply_market_limits_or_precision',
                ['market_rules'=>$error->rules+['fee_source'=>$source,'fee_side_evidence'=>$fees['fee_side_evidence']??null],'missing_minimums'=>$error->missing]);
        } catch (Throwable $error) {
            $this->block($m,'market_rules_incomplete',EventRecord::safeText($error->getMessage()),'server_does_not_supply_market_limits_or_precision');
        }
        $rules['fee_source']=$source;
        $rules['fee_side_evidence']=$rules['fee_side_evidence']??$fees['fee_side_evidence']??null;
        // No current supported target advertises spot GTD in locked CCXT 4.5.57.
        $rules['buy_gtd']=false;
        $rules['gtd_advertised']=$this->ccxt->feature_value($symbol,'createOrder','timeInForce.GTD',false)===true;
        $this->blocked=null;$this->retryAt=0;
        $until=$source==='server_published_fallback'?min($now+300,$this->information->validUntil()):$now+300;
        $this->cache[$symbol]=['until'=>$until,'rules'=>$rules];
        return $rules;
    }

    public function openOrders(array $market): array
    {
        return array_map(static fn(array $row):string => Normalize::id($row['id']), $this->openOrderRows($market));
    }

    /** One market read normally covers both orders. A sparse response requires an individual read. */
    public function openOrderStates(array $market): array
    {
        $states=[];
        foreach ($this->openOrderRows($market) as $row) {
            $id=Normalize::id($row['id']);
            try { $status=Normalize::order($row)['status']; }
            catch (Throwable) { $status=null; }
            $states[$id]=in_array($status,['open','partially_filled'],true)?$status:null;
        }
        return $states;
    }

    private function openOrderRows(array $market): array
    {
        $m=$this->scope($market);
        // Pinned Bitso CCXT requires a symbol even though the venue API
        // accepts an optional book. Include retail as well as Alpha orders.
        $bitso=$m['exchange']==='bitso';
        $rows=$bitso?$this->ccxt->fetch_open_orders($m['symbol'],null,500,['source'=>'all'])
            :$this->ccxt->fetch_open_orders($m['symbol']);
        if (!is_array($rows) || !array_is_list($rows)) { throw new RuntimeException('Invalid CCXT open-order result.'); }
        if ($bitso && count($rows)>=500) {
            throw new RuntimeException('Bitso open-order list reached its limit; completeness cannot be confirmed.');
        }
        $ids=[];
        foreach ($rows as $row) {
            $symbol=Normalize::symbol($row['symbol']??null);
            if ($symbol!==$m['symbol']) {
                if ($bitso) { throw new RuntimeException('Bitso open-order response contains an unexpected market.'); }
                continue;
            }
            if ($bitso && ($row['status']??null)!=='open') { throw new RuntimeException('Bitso open-order response contains a non-open or unknown status.'); }
            $id=Normalize::id($row['id']??null);
            if (isset($ids[$id])) { throw new RuntimeException('Duplicate exchange order identity.'); }
            $ids[$id]=$row;
        }
        return array_values($ids);
    }

    public function order(array $market,string $exchangeId): array
    {
        $m=$this->scope($market);
        $raw=$this->ccxt->fetch_order($exchangeId,$m['symbol']);
        $row=Normalize::order($raw);
        if ($row['status']==='rejected') {
            $info=$raw['info']??[];
            $reason=$info['rejectReason']??$info['reason']??$info['message']??'';
            $row+=BackupPolicy::rejection(is_string($reason)?$reason:'');
            if ($row['backup_result']==='rules') { unset($this->cache[$m['symbol']]); }
        }
        if ($row['id']!==$exchangeId || $row['symbol']!==$m['symbol']) { throw new RuntimeException('CCXT order identity mismatch.'); }
        unset($row['client_order_id']);
        return $row;
    }

    public function cancel(array $market,string $exchangeId): void
    {
        $m=$this->writeScope($market,'cancel',$exchangeId);
        // CCXT cancellation may populate these caches before its private write.
        // Complete those reads first, then recheck the parent's revocable lease.
        if ($this->lifecycle!==null||$this->trial!==null) {
            $this->ccxt->load_markets();
            if ($m['exchange']==='ndax') { $this->ccxt->load_accounts(); }
            $this->writeScope($m,'cancel',$exchangeId);
        }
        $this->writeScope($m,'cancel',$exchangeId,true);
        $this->ccxt->cancel_order(Normalize::id($exchangeId),$m['symbol']);
        // Return is not proof of terminal status; Execution verifies through order().
    }

    public function submit(array $market,array $order,?Closure $beforeWrite=null): array
    {
        $m=$this->writeScope($market,'submit',$order);
        if ($beforeWrite===null) { throw new RuntimeException('Financial handoff guard is required for exchange submission.'); }
        $r=$this->rules($m);
        $this->trial?->rules($r);
        if (($r['live_fee_policy_ready']??true)!==true) {
            throw new RuntimeException('Live fee policy is not fully qualified for this exchange.');
        }
        $symbol=$m['symbol'];$side=$order['side'];$price=D::value($order['price'],true);$qty=D::value($order['quantity'],true);
        if (!Rules::valid($r,$side,$price,$qty)) { throw new RuntimeException('Order does not satisfy current CCXT limits.'); }
        if (($order['time_in_force']??null)!=='GTC') {
            throw new RuntimeException('No verified GTD expiry mapping for this CCXT adapter.');
        }
        // PHP CCXT currently requires floats at create_order(). Verify the EXACT
        // decimal survives this unavoidable transport boundary and CCXT rounding.
        $amount=(float)$qty;$p=(float)$price;
        if (!is_finite($amount) || !is_finite($p)
            || D::cmp(Numbers::decimal($amount),$qty)!==0 || D::cmp(Numbers::decimal($p),$price)!==0
            || D::cmp(Numbers::decimal($this->ccxt->amount_to_precision($symbol,$amount)),$qty)!==0
            || D::cmp(Numbers::decimal($this->ccxt->price_to_precision($symbol,$p)),$price)!==0) {
            throw new RuntimeException('Exact order cannot be represented by the PHP CCXT transport.');
        }
        // Bitso and NDAX use their CCXT default GTC; other current adapters
        // accept the unified timeInForce parameter. Never add clientOrderId.
        $params=in_array($m['exchange'],['bitso','ndax'],true)?[]:['timeInForce'=>'GTC'];
        if ($m['exchange']==='cryptocom' && $r['fee_asset']==='get') {
            // Explicitly request the received token (the documented spot default).
            // Use the exact CCXT market currency ID, not an assumed ticker alias.
            $definition=$this->ccxt->market($symbol);
            $feeId=$definition[$side==='buy'?'baseId':'quoteId']??null;
            if (!is_string($feeId) || !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$feeId)) {
                throw new RuntimeException('Crypto.com received fee instrument ID is unavailable.');
            }
            $params['fee_instrument_name']=$feeId;
        }
        // rules() may have fetched a fresh order book. No financial evidence
        // obtained before that read can authorize a write without this guard.
        $this->writeScope($m,'submit',$order);
        $beforeWrite();
        $this->writeScope($m,'submit',$order,true);
        try {
            $ack=$this->ccxt->create_order($symbol,'limit',$side,$amount,$p,$params);
        } catch (\ccxt\InsufficientFunds|\ccxt\InvalidOrder|\ccxt\RateLimitExceeded $error) {
            if (($order['role']??null)!=='backup' || $error instanceof \ccxt\OrderNotFound
                || $error instanceof \ccxt\DuplicateOrderId || preg_match('/duplicate|timed? out|timeout|unknown status/i',$error->getMessage())) { throw $error; }
            if ($error instanceof \ccxt\InsufficientFunds) { return ['backup_result'=>'funds']; }
            if ($error instanceof \ccxt\RateLimitExceeded) {
                $headers=array_change_key_case($this->ccxt->last_response_headers??[]);
                return BackupPolicy::rejection('rate limit',$headers['retry-after']??null);
            }
            $failure=BackupPolicy::rejection($error->getMessage());
            if ($failure['backup_result']==='rules') { unset($this->cache[$symbol]); }
            return $failure;
        }
        $id=Normalize::id($ack['id']??null);
        // A successful create response may contain only the ID (e.g. Bitso).
        // Persist the real ID immediately via the coordinator, before verification.
        return ['id'=>$id];
    }

    public function balances(array $market): array
    {
        $this->scope($market);
        return Normalize::balances($this->ccxt->fetch_balance());
    }

    public function __debugInfo(): array { return ['exchange'=>$this->account['exchange'],'account_id'=>$this->account['account_id']??null]; }
}
