<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Config,Database,Ledger};
use Trademinator\Client\M3\{Normalize,Numbers};
use Trademinator\Client\M4\{Decimal as D,Server};
use Trademinator\Client\M5\{Authorization,ExchangePort,Execution,Journal,OrderObservation,
    Qualification,ServerSignal,Strategy,StrategyAccountingPort,StrategyLedger,StrategyProvider};

$checks=0;
function providerCheck(bool $ok,string $label):void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;echo 'PASS '.$label.PHP_EOL;
}
function providerRefuses(callable $run,string $label):void
{
    try { $run(); }
    catch (RuntimeException|InvalidArgumentException) { providerCheck(true,$label);return; }
    providerCheck(false,$label);
}
function providerFixture():array
{
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $account=$ledger->createAccount('cryptocom','Strategy provider fixture');
    $target=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $otherQuote=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $ledger->registerMarket($account,'SOL/USD','SOL','USD');
    $cad=$ledger->registerMarket($account,'DOGE/CAD','DOGE','CAD');
    $other=$ledger->createAccount('cryptocom','Other strategy account');
    $otherMarket=$ledger->registerMarket($other,'ETH/USD','ETH','USD');
    $subscription='00000000-0000-4000-8000-000000000001';
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE',subscription_id=? WHERE id IN (?,?,?)")
        ->execute([$subscription,$target,$cad,$otherMarket]);
    $db->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$otherQuote]);
    $fill=Normalize::trade(['id'=>'actual-fill','order'=>'actual-order','symbol'=>'ETH/USD','side'=>'BUY',
        'timestamp'=>180000,'amount'=>'2','price'=>'101','cost'=>'202','fees'=>[]]);
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$target,'exchange_order_id'=>'actual-order',
        'side'=>'BUY','order_type'=>'LIMIT','status'=>'filled','quantity'=>'2','filled_quantity'=>'2',
        'price'=>'999','average_price'=>'101','cost_amount'=>'202','occurred_at'=>Numbers::iso(120000),
        'updated_at'=>Numbers::iso(180000),'metadata'=>['m3'=>['origin'=>'manual','submission'=>'confirmed',
            'fills'=>['actual-fill'=>$fill],'fees'=>[]]]]);
    return ['db'=>$db,'ledger'=>$ledger,'reader'=>new StrategyLedger($db),'target'=>$target,'other_quote'=>$otherQuote,
        'market'=>['account_id'=>$account,'exchange'=>'cryptocom','symbol'=>'ETH/USD'],'subscription'=>$subscription];
}
function providerSignal(array $market,string $subscription,int $now,int $expires):array
{
    return ['api_version'=>1,'market'=>['subscription_id'=>$subscription,'active'=>true,
        'exchange'=>['class'=>$market['exchange']],'symbol'=>$market['symbol'],'period'=>'1m',
        'signal'=>['id'=>'00000000-0000-4000-8000-000000000002','period'=>'1m',
            'model_id'=>'00000000-0000-4000-8000-000000000003','action'=>'buy','reason'=>'supported',
            'evidence_status'=>'supported','is_current_model'=>true,'is_fresh'=>true,'expires_at_ms'=>$expires,
            'decision_at_ms'=>$now-5000,'recorded_at_ms'=>$now-4000,'confidence'=>null]]];
}
function providerInputs(int $now=245000):array
{
    $last=intdiv($now,60000)*60000-60000;
    return ['risk'=>['api_version'=>1,'risk_factor'=>'0.25','algorithm_version'=>'questionnaire-risk-v1','source'=>'default'],
        'candles'=>[
            [(string)($last-120000),'103.0000000000000000000000000000','104','102','103',100],
            [(string)($last-60000),'102','103','101',102.0,'2e2'],
            [(string)$last,'99','100','98','99','300'],
            [(string)($last+60000),'90','91','89','90','999999999'],
        ],
        'book'=>['symbol'=>'ETH/USD','timestamp'=>(string)$now,
            'bids'=>[['9.9993e1','1e1'],['99','20']], 'asks'=>[[100.007,10],['101','20']]]];
}
function providerRules():array
{
    return ['tick_size'=>'0.01','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1',
        'highest_fee'=>'0.002','fee_asset'=>'quote','buy_gtd'=>false];
}
function providerWallet():array
{
    return ['USD'=>['free'=>'1000','used'=>'0','total'=>'1000'],'ETH'=>['free'=>'2','used'=>'0','total'=>'2']];
}

/** A transport spy: execution guards run before any simulated write is counted. */
final class ProviderExchangeSpy implements ExchangePort
{
    public array $orders=[],$submitted=[];
    public int $walletReads=0,$openReads=0,$ruleReads=0,$submitAttempts=0,$cancellations=0;
    public ?Closure $onBalance=null,$beforeWrite=null,$onOrder=null;
    public function rules(array $m):array { ++$this->ruleReads;return providerRules(); }
    public function openOrders(array $m):array
    {
        ++$this->openReads;
        return array_keys(array_filter($this->orders,static fn(array $o):bool=>
            $o['symbol']===$m['symbol'] && in_array($o['status'],['open','partially_filled'],true)));
    }
    public function balances(array $m):array
    {
        ++$this->walletReads;($this->onBalance??static function():void {})($this->walletReads);
        return providerWallet();
    }
    public function order(array $m,string $id):array
    {
        ($this->onOrder??static function():void {})($id);
        return $this->orders[$id]??throw new RuntimeException('Unknown fixture exchange order.');
    }
    public function cancel(array $m,string $id):void { ++$this->cancellations;$this->orders[$id]['status']='cancelled'; }
    public function submit(array $m,array $order,?Closure $beforeWrite=null):array
    {
        ++$this->submitAttempts;
        ($this->beforeWrite??static function():void {})($order);
        if ($beforeWrite===null) { throw new RuntimeException('Fixture requires the real submission guard.'); }
        $beforeWrite();
        $id='provider-order-'.(count($this->submitted)+1);$this->submitted[]=$order;
        $this->orders[$id]=['id'=>$id,'symbol'=>$m['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','status'=>'open','amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
        return ['id'=>$id];
    }
}
final class ProviderAccountingSpy implements StrategyAccountingPort
{
    public int $invalidations=0;
    public function __construct(private readonly Database $database) {}
    public function assertStrategyScope(StrategyLedger $ledger):void { $ledger->assertScope($this->database); }
    public function withOwnership(array $m,callable $work):mixed { return $work(); }
    public function reconcile(array $m,array $ids,int $afterMs):array
    {
        return ['reconciled'=>true,'balances'=>providerWallet(),'at_ms'=>$afterMs];
    }
    public function invalidate(array $m):void { ++$this->invalidations; }
    public function assertCurrent(array $m):void {}
    public function sellCapacity(array $m,string $p,array $r,string $minimumProfit,string $reserved):string { return '0'; }
}

$directory=sys_get_temp_dir().'/tm-m5214-provider-'.bin2hex(random_bytes(8));Backup::ensureDirectory($directory);
$oldKey=getenv('TM_M5214_PROVIDER_TEST_KEY');
try {
    $fixture=providerFixture();$m=$fixture['market'];$subscription=$fixture['subscription'];
    $now=245000;$clock=static function()use(&$now):int { return $now; };
    $raw=providerSignal($m,$subscription,$now,365000);
    $consult=new ServerSignal($subscription,'1m',static function(string $id)use(&$raw,$subscription):array {
        if ($id!==$subscription) { throw new RuntimeException('Unexpected signal subscription.'); }return $raw;
    },$clock);
    $signal=$consult($m);$inputs=providerInputs();$calls=[];$hook=null;
    $read=static function(string $kind,array $scope,string $period)use(&$inputs,&$calls,&$hook):mixed {
        $calls[]=[$kind,$scope,$period];if ($hook!==null) { $hook($kind); }
        return $inputs[$kind]??throw new RuntimeException('Missing fixture source.');
    };
    $provider=new StrategyProvider($fixture['reader'],$m,$subscription,'1m',$read,$clock);
    $cycle=['slot_ms'=>240000,'next_evaluation_ms'=>365000,'expires_at_ms'=>365000];
    $before=$fixture['ledger']->accountSnapshot($m['account_id']);
    $candidates=$provider($m,$signal,providerRules(),providerWallet(),$cycle);
    providerCheck(array_column($calls,0)===['risk','candles','book'],
        'production provider reads authenticated risk, closed candles, then the latest public book');
    providerCheck(array_unique(array_column($calls,2))===['1m']
        && array_reduce($calls,static fn(bool $ok,array $call):bool=>$ok && $call[1]===$m,true),
        'every strategy source receives the exact account, exchange, symbol and period');
    $snapshot=$provider->snapshot();$report=$provider->report();
    providerCheck($snapshot['strategy_version']===Strategy::VERSION && $snapshot['market']===$m
        && $snapshot['subscription']===$subscription && $snapshot['period']==='1m',
        'captured decision binds version, account, market, subscription and candle period');
    providerCheck($snapshot['evidence']['quote_markets']===2
        && $snapshot['evidence']['campaign']===['side'=>'buy','quantity'=>'2','value'=>'202','last_price'=>'101'],
        'allocation count and campaign come from actual local market selection and fills');
    providerCheck($provider->permitsLimit('buy','100.99') && !$provider->permitsLimit('buy','101')
        && !$provider->permitsLimit('buy','101.01') && !$provider->permitsLimit('sell','102'),
        'final rounded price must improve and match the captured direction');
    providerCheck(count($snapshot['evidence']['candles'])===3
        && $snapshot['evidence']['candles'][2][0]===180000
        && D::cmp($candidates['main']['liquidity_cap'],'6')===0,
        'open candle is discarded and cannot inflate the three-bar liquidity forecast');
    providerCheck($snapshot['evidence']['book']['observed_at_ms']===245000
        && $snapshot['evidence']['book']['asks'][0]===['100.007','10']
        && $snapshot['evidence']['candles'][1][4]==='102'
        && $snapshot['evidence']['candles'][1][5]==='200',
        'CCXT decimal and timestamp boundary values normalize before exact strategy arithmetic');
    providerCheck($report['input_sha256']===$snapshot['input_sha256']
        && preg_match('/^[a-f0-9]{64}$/D',$report['input_sha256'])===1
        && $report['legacy_equivalence']===false && $report['legacy_paper_engine']==='m4-paper-v1',
        'report identifies exact captured inputs without claiming frozen M4 equivalence');
    providerCheck(array_intersect(['balances','book','candles','risk_factor','campaign','account_id'],array_keys($report))===[],
        'shared provenance report omits private financial and strategy payloads');
    $snapshot['evidence']['risk']['risk_factor']='0.99';
    providerCheck($provider->snapshot()['evidence']['risk']['risk_factor']==='0.25',
        'editing a returned private snapshot cannot mutate the guarded decision');
    $provider->assertCurrent($m);
    providerCheck($fixture['ledger']->accountSnapshot($m['account_id'])===$before,
        'source ledger remains unchanged during capture and freshness checks');

    $calls=[];$overridden=$cycle+['now_ms'=>1,'stale_ms'=>1,'quote_markets'=>1,'campaign'=>null];
    $provider($m,$signal,providerRules(),providerWallet(),$overridden);$captured=$provider->snapshot();
    providerCheck($captured['context']['now_ms']===245000 && $captured['context']['stale_ms']===30000
        && $captured['evidence']['quote_markets']===2 && $captured['evidence']['campaign']!==null,
        'caller cannot override provider clock, freshness policy, allocation count or campaign');

    $badSignals=[
        'wrong subscription'=>static function(array &$s):void { $s['evidence']['detail']['market']['subscription_id']='00000000-0000-4000-8000-000000000009'; },
        'wrong symbol'=>static function(array &$s):void { $s['evidence']['detail']['market']['symbol']='BTC/USD'; },
        'wrong exchange'=>static function(array &$s):void { $s['evidence']['detail']['market']['exchange']['class']='kraken'; },
        'changed period'=>static function(array &$s):void { $s['evidence']['detail']['market']['period']='5m'; },
        'unsupported API version'=>static function(array &$s):void { $s['evidence']['detail']['api_version']=2; },
        'outer action drift'=>static function(array &$s):void { $s['action']='sell'; },
        'inactive subscription'=>static function(array &$s):void { $s['evidence']['detail']['market']['active']=false; },
        'invented eligible signal'=>static function(array &$s):void { unset($s['evidence']); },
    ];
    foreach ($badSignals as $label=>$mutate) {
        $bad=$signal;$mutate($bad);$calls=[];
        providerRefuses(fn()=>$provider($m,$bad,providerRules(),providerWallet(),$cycle),$label.' blocks strategy capture');
        providerCheck($calls===[],$label.' is rejected before reading risk or public data');
    }

    // A new failure invalidates the previous usable capture, never falls back to it.
    $provider($m,$signal,providerRules(),providerWallet(),$cycle);
    $inputs['risk']['risk_factor']='0.5';$calls=[];
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),
        'invalid Server risk cannot fall back to a local or previously captured value');
    providerCheck(array_column($calls,0)===['risk'],'bad risk stops before exchange market data reads');
    providerRefuses(fn()=>$provider->snapshot(),'failed capture clears the previous private snapshot');
    providerRefuses(fn()=>$provider->assertCurrent($m),'failed capture clears the previous write guard');
    providerRefuses(fn()=>$provider->report(),'failed capture clears the previous provenance report');
    $inputs=providerInputs();

    $badInputs=[
        'wrong book symbol'=>static function(array &$v):void { $v['book']['symbol']='BTC/USD'; },
        'stale book timestamp'=>static function(array &$v):void { $v['book']['timestamp']='214999'; },
        'future book timestamp'=>static function(array &$v):void { $v['book']['timestamp']='245001'; },
        'book response shape'=>static function(array &$v):void { $v['book']='not-an-object'; },
        'candle response shape'=>static function(array &$v):void { $v['candles']='not-an-array'; },
        'risk response version'=>static function(array &$v):void { $v['risk']['api_version']=2; },
        'future candle'=>static function(array &$v):void { $v['candles'][3][0]=245001; },
        'unordered candles'=>static function(array &$v):void { $v['candles']=array_reverse($v['candles']); },
        'missing closed interval'=>static function(array &$v):void { $v['candles'][1][0]=130000; },
        'nonfinite public amount'=>static function(array &$v):void { $v['book']['asks'][0][1]=INF; },
    ];
    foreach ($badInputs as $label=>$mutate) {
        $inputs=providerInputs();$mutate($inputs);
        providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),$label.' blocks capture');
    }
    $inputs=providerInputs();unset($inputs['book']['timestamp']);
    $provider($m,$signal,providerRules(),providerWallet(),$cycle);
    providerCheck($provider->snapshot()['evidence']['book']['observed_at_ms']===245000,
        'untimestamped public snapshot uses request start as its conservative observation time');
    $hook=static function(string $kind)use(&$now):void { if ($kind==='book') { $now+=30001; } };
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),
        'slow untimestamped book cannot appear fresh merely because it just returned');
    $now=245000;$hook=null;$inputs=providerInputs();
    $hook=static function(string $kind)use(&$now,&$inputs):void {
        if ($kind==='risk') { $now+=30001;$inputs['book']['timestamp']=(string)$now; }
    };
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),
        'slow whole capture cannot refresh old risk evidence using a newer book');
    $now=245000;$hook=null;$inputs=providerInputs();
    $hook=static function(string $kind)use(&$now):void { if ($kind==='book') { --$now; } };
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),'backwards clock movement invalidates capture');
    $now=245000;$hook=null;
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),array_replace($cycle,['expires_at_ms'=>364999])),
        'cycle deadline must agree with signal and scheduler scope');
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),array_replace($cycle,['slot_ms'=>245001])),
        'future scheduler slot cannot capture strategy evidence');
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),
        array_replace($cycle,['next_evaluation_ms'=>245000,'expires_at_ms'=>245000])),
        'elapsed evaluation context cannot capture new strategy evidence');
    providerRefuses(fn()=>$provider(array_replace($m,['symbol'=>'BTC/USD']),$signal,providerRules(),providerWallet(),$cycle),
        'provider cannot be reused for another market');
    providerRefuses(fn()=>new StrategyProvider($fixture['reader'],$m,$subscription,'1M',$read,$clock),
        'variable calendar month cannot masquerade as a fixed candle interval');
    providerRefuses(fn()=>new StrategyProvider($fixture['reader'],$m,$subscription,'1m',$read,$clock,['strategy_version'=>'m4-paper-v1']),
        'caller cannot select a legacy strategy version through an unrecognized policy field');

    $fixture['db']->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')
        ->execute(['00000000-0000-4000-8000-000000000009',$fixture['target']]);
    providerRefuses(fn()=>$provider($m,$signal,providerRules(),providerWallet(),$cycle),
        'local registered subscription must match the signal provider binding');
    $fixture['db']->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')->execute([$subscription,$fixture['target']]);
    $provider($m,$signal,providerRules(),providerWallet(),$cycle);
    $fixture['db']->pdo()->prepare("UPDATE markets SET state='STOPPED' WHERE id=?")->execute([$fixture['other_quote']]);
    providerRefuses(fn()=>$provider->assertCurrent($m),'quote-market selection drift invalidates a captured candidate');
    $fixture['db']->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$fixture['other_quote']]);
    $provider($m,$signal,providerRules(),providerWallet(),$cycle);$now=275000;
    providerRefuses(fn()=>$provider->assertCurrent($m),'guard expires at the public-evidence boundary before signal expiry');
    $now=245000;$provider($m,$signal,providerRules(),providerWallet(),$cycle);
    $originalDigest=$provider->report()['input_sha256'];
    providerRefuses(fn()=>$provider->assertCurrent($m,str_repeat('0',64)),
        'a current decision cannot satisfy a different pinned input digest');
    ++$now;$provider($m,$signal,providerRules(),providerWallet(),$cycle);
    providerCheck($provider->report()['input_sha256']!==$originalDigest,
        'recapture receives a new digest even when rounded candidate prices are unchanged');
    providerRefuses(fn()=>$provider->assertCurrent($m,$originalDigest),
        'recapture cannot silently replace inputs pinned by an in-flight evaluation');
    $provider->assertCurrent($m,$provider->report()['input_sha256']);
    $now=245000;

    // Execution uses the real StrategyProvider and a real SQLite strategy
    // ledger. Only account preparation and the exchange transport are spies.
    $execute=static function(string $scenario)use($directory):array {
        $f=providerFixture();$scope=$f['market'];$sub=$f['subscription'];$time=245000;
        $timeNow=static function()use(&$time):int { return $time; };
        $serverRaw=providerSignal($scope,$sub,$time,365000);
        $serverSignal=new ServerSignal($sub,'1m',static fn():array=>$serverRaw,$timeNow);
        $source=providerInputs();$reads=[];
        $strategy=new StrategyProvider($f['reader'],$scope,$sub,'1m',
            static function(string $kind,array $m,string $period)use($source,&$reads):array {
                $reads[]=$kind;return $source[$kind];
            },$timeNow);
        $venue=new ProviderExchangeSpy();
        $accounting=new ProviderAccountingSpy($scenario==='wrong_database'?new Database(':memory:'):$f['db']);
        $cycle=['slot_ms'=>240000,'next_evaluation_ms'=>365000,'expires_at_ms'=>365000];
        if ($scenario==='wallet_expiry') {
            $venue->onBalance=static function(int $reads)use(&$time):void { if ($reads===2) { $time=275000; } };
        } elseif ($scenario==='adapter_expiry') {
            $venue->beforeWrite=static function()use(&$time):void { $time=275000; };
        } elseif ($scenario==='after_main_expiry') {
            $venue->onOrder=static function()use(&$time):void { $time=275000; };
        } elseif ($scenario==='recapture') {
            $venue->beforeWrite=static function()use(&$time,$strategy,$serverSignal,$scope,$cycle):void {
                ++$time;$strategy($scope,$serverSignal($scope),providerRules(),providerWallet(),$cycle);
            };
        } elseif ($scenario==='selection_drift') {
            $venue->onBalance=static function(int $reads)use($f):void {
                if ($reads===2) {
                    $f['db']->pdo()->prepare("UPDATE markets SET state='STOPPED' WHERE id=?")->execute([$f['other_quote']]);
                }
            };
        }
        $auth=$scenario==='unauthorized'?new Authorization():new Authorization([
            'enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>[$scope]]);
        $qual=$scenario==='unqualified'?new Qualification():new Qualification([
            $scope+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);
        $journal=new Journal($directory.'/'.$scenario);
        $monitor=new OrderObservation();
        $execution=new Execution($journal,$venue,$accounting,$auth,$qual,$timeNow,observation:$monitor);
        $result=null;$failed=false;
        try { $result=$execution->evaluate($scope,240000,365000,$serverSignal,$strategy); }
        catch (RuntimeException) { $failed=true; }
        return ['monitor'=>$monitor->afterEvaluation(),'failed'=>$failed,'result'=>$result,'reads'=>$reads,'submitted'=>$venue->submitted,
            'attempts'=>$venue->submitAttempts,'orders'=>$venue->orders,'cancellations'=>$venue->cancellations,
            'exchange_reads'=>$venue->openReads+$venue->ruleReads+$venue->walletReads,
            'state'=>$journal->state($scope)];
    };
    $normal=$execute('accepted');
    providerCheck(!$normal['failed'] && $normal['result']['status']==='submitted'
        && count($normal['submitted'])===1 && $normal['orders']['provider-order-1']['status']==='open',
        'missing comparable inference preserves the open Main');
    providerCheck(($normal['result']['strategy']['strategy_version']??null)===Strategy::VERSION
        && $normal['reads']===['risk','candles','book'] && $normal['cancellations']===0,
        'matching strategy and accounting ledger scope allows one capture with redacted provenance');
    $eta=$normal['monitor']['fill_estimates_ms'];
    providerCheck($normal['monitor']['open_indices']===[0] && !$normal['monitor']['partial']
        && count($eta)===1 && $eta[0]>=245000,
        'Main retains its estimate without an unverified Backup');
    $out=$execute('wrong_database');
    providerCheck($out['failed'] && $out['reads']===[] && $out['exchange_reads']===0
        && $out['attempts']===0 && $out['cancellations']===0 && $out['state']===null,
        'strategy bound to another database is rejected before risk, public data, exchange reads or writes');
    foreach (['unauthorized','unqualified'] as $scenario) {
        $out=$execute($scenario);
        providerCheck($out['failed'] && $out['reads']===[] && $out['attempts']===0,
            'strategy integration preserves the independent '.$scenario.' execution gate');
    }
    $out=$execute('wallet_expiry');
    providerCheck($out['failed'] && $out['submitted']===[] && $out['attempts']===0,
        'public evidence expiring during wallet reads prevents Main transmission');
    $out=$execute('adapter_expiry');
    providerCheck($out['failed'] && $out['submitted']===[] && $out['attempts']===1,
        'public evidence expiring inside the adapter is blocked by the final before-write guard');
    $out=$execute('selection_drift');
    providerCheck($out['failed'] && $out['submitted']===[],
        'local allocation drift during wallet reads blocks execution');
    $out=$execute('recapture');
    providerCheck($out['failed'] && $out['submitted']===[] && $out['attempts']===1,
        'adapter cannot replace pinned decision evidence by recapturing the provider');
    $out=$execute('after_main_expiry');
    providerCheck($out['failed'] && count($out['submitted'])===1 && $out['submitted'][0]['role']==='main',
        'public evidence expiring after Main acceptance prevents Backup');
    providerCheck($out['state']['phase']==='uncertain'
        && $out['state']['exchange_ids']===['provider-order-1']
        && $out['orders']['provider-order-1']['status']==='open',
        'failed Backup guard retains the accepted Main exchange ID for normal recovery');

    // Exercise the production factory with the existing injected Server
    // transport and a public-read-only CCXT double. No real network is used.
    putenv('TM_M5214_PROVIDER_TEST_KEY=fixture-provider-server-key');
    $factory=providerFixture();$factoryNow=(int)floor(microtime(true)*1000);
    $factoryInputs=providerInputs($factoryNow);$events=(object)['calls'=>[]];
    $server=new Server(new Config(['data_dir'=>$directory.'/server','server_url'=>'https://example.invalid',
        'server_api_key_env'=>'TM_M5214_PROVIDER_TEST_KEY']),
        static function(string $id,string $resource,?array $body,array $query)use($events,$factoryInputs):array {
            $events->calls[]=['risk',$id,$resource,$body,$query];
            return $factoryInputs['risk'];
        });
    $ccxt=new class($events,$factoryInputs) {
        public string $id='cryptocom';
        public function __construct(private object $events,private array $inputs) {}
        public function fetch_ohlcv(string $symbol,string $period,?int $since=null,?int $limit=null):array
        {
            $this->events->calls[]=['candles',$symbol,$period,$since,$limit];return $this->inputs['candles'];
        }
        public function fetch_order_book(string $symbol):array
        {
            $this->events->calls[]=['book',$symbol];return $this->inputs['book'];
        }
    };
    $factoryProvider=StrategyProvider::fromServer($factory['reader'],$factory['market'],$factory['subscription'],'1m',$ccxt,$server);
    $factoryRaw=providerSignal($factory['market'],$factory['subscription'],$factoryNow,$factoryNow+120000);
    $factorySignal=(new ServerSignal($factory['subscription'],'1m',static fn():array=>$factoryRaw))($factory['market']);
    $factoryCandidates=$factoryProvider($factory['market'],$factorySignal,providerRules(),providerWallet(),[
        'slot_ms'=>$factoryNow,'next_evaluation_ms'=>$factoryNow+120000,'expires_at_ms'=>$factoryNow+120000]);
    providerCheck(isset($factoryCandidates['main']) && array_column($events->calls,0)===['risk','candles','book'],
        'production factory uses existing Server transport and unified CCXT read methods');
    providerCheck($events->calls[0]===['risk','','risk-factor',null,[]]
        && $events->calls[1]===['candles','ETH/USD','1m',null,4]
        && $events->calls[2]===['book','ETH/USD'],
        'factory preserves authenticated risk endpoint and exact bounded market-data request scope');
    $ccxt->id='kraken';
    providerRefuses(fn()=>StrategyProvider::fromServer($factory['reader'],$factory['market'],$factory['subscription'],'1m',$ccxt,$server),
        'factory cannot bind another exchange reader to the selected account');

    echo json_encode(['suite'=>'m5-strategy-provider','status'=>'passed','checks'=>$checks,'network_requests'=>0,
        'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if ($oldKey===false) { putenv('TM_M5214_PROVIDER_TEST_KEY'); }
    else { putenv('TM_M5214_PROVIDER_TEST_KEY='.$oldKey); }
    $paths=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($paths as $path) { $path->isDir()?rmdir($path->getPathname()):unlink($path->getPathname()); }
    rmdir($directory);
}
