<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M2\CommercialState;
use Trademinator\Client\M4\{FailureDiagnostics,IntelligenceSetup,Live,LiveFeed,RequestDeferred,Server,ServerRequestFailed,Settings,Store};

$checks=0;
function verifyRefresh(bool $ok,string $why):void {global $checks;if(!$ok){throw new RuntimeException($why);}++$checks;echo "PASS $why\n";}
function modelUuid(int $n):string {return '00000000-0000-4000-8000-'.str_pad((string)$n,12,'0',STR_PAD_LEFT);}
$dir=sys_get_temp_dir().'/m4-model-refresh-'.bin2hex(random_bytes(6));
putenv('M4_REFRESH_KEY=fixture-key');
$config=new Config(['data_dir'=>$dir,'server_url'=>'https://example.invalid','server_api_key_env'=>'M4_REFRESH_KEY']);
$store=new Store($dir.'/paper');
$settings=Settings::validate(['account'=>'paper-binance','source_exchange'=>'binance','execution_exchange'=>'binance',
    'reporting_currency'=>'USD','balances'=>['USD'=>'1000','BTC'=>'0'],'stale_ms'=>30000,
    'markets'=>['BTC/USD'=>['tick_size'=>'0.01','amount_step'=>'0.001','minimum_amount'=>'0.001','minimum_cost'=>'1',
        'maker_fee'=>'0.001','taker_fee'=>'0.001','fee_asset'=>'get','period_ms'=>3600000,'evaluation_ms'=>1200000,
        'intelligence'=>['subscription'=>modelUuid(1),'model_id'=>modelUuid(2),'period'=>'1h','source'=>'current','family'=>'production','warmup'=>3]]]]);
function refreshFeed(float &$time):array {
    $rest=new class($time) {
        public string $id='binance';public int $precisionMode=\ccxt\TICK_SIZE;
        public array $fees=['trading'=>['maker'=>'0.001','taker'=>'0.001','percentage'=>true,'feeSide'=>'get']];
        public array $has=['fetchTrades'=>false],$markets=[],$markets_by_id=[],$symbols=[],$ids=[];
        public int $loads=0,$books=0;public bool $inactive=false;
        public float $time;
        public function __construct(float &$time){$this->time=&$time;}
        public function load_markets(bool $reload):void {++$this->loads;$this->markets=['BTC/USD'=>$this->market('BTC/USD')];}
        public function market(string $symbol):array {return ['symbol'=>$symbol,'spot'=>true,'active'=>!$this->inactive,
            'precision'=>['price'=>'0.01','amount'=>'0.001'],'limits'=>['amount'=>['min'=>'0.001'],'cost'=>['min'=>'1']]];}
        public function fetch_order_book(string $symbol,int $limit):array {++$this->books;return ['timestamp'=>(int)($this->time*1000),'bids'=>[['10','100']],'asks'=>[['10.01','100']]];}
        public function fetch_ohlcv(string $symbol,string $period,mixed $since,int $limit):array {
            $at=intdiv((int)($this->time*1000),3600000)*3600000;
            return [[$at-7200000,'10','10','10','10','10'],[$at-3600000,'10','10','10','10','10']];
        }
    };
    $feed=(new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($feed,'rest'))->setValue($feed,$rest);
    return [$feed,$rest];
}
function runRefresh(Store $store,string $run,Server $server,float &$time,object $feed,array &$events,int $seconds=15):array {
    return Live::run($store,$run,$server,$seconds,static function(array $e)use(&$events):void{$events[]=$e;},
        static fn()=>$feed,null,null,static function()use(&$time):float{return $time;},
        static function(int $us)use(&$time):void{$time+=$us/1000000;});
}
function modelError():ServerRequestFailed {return ServerRequestFailed::fromResponse(409,0,['code'=>'model_unavailable','reason'=>'stale_model','message'=>'SECRET_SERVER_BODY']);}
try {
    $error=modelError();$detail=FailureDiagnostics::describe($error,'binance','server_inference','https');
    verifyRefresh($error->modelUnavailable() && $detail['http_status']===409 && $detail['reason']==='stale_model'
        && !str_contains(json_encode($detail),'SECRET'),'Safe error diagnostics retain HTTP and model reason only');
    foreach ([200,401,403,404,429,500] as $status) {
        verifyRefresh(!ServerRequestFailed::fromResponse($status,0,['code'=>'model_unavailable','reason'=>'stale_model'])->modelUnavailable(),
            'HTTP '.$status.' cannot masquerade as a model-refresh response');
    }
    $bad=ServerRequestFailed::fromResponse(409,0,['code'=>'model_unavailable','reason'=>'SECRET_UNTRUSTED_TEXT','message'=>'SECRET']);
    verifyRefresh(!str_contains($bad->getMessage(),'SECRET') && !$bad->modelUnavailable(),'Unknown remote diagnostic text is not exposed or acted on');
    $run='auto-binance-0123456789abcdef';$store->create($run,$settings);
    $time=microtime(true);[$feed,$rest]=refreshFeed($time);$events=[];$inferred=[];$catalogs=0;
    $store->apply($run,['type'=>'gap','id'=>'existing-gap','symbol'=>'BTC/USD','time_ms'=>(int)($time*1000)-1000]);
    $server=new Server($config,static function($sub,$resource,$body,$query)use(&$catalogs,&$inferred):array {
        if($resource==='replay/models') {++$catalogs;return ['api_version'=>1,'symbol'=>'BTC/USD','models'=>[
            ['model_id'=>modelUuid(99),'family'=>'shadow','status'=>'ready','current'=>true],
            ['model_id'=>modelUuid(3),'family'=>'production','status'=>'ready','current'=>true]]];}
        $inferred[]=$body['model_id'];if($body['model_id']===modelUuid(2)){throw modelError();}
        return ['signal'=>['action'=>'hodl','model_id'=>$body['model_id']]];
    });
    runRefresh($store,$run,$server,$time,$feed,$events);
    $saved=$store->run($run);
    verifyRefresh($inferred===[modelUuid(2),modelUuid(3)] && $catalogs===1,'Expired legacy automatic selection recovers through one current-model discovery');
    verifyRefresh($saved['config']===$settings && $saved['resolved_config']['markets']['BTC/USD']['intelligence']['model_id']===modelUuid(3),
        'Only the resolved pointer changes; original configuration is preserved');
    verifyRefresh(!$saved['state']['paused']['BTC/USD'] && end($saved['state']['decisions'])['intelligence']['signal']['model_id']===modelUuid(3),
        'Paused run resumes only with successful inference from the replacement');
    verifyRefresh($rest->books>=2 && $rest->loads>=1,'Model recovery traverses fresh public-book and market-rule checks');
    verifyRefresh($store->replay($run,'replay-model-refresh')['matched'],'Model rollover and gap recovery preserve exact financial replay');
    $events=[];$inferred=[];$time=microtime(true)+20;[$feed,$rest]=refreshFeed($time);
    runRefresh($store,$run,$server,$time,$feed,$events,3);
    verifyRefresh($inferred===[modelUuid(3)] && $catalogs===1,'Restart retains the recovered model without rediscovering or reverting');
    $before=$store->run($run);
    try {$store->replaceResolvedModel($run,'BTC/USD',modelUuid(2),modelUuid(4));verifyRefresh(false,'Conflict must fail');}
    catch(RuntimeException){verifyRefresh($store->run($run)===$before,'Conflicting pointer update cannot overwrite recovered configuration');}

    foreach(['pinned','historical','shadow','forbidden','not-found','rate-limit','outage','no-ready','same-model','denied-discovery','deferred-discovery','rules-changed','lease-lost'] as $index=>$case) {
        $run='auto-binance-'.str_pad(dechex($index+30),16,'0',STR_PAD_LEFT);$s=$settings;
        if($case==='pinned'){$run='pinned-research';}
        if($case==='historical'){$s['markets']['BTC/USD']['intelligence']['source']='historical';}
        if($case==='shadow'){$s['markets']['BTC/USD']['intelligence']['family']='shadow';}
        $store->create($run,$s);$time=microtime(true);[$feed,$rest]=refreshFeed($time);$events=[];$calls=[];$active=true;
        $server=new Server($config,static function($sub,$resource,$body,$query)use($case,&$calls,$rest,$feed,&$active):array {
            $calls[]=$resource;
            if($resource==='replay/models') {
                if($case==='denied-discovery'){throw new ServerRequestFailed(403);}
                if($case==='deferred-discovery'){throw new RequestDeferred(60000);}
                if($case==='rules-changed'){$rest->inactive=true;(new ReflectionProperty($feed,'rulesLoadedAt'))->setValue($feed,0);}
                if($case==='lease-lost'){$active=false;}
                return ['api_version'=>1,'symbol'=>'BTC/USD','models'=>$case==='no-ready'?[]:[
                    ['model_id'=>modelUuid($case==='same-model'?2:3),'family'=>'production','status'=>'ready','current'=>true]]];
            }
            $status=['forbidden'=>403,'not-found'=>404,'rate-limit'=>429,'outage'=>500][$case]??409;
            if($status===409){throw modelError();}throw new ServerRequestFailed($status);
        });
        Live::run($store,$run,$server,15,static function(array $e)use(&$events):void{$events[]=$e;},static fn()=>$feed,
            static function()use(&$active):bool{return $active;},null,static function()use(&$time):float{return $time;},
            static function(int $us)use(&$time):void{$time+=$us/1000000;});
        $state=$store->run($run)['state'];
        verifyRefresh(!$state['orders'] && !$state['fills'] && !$state['decisions'],'No decision or order on '.$case);
        $discoveries=count(array_filter($calls,static fn($v)=>$v==='replay/models'));
        if(in_array($case,['pinned','historical','shadow','forbidden','not-found','rate-limit','outage'],true)) {
            verifyRefresh($discoveries===0,'No automatic replacement for '.$case);
        } else {
            verifyRefresh($discoveries>=1 && count($calls)<=4,'Refresh remains bounded for '.$case);
        }
        if($case==='rules-changed') {
            verifyRefresh(count(array_filter($calls,static fn($v)=>$v==='replay/infer'))===1 && $rest->loads>=2,
                'Fresh inactive market after discovery blocks replacement inference');
        }
        if($case==='lease-lost') {
            verifyRefresh($store->run($run)['resolved_config']['markets']['BTC/USD']['intelligence']['model_id']===modelUuid(2),
                'Lease loss prevents persisting a discovered model');
        }
    }
    // Real request path rejects missing/revoked authority before any network I/O.
    $real=new Server($config);$path=CommercialState::directory($dir).'/snapshot.json';
    foreach(['missing','revoked','stale'] as $case) {
        if($case!=='missing'){Paths::atomicJson($path,['protocol_version'=>1,'checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-($case==='stale'?3600:0)),
            'markets'=>[['id'=>'fixture','subscription_id'=>modelUuid(1),'exchange'=>'binance','symbol'=>'BTC/USD',
                'state'=>'active','owned_by_this_instance'=>true,'paid'=>true,'paid_until'=>gmdate('c',time()+3600),
                'permissions'=>['intelligence'=>$case==='stale','paper_trading'=>true]]]]);}
        try {IntelligenceSetup::refresh($settings,'BTC/USD',$real);verifyRefresh(false,'Authority must reject discovery');}
        catch(ServerRequestFailed $e){verifyRefresh($e->status===403,'Model discovery preserves '.$case.' permission checks');}
    }
    echo json_encode(['suite'=>'m4-model-refresh','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0]).PHP_EOL;
} finally {putenv('M4_REFRESH_KEY');}
