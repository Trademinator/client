<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M3\Profit;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M2\{Intelligence,ServerApi};
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\{Application,Decimal as D,FillEstimate,PaperConfig,Server};

/** Fresh read-only inputs for the versioned strategy. Does not size or authorize orders. */
final class StrategyProvider
{
    private readonly Closure $clock;
    private readonly array $scope;
    private readonly array $policy;
    private readonly int $periodMs;
    private ?array $captured=null;
    private ?string $midpoint=null;
    private array $reviewBook=[];

    /** Optional UI evidence only. Never return the underlying book, strategy or balances. */
    public function orderPosition(array $order,bool $placed):array
    {
        $input=$this->captured['inputs']??[];
        $evidence=$input['evidence']??[];
        $book=$evidence['book']??$this->reviewBook;
        $position=\Trademinator\Client\M6\OrderHistory::queue($order,$book,$evidence['candles']??[]);
        if (!$placed || !$input) { return $position; }
        $signal=$input['signal']['evidence']['detail']['market']['signal']??[];
        $position['decision']=['period'=>$this->period,'action'=>$input['signal']['action']??null]
            +array_intersect_key($input['signal']??[],array_flip(['trigger','news_check_id']))
            +array_intersect_key($signal,array_flip(['decision_at_ms','confidence','model_id']));
        if (isset($position['better_volume'])) {
            // Only the pre-placement book can provide an estimate of earlier same-price volume.
            $ahead='0';
            foreach ($book[$order['side']==='buy'?'bids':'asks']??[] as [$price,$quantity]) {
                if (D::cmp($price,$order['price'])===0) { $ahead=D::add($ahead,$quantity); }
            }
            $position['same_volume']=$ahead;
            $position['ahead']=D::add($position['better_volume'],$ahead);
            $position['original_ahead']=$position['ahead'];
        }
        return $position;
    }

    /** Reuse bounded, validated market evidence after execution for read-only reporting. */
    public function valuation():array
    {
        $input=$this->captured['inputs']??[];
        $book=$input['evidence']['book']??[];
        return ['market'=>$this->scope,'at'=>$book['observed_at_ms']??null,
            'bids'=>array_slice($book['bids']??[],0,32),'valid_until'=>$this->captured['valid_until_ms']??null,
            'rules'=>array_intersect_key($input['rules']??[],
                array_flip(['highest_fee','tick_size','amount_step','fee_asset','live_fee_policy_ready']))
                +['minimum_profit'=>$this->policy['minimum_profit']]];
    }

    public function midpoint():?string { return $this->midpoint; }

    /** $read receives book/candles/risk, exact market identity, and fixed candle period. */
    public function __construct(private readonly StrategyLedger $ledger,array $market,
        private readonly string $subscription,private readonly string $period,private readonly Closure $read,
        ?Closure $clock=null,array $policy=[],private readonly ?Closure $hypothetical=null,private readonly ?ShortHistory $history=null,private readonly ?Server $server=null)
    {
        $this->scope=Journal::market($market);
        $this->clock=$clock??static fn():int=>(int)floor(microtime(true)*1000);
        if (!ServerApi::identifier($subscription) || !preg_match('/^[1-9][0-9]{0,5}[mhdw]$/D',$period)) {
            throw new RuntimeException('Strategy requires an exact subscription and fixed candle period.');
        }
        $this->periodMs=Application::periodMs($period);
        if ($this->periodMs<1000 || $this->periodMs>2592000000) { throw new RuntimeException('Unsupported strategy candle period.'); }
        if (array_diff(array_keys($policy),['policy','stale_ms','volume_participation','minimum_profit'])) {
            throw new RuntimeException('Unknown strategy policy field.');
        }
        $policy+=['policy'=>'two_order','stale_ms'=>30000,'volume_participation'=>'0.01','minimum_profit'=>'0'];
        if (!in_array($policy['policy'],['two_order','main_only'],true)
            || !is_int($policy['stale_ms']) || $policy['stale_ms']<1 || $policy['stale_ms']>86400000) {
            throw new RuntimeException('Invalid strategy policy.');
        }
        $policy['volume_participation']=D::value($policy['volume_participation'],true);
        $policy['minimum_profit']=D::value($policy['minimum_profit']);
        if (D::cmp($policy['volume_participation'],'1')>=0 || D::cmp($policy['minimum_profit'],'1')>=0) {
            throw new RuntimeException('Invalid strategy participation or minimum profit.');
        }
        $this->policy=$policy;
    }

    /**
     * M6.4 targets for the selected account, quote currency and wallet view.
     * The current market minimum is refreshed from qualified CCXT/Server
     * rules at the actual BUY price; no UI selection changes daemon policy.
     */
    private static function allocation(array $local,array $market,array $rules,array $book,array $balances):?array
    {
        $rows=$local['allocation_markets']??null;
        if (!is_array($rows) || !isset($rows[$market['symbol']])) { return null; }
        // Equal distribution is the unchanged initial policy until there are
        // actual, cost-matched closed sales to compare.
        $hasHistory=false;
        foreach ($rows as $item) {
            if (D::cmp($item['cost']??'0','0')>0) { $hasHistory=true;break; }
        }
        if (!$hasHistory) { return null; }
        [, $quote]=explode('/',$market['symbol'],2);
        $free=$balances[$quote]['free']??null;
        if ($free===null) { return null; }
        $free=D::value($free);
        $ask=$book['asks'][0][0]??null;
        if ($ask!==null) {
            $price=Rules::price($rules,'buy',Numbers::decimal($ask));
            $quantity=Rules::minimum($rules,$price,'buy');
            $rows[$market['symbol']]['minimum']=D::mul($quantity,Rules::reserveUnit($rules,'buy',$price));
        }
        return AdaptiveCapital::plan($free,$rows);
    }

    /** Public strategy feed; the supervised worker supplies authorization separately. */
    public static function create(Database $db,array $market,string $subscription,string $period,Server $server,
        int $timeout=15000,array $policy=[]):self
    {
        $m=Journal::market($market);
        if (!in_array($m['exchange'],['bitso','kraken','ndax','binance','cryptocom'],true)
            || $timeout<1 || $timeout>300000) { throw new RuntimeException('Unsupported strategy feed.'); }
        $class='\\ccxt\\'.$m['exchange'];
        $ccxt=new $class(['enableRateLimit'=>true,'timeout'=>$timeout,'number'=>'strval',
            'options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0]]);
        return self::fromServer(new StrategyLedger($db),$m,$subscription,$period,$ccxt,$server,$policy);
    }

    public static function fromServer(StrategyLedger $ledger,array $market,string $subscription,string $period,
        object $ccxt,Server $server,array $policy=[]):self
    {
        $m=Journal::market($market);
        if (($ccxt->id??null)!==$m['exchange']) { throw new RuntimeException('Strategy public feed exchange mismatch.'); }
        return new self($ledger,$m,$subscription,$period,static function(string $kind,array $scope,string $period)use($ccxt,$server):array {
            return match($kind) {
                'risk'=>$server->request('','risk-factor'),
                'candles'=>$ccxt->fetch_ohlcv($scope['symbol'],$period,null,4),
                'book'=>$ccxt->fetch_order_book($scope['symbol']),
                default=>throw new RuntimeException('Unsupported strategy input read.'),
            };
        },policy:$policy,hypothetical:static fn(array $body,int $until)=>$server->hypothetical($subscription,$body,$until),history:new ShortHistory($ccxt),server:$server);
    }

    public function assertAccountingScope(AccountingPort $accounting):void
    {
        if (!$accounting instanceof StrategyAccountingPort) {
            throw new RuntimeException('Strategy requires accounting with a verifiable ledger scope.');
        }
        $accounting->assertStrategyScope($this->ledger);
    }

    private function signal(array $market,array $signal,int $now):array
    {
        $detail=$signal['evidence']['detail']??null;
        if (!is_array($detail)) { throw new RuntimeException('Validated Server signal evidence is required by the strategy.'); }
        $valid=Intelligence::validate($detail,$this->subscription,$this->period,$now,
            exchange:$market['exchange'],symbol:$market['symbol']);
        if ($valid['eligible']!==true || ($signal['eligible']??null)!==true
            || $valid['action']!==($signal['action']??null)
            || $valid['signal']['expires_at_ms']!==($signal['expires_at_ms']??null)) {
            throw new RuntimeException('Strategy signal is unavailable, changed, or expired.');
        }
        return $valid;
    }

    private static function milliseconds(mixed $value):int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,16}$/D',$value)
            && bccomp($value,(string)PHP_INT_MAX,0)<=0) { $value=(int)$value; }
        if (!is_int($value) || $value<0) { throw new RuntimeException('Invalid strategy observation timestamp.'); }
        return $value;
    }

    private function fetch(string $kind,array $market):array
    {
        try {
            $value=($this->read)($kind,$market,$this->period);
            if (!is_array($value)) { throw new RuntimeException('Invalid input shape.'); }
            return $value;
        } catch (\Throwable $error) {
            throw new RuntimeException('Strategy '.$kind.' evidence could not be read.',0,$error);
        }
    }

    public function __invoke(array $market,array $signal,array $rules,array $balances,array $cycle=[]):array
    {
        $this->captured=null;$m=Journal::market($market);
        if ($m!=$this->scope) { throw new RuntimeException('Strategy provider account or market mismatch.'); }
        $started=($this->clock)();
        foreach (['slot_ms','next_evaluation_ms','expires_at_ms'] as $field) {
            if (!is_int($cycle[$field]??null)) { throw new RuntimeException('Strategy evaluation context is required.'); }
        }
        if ($cycle['slot_ms']<0 || $cycle['slot_ms']>$started || $cycle['next_evaluation_ms']<=$started
            || $cycle['expires_at_ms']!==min($cycle['next_evaluation_ms'],$signal['expires_at_ms']??0)) {
            throw new RuntimeException('Strategy evaluation context does not match the signal.');
        }
        $this->signal($m,$signal,$started);
        $local=$this->ledger->snapshot($m);
        if (($local['subscription_id']??null)!==$this->subscription) {
            throw new RuntimeException('Strategy subscription does not match the active local market.');
        }
        // The same authenticated risk contract used by automatic M4 setup. No local default R.
        $risk=ServerApi::validateRisk($this->fetch('risk',$m));
        $rows=$this->fetch('candles',$m);
        $bookStarted=($this->clock)();$raw=$this->fetch('book',$m);$now=($this->clock)();
        if ($now<$bookStarted || $bookStarted<$started) { throw new RuntimeException('Strategy clock moved backwards.'); }
        $this->signal($m,$signal,$now);
        if (isset($raw['symbol']) && $raw['symbol']!==$m['symbol']) { throw new RuntimeException('Strategy order book symbol mismatch.'); }
        $observed=array_key_exists('timestamp',$raw)&&$raw['timestamp']!==null
            ? self::milliseconds($raw['timestamp']):$bookStarted;
        $book=['observed_at_ms'=>$observed];
        foreach (['bids','asks'] as $side) {
            if (!is_array($raw[$side]??null) || count($raw[$side])>1000) { throw new RuntimeException('Invalid strategy order book.'); }
            $book[$side]=[];
            foreach ($raw[$side] as $level) {
                if (!is_array($level) || count($level)<2) { throw new RuntimeException('Invalid strategy order book level.'); }
                $book[$side][]=[Numbers::decimal($level[0]),Numbers::decimal($level[1])];
            }
        }
        if (!array_is_list($rows) || count($rows)>1000) { throw new RuntimeException('Invalid strategy candle response.'); }
        $closed=[];$last=-1;
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row)!==6) { throw new RuntimeException('Invalid strategy candle row.'); }
            $at=self::milliseconds($row[0]);
            if ($at<=$last || $at>$now) { throw new RuntimeException('Strategy candles are unordered or future dated.'); }
            $last=$at;
            if ($at+$this->periodMs>$now) { continue; }
            $closed[]=[$at,...array_map(static fn($v):string=>Numbers::decimal($v),array_slice($row,1))];
        }
        $allocation=self::allocation($local,$m,$rules,$book,$balances);
        $share=$allocation['markets'][$m['symbol']]['share']??null;
        $evidence=['book'=>$book,'candles'=>array_slice($closed,-3),'risk'=>$risk,
            'quote_markets'=>$local['quote_markets'],'campaign'=>$local['campaign'],'period_ms'=>$this->periodMs,
            'volume_participation'=>$this->policy['volume_participation'],'minimum_profit'=>$this->policy['minimum_profit'],
            'policy'=>$this->policy['policy'],'local_fingerprint'=>$local['fingerprint']];
        if ($share!==null) { $evidence['allocation_share']=$share; }
        $context=$cycle+['now_ms'=>$now,'stale_ms'=>$this->policy['stale_ms']];
        // The provider owns observation time and age policy, never caller-supplied overrides.
        $context['now_ms']=$now;$context['stale_ms']=$this->policy['stale_ms'];
        $candidates=Strategy::candidates($m,$signal,$rules,$evidence,$context);
        $this->midpoint=D::div(D::add($book['bids'][0][0],$book['asks'][0][0]),'2');
        $this->ledger->assertCurrent($m,$local);
        $lastClosed=$evidence['candles'][count($evidence['candles'])-1][0];
        $validUntil=min($cycle['expires_at_ms'],$observed+$this->policy['stale_ms'],
            $started+$this->policy['stale_ms'],$lastClosed+2*$this->periodMs);
        if ($now>=$validUntil) { throw new RuntimeException('Strategy evidence expired during capture.'); }
        $inputs=['profit'=>Profit::identity(),'strategy_version'=>Strategy::VERSION,'market'=>$m,'subscription'=>$this->subscription,
            'period'=>$this->period,'signal'=>$signal,'rules'=>$rules,'balances'=>$balances,'evidence'=>$evidence,'context'=>$context];
        $digest=$inputs;unset($digest['subscription'],$digest['period']);
        $this->captured=['inputs'=>$inputs,'ledger'=>$local,'valid_until_ms'=>$validUntil,
            'allocation'=>$allocation['markets'][$m['symbol']]??null,
            'input_sha256'=>PaperConfig::fingerprint($digest)];
        return $candidates;
    }

    /** Called after asynchronous reads, including inside the adapter immediately before a write. */
    public function assertCurrent(array $market,?string $expectedDigest=null):void
    {
        $m=Journal::market($market);$c=$this->captured;$now=($this->clock)();
        if ($c===null || $m!=$this->scope || $now<$c['inputs']['context']['now_ms'] || $now>=$c['valid_until_ms']
            || ($expectedDigest!==null && !hash_equals($c['input_sha256'],$expectedDigest))) {
            throw new RuntimeException('Strategy evidence is absent, expired, or out of scope.');
        }
        $this->signal($m,$c['inputs']['signal'],$now);
        $this->ledger->assertCurrent($m,$c['ledger']);
    }

    /** Recheck the actual rounded limit against the captured fill evidence.
     * assertCurrent separately verifies freshness immediately before submission.
     */
    public function permitsLimit(string $side,string $price):bool
    {
        return $this->captured!==null && $this->captured['inputs']['signal']['action']===$side
            && \Trademinator\Client\M4\CampaignPrice::allows(
                $this->captured['inputs']['evidence']['campaign'],$side,$price);
    }

    /** Called only after Main acknowledgement and before the normal submission checks. */
    public function backup(array $main,callable $eligible):array
    {
        $input=$this->snapshot();
        $side=$input['signal']['action'];
        $signal=$input['signal']['evidence']['detail']['market']['signal']??[];
        if ($this->policy['policy']!=='two_order' || !$this->hypothetical) {
            return [null,['reason'=>'unavailable_or_disabled']];
        }
        if ($this->history) {
            try { $signal=$this->history->enrich($signal,$this->scope['symbol'],$this->periodMs,($this->clock)(),$input['context']['next_evaluation_ms']); }
            catch (\Throwable) { return [null,['reason'=>'local_history_unavailable']]; }
        }
        if ($this->server) {
            $signal=$this->server->calibration($signal,$this->scope['exchange'],$this->scope['symbol'],
                $input['context']['next_evaluation_ms']-($this->clock)());
        }
        $session=new BackupSession($this->hypothetical,$this->clock,$this->server?$this->server->forecast(...):null);
        $price=$session->choose($signal,$side,$main['price'],$input['rules']['tick_size'],
            $input['evidence']['book'][$side==='buy'?'bids':'asks'],($this->clock)(),
            $input['context']['next_evaluation_ms'],$eligible);
        $rows=$signal['backup_context']['candles']??[];
        if ($price!==null && count($rows)>=3) {
            [$a,$b,$c]=array_slice($rows,-3);
            if ($c[0]>$a[0] && D::cmp($c[4],$b[4])===D::cmp($b[4],$a[4])) {
                $speed=D::div(D::mul(D::sub($c[4],$a[4]),'1000'),(string)($c[0]-$a[0]));
                $session->trace['review_ms']=TwoOrder::nextReview(($this->clock)(),$input['context']['next_evaluation_ms'],
                    $main['price'],$price,$speed,$signal['backup_context']['local_atr'],$signal['backup_context']['winner']['reach']??'1');
            }
        }
        return [$price,$session->trace];
    }

    /** Current executable price and risk inputs for outstanding commitments, including HOLD. */
    public function review(array $market,string $side,array $rules,array $signal=[],int $next=0,bool $hasBackup=false,array $balances=[]):array
    {
        $local=$this->ledger->snapshot($market);
        $risk=ServerApi::validateRisk($this->fetch('risk',$market));
        $started=($this->clock)();
        $book=$this->fetch('book',$market);
        $observed=$book['timestamp']??$started;
        $now=($this->clock)();
        if (!is_int($observed) || $observed>$now || $now-$observed>$this->policy['stale_ms']
            || ($book['symbol']??$market['symbol'])!==$market['symbol']) {
            throw new RuntimeException('Stale or mismatched order review.');
        }
        $bid=Numbers::decimal($book['bids'][0][0]??null);
        $ask=Numbers::decimal($book['asks'][0][0]??null);
        if (D::cmp($bid,'0')<=0 || D::cmp($bid,$ask)>=0) { throw new RuntimeException('Invalid review book.'); }
        $this->ledger->assertCurrent($market,$local);
        $this->reviewBook=['observed_at_ms'=>$observed,'bids'=>$book['bids'],'asks'=>$book['asks']];
        $this->midpoint=D::div(D::add($ask,$bid),'2');
        $price=Rules::price($rules,$side,$side==='buy'?$ask:$bid);
        $input=$signal['evidence']['detail']['market']['signal']??[];
        $target=null;
        $clusters=[];
        if ($next>$now && ($input['backup_context']['supported']??false)) {
            try {
                if ($this->history) { $input=$this->history->enrich($input,$market['symbol'],$this->periodMs,$now,$next); }
                if ($hasBackup && $this->hypothetical) {
                    if ($this->server) { $input=$this->server->calibration($input,$market['exchange'],$market['symbol'],$next-$now); }
                    $levels=[];
                    foreach ($book[$side==='buy'?'bids':'asks'] as $level) {
                        $levels[]=[Numbers::decimal($level[0]),Numbers::decimal($level[1])];
                    }
                    $session=new BackupSession($this->hypothetical,$this->clock);
                    $target=$session->choose($input,$side,$price,$rules['tick_size'],$levels,$now,$next,static fn()=>true);
                    $clusters=$session->trace['forecast']['clusters']??[];
                }
            } catch (\Throwable) { $target=null; }
        }
        $atr=D::value($input['backup_context']['local_atr']??'0');
        $allocation=$balances?self::allocation($local,$market,$rules,$book,$balances):null;
        $share=$allocation['markets'][$market['symbol']]['share']??null;
        return compact('price','target','atr','clusters')+['retention'=>$input['backup_context']['winner']['retention']??'0.25']+['minimum_profit'=>$this->policy['minimum_profit'],
            'risk'=>$risk['risk_factor'],'count'=>$local['quote_markets']]
            +($share!==null?['allocation_share'=>$share]:[]);
    }

    /** Reuse the pre-order queue and completed bars. This hint cannot authorize a write. */
    public function estimateFill(int $atMs, string $side, string $price, string $remaining): ?int
    {
        $evidence=$this->captured['inputs']['evidence']??null;
        if ($evidence===null) { return null; }
        return FillEstimate::at($atMs,$side,$price,$remaining,$evidence['book'],[],$evidence['candles']);
    }

    /** Private immutable-by-value inputs for an explicitly scoped offline decision replay. */
    public function snapshot():array
    {
        $this->assertCurrent($this->scope);
        return $this->captured['inputs']+['input_sha256'=>$this->captured['input_sha256']];
    }

    /** Redacted provenance only; neither balances nor candle/price/risk payloads are reported. */
    public function report():array
    {
        if ($this->captured===null) { throw new RuntimeException('Strategy has no captured decision.'); }
        return ['profit'=>Profit::identity(),'strategy_version'=>Strategy::VERSION,'input_sha256'=>$this->captured['input_sha256'],
            'scope'=>'decision_planning','expires_at_ms'=>$this->captured['valid_until_ms'],
            'allocation_status'=>$this->captured['allocation']['status']??'equal_no_history',
            'allocation_target'=>$this->captured['allocation']['target']??null,
            'allocation_minimum'=>$this->captured['allocation']['minimum']??null,
            'legacy_paper_engine'=>'m4-paper-v1','legacy_equivalence'=>false];
    }
}
