<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M2\{CommercialState,NewsQueue,Scheduler};
use Trademinator\Client\M4\{Live,NewsCheck,NewsComparison,Server,ServerRequestFailed,Settings,Store};

function verify(bool $condition,string $label):void
{
    if (!$condition) { throw new RuntimeException($label); }
    echo 'PASS '.$label.PHP_EOL;
}
function rejects(callable $work,string $label):void
{
    try { $work(); } catch (RuntimeException) { verify(true,$label); return; }
    throw new RuntimeException($label);
}
$dir=sys_get_temp_dir().'/news-check-'.bin2hex(random_bytes(8));
$commercial=CommercialState::directory($dir);
$sub='00000000-0000-4000-8000-000000000001';
$model='00000000-0000-4000-8000-000000000002';
$base=1800000000000;
$now=$base+60000;
$clock=static function () use (&$now):int { return $now; };
Paths::atomicJson($commercial.'/context.json',['context'=>str_repeat('1',64)]);
Paths::atomicJson($commercial.'/snapshot.json',['protocol_version'=>1,'checked_at'=>gmdate('c',intdiv($now,1000)),
    'markets'=>[['id'=>'spot','subscription_id'=>$sub,'state'=>'active','exchange'=>'bitso','symbol'=>'XRP/USD',
        'owned_by_this_instance'=>true,'paid'=>false,'renewal_enabled'=>false,'free_fallback'=>true,
        'permissions'=>['intelligence'=>true,'paper_trading'=>true,'live_trading'=>false]]]]);
$q=new NewsQueue($dir);
$period='4h';
$next=$now+600000;
$due=static fn(NewsQueue $queue,int $at,int $regular)=>$queue->due('paper',$sub,'bitso','XRP/USD',$period,$regular,$at);
$due($q,$now,$next);
$q->due('live',$sub,'bitso','XRP/USD',$period,$next,$now);
$heartbeat=$q->heartbeat($now)['news'];
verify(array_column($heartbeat['markets'],'mode')===['paper'],'Only paper enabled initially');
$q->configure(['mode'=>'live','subscription'=>'*','value'=>'on','confirm'=>true]);
verify(count($q->heartbeat($now)['news']['markets'])===2,'Distinct capability for each enabled mode');
$q->configure(['mode'=>'live','subscription'=>'*','value'=>'off','confirm'=>true]);
$instruction=['id'=>'sample','revision'=>1,'action'=>'schedule_signal_check','mode'=>'paper','subscription_id'=>$sub,
    'exchange'=>'bitso','symbol'=>'XRP/USD','selected_period'=>$period,'execute_at_ms'=>$now,'expires_at_ms'=>$now+30000];
$delivery=static fn(array ...$instructions)=>['version'=>1,'server_ms'=>$clock(),'instructions'=>$instructions];
verify(!$q->receive($delivery(['symbol'=>'BTC/USD']+$instruction),[],$now),'Reject wrong market');
verify($q->receive($delivery($instruction,$instruction),[],$now)===1,'Duplicate schedule stored once');
$q=new NewsQueue($dir);
verify($q->heartbeat($now)['news']['acks']===['sample'],'Ack survives restart');
$q->receive($delivery(),['sample'],$now);
verify($q->heartbeat($now)['news']['acks']===[],'Confirmed durable ack retired');
verify(!$due($q,$now-1,$next) && !$due($q,$now,$now+3000),'No early check or near-slot double check');
$row=$due($q,$now,$next);
$claim=$q->claim($row,$now,false);
verify($claim!==null && !(new NewsQueue($dir))->claim($row,$now,false),'Only one worker can consume a slot');
$cancel=['id'=>'cancel','revision'=>2,'action'=>'cancel_signal_check']+$instruction;
$q->receive($delivery($cancel,['id'=>'cancel']+$instruction),[],$now);
verify(!$due($q,$now,$next),'Old schedule cannot resurrect cancelled check');
$start=Scheduler::candleBounds($period,$now)['start'];
$partial=[$start,'1','1.2','0.8','1','5'];
rejects(fn()=>NewsCheck::partial([[$start-1,...array_slice($partial,1)]],$period,$now),'Stale candles rejected');
rejects(fn()=>NewsCheck::partial([[$start,'1','0.5','0.2','0.3','3']],$period,$now),'Bad OHLC range rejected');
rejects(fn()=>NewsCheck::partial([[$start,'1','1','1','1','0.'.str_repeat('1',25)]],$period,$now),'Excess precision rejected');
putenv('NEWS_TEST_KEY=fixture');
$config=new Config(['data_dir'=>$dir,'server_url'=>'https://example.invalid','server_api_key_env'=>'NEWS_TEST_KEY']);
$bodies=[];$regular=[];
$server=new Server($config,static function ($id,$resource,$body) use (&$bodies,&$regular,$sub,$model,$period,$clock):array {
    $at=$clock();
    $signal=['action'=>'hold','period'=>$period,'id'=>'00000000-0000-4000-8000-000000000003','model_id'=>$model,'reason'=>'supported',
        'evidence_status'=>'supported','confidence'=>0.7,'is_current_model'=>true,'is_fresh'=>true,'decision_at_ms'=>$body['observed_at_ms']??$at,
        'recorded_at_ms'=>$at,'expires_at_ms'=>$at+60000];
    if ($resource==='replay/infer') { $regular[]=$at; return compact('signal'); }
    if ($resource!=='signal-check' || $id!==$sub) { throw new RuntimeException('Unexpected request.'); }
    $bodies[]=$body;
    if (count($bodies)===1) { throw new ServerRequestFailed(503); }
    return ['api_version'=>1,'news_check_id'=>$body['instruction_id'],'market'=>['subscription_id'=>$id,'active'=>true,
        'exchange'=>['class'=>'bitso'],'symbol'=>'XRP/USD','period'=>$period,'signal'=>$signal]];
});
$result=NewsCheck::request($server,$q,$claim,'paper',$sub,'bitso','XRP/USD',$period,[$partial],$now,$clock,$next,$model);
verify($bodies[0]===$bodies[1] && count($bodies)===2 && $result['signal']['action']==='hold','Bounded identical retry respects HOLD');
verify(!isset($bodies[0]['action']) && !isset($bodies[0]['balances']) && count($bodies[0])===8,'Only request identity, scope and OHLCV sent');
$settings=Settings::validate(['account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD',
    'balances'=>['USD'=>'10000','XRP'=>'0'],'opening_lots'=>[],'submission_delay_ms'=>0,'cancellation_delay_ms'=>0,'stale_ms'=>30000,
    'markets'=>['XRP/USD'=>['tick_size'=>'0.00001','amount_step'=>'0.000001','minimum_amount'=>'0.03','minimum_cost'=>'0.5',
        'maker_fee'=>'0.003','taker_fee'=>'0.0036','risk_factor'=>'0.3','period_ms'=>14400000,'evaluation_ms'=>3600000,
        'intelligence'=>['subscription'=>$sub,'period'=>$period,'model_id'=>$model,'warmup'=>500]]]]);
$events=[['type'=>'book','time_ms'=>$now,'symbol'=>'XRP/USD','bids'=>[['1','100']],'asks'=>[['1.01','100']]]];
foreach (['scheduled','news','control'] as $i=>$trigger) {
    $events[]=['type'=>'evaluate','time_ms'=>$now+1000*$i,'symbol'=>'XRP/USD','lifecycle'=>'m6.1c','action'=>'hold',
        'expires_at_ms'=>$now+60000,'next_evaluation_ms'=>$next,'intelligence'=>['trigger'=>$trigger,'signal'=>$result['signal']]];
}
$report=NewsComparison::run($settings,$events,'fixed');
verify($report['checks']===['scheduled'=>1,'news'=>2,'control'=>2] && $report['arms']['news']['live_orders_submitted']===0,
    'Isolated paper runs with matched extra frequency');
rejects(fn()=>NewsComparison::run($settings,array_slice($events,0,3),'fixed'),'Reject unmatched controls');
$q->receive($delivery(['id'=>'extra','execute_at_ms'=>$now+10000]+$instruction),[],$now);
$store=new Store($dir.'/paper');
$store->create('news',$settings);
$feed=new class($clock,$partial) {
    public function __construct(private Closure $clock,private array $partial) {}
    public function market(string $s):array { return ['spot'=>true]; }
    public function book(string $s):array { return ['timestamp'=>($this->clock)(),'transport'=>'rest',
        'bids'=>[['1','100']],'asks'=>[['1.01','100']]]; }
    public function trades(string $s,?int $since):array { return []; }
    public function candles(string $s,string $p,int $limit):array {
        return [[$this->partial[0]-14400000,'1','1','1','1','1'],$this->partial];
    }
    public function close():void {}
};
Live::run($store,'news',$server,22,static function () {},static fn()=>$feed,
    clock:static fn():float=>$clock()/1000,sleep:static function (int $us) use (&$now) { $now+=intdiv($us,1000); });
$events=iterator_to_array($store->events('news'));
$decisions=array_values(array_filter($events,fn($e)=>$e['type']==='evaluate'));
verify(count($bodies)===3 && count($regular)===1 && count($decisions)===2 && $decisions[1]['intelligence']['trigger']==='news'
    && $decisions[0]['next_evaluation_ms']===$decisions[1]['next_evaluation_ms'],'One extra check preserves regular timetable');
verify(count(array_filter($events,fn($e)=>$e['type']==='candle'))===1,'Partial rows never enter closed history');
$q->receive($delivery(['id'=>'disable','expires_at_ms'=>$now+60000]+$instruction),[],$now);
$q->configure(['mode'=>'paper','subscription'=>$sub,'value'=>'off','confirm'=>true]);
verify(!$due($q,$now,$next),'Per-market disable cancels pending timer');

// Exercise the actual heartbeat handler. A snapshot with the same appendix cannot schedule work.
foreach (['appendix','legacy','failed','invalid','stale'] as $case) {
    $testDir=$dir.'/'.$case;
    $time=(int)floor(microtime(true)*1000);
    $snapshot=CommercialState::read($commercial.'/snapshot.json');
    $snapshot['checked_at']=gmdate('c');
    $instructionAt=static fn(string $id)=>['id'=>$id,'execute_at_ms'=>$time+10000,'expires_at_ms'=>$time+30000]+$instruction;
    $envelope=static fn(string $id)=>['version'=>1,'server_ms'=>$time,'instructions'=>[$instructionAt($id)]];
    $transport=new class {
        public array $response=[];
        public ?array $body=null;
        public function start(string $id,string $path,string $method,?array $body):void { $this->body=$body; }
        public function poll():array { $batch=$this->response; $this->response=[]; return $batch; }
    };
    $runtime=new Trademinator\Client\M2\CommercialRuntime(
        new Config(['data_dir'=>$testDir,'server_url'=>'https://example.invalid','server_api_key_env'=>'NEWS_TEST_KEY']),
        static function () {},$transport);
    $queue=new NewsQueue($testDir);
    $due($queue,$time,$time+600000);
    $targets=['catalog'=>[],'local'=>[]];
    $runtime->tick($targets);
    $transport->response=[['status'=>200,'body'=>json_encode(['meta'=>['news'=>$envelope('snapshot')]]+$snapshot,JSON_THROW_ON_ERROR)]];
    $runtime->tick($targets);
    if (($transport->body['news']['markets'][0]['subscription_id']??null)!==$sub) { throw new RuntimeException('Missing heartbeat'); }
    $body=['news'=>$envelope('legacy')]+$snapshot;
    if ($case!=='legacy') { $body['meta']['news']=$envelope('appendix'); }
    if ($case==='invalid') { $body['protocol_version']=0; }
    if ($case==='stale') { $body['checked_at']=gmdate('c',time()-180); }
    $transport->response=[['status'=>$case==='failed'?503:200,'body'=>json_encode($body,JSON_THROW_ON_ERROR)]];
    $runtime->tick($targets);
    $expected=in_array($case,['legacy','appendix'],true)?[$case]:[];
    verify(array_column($queue->status($time)['recent'],'id')===$expected,'Commercial heartbeat '.$case);
}
