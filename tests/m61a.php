<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{Decimal as D, TwoOrderEngine as Engine, Settings};
use Trademinator\Client\M5\{TwoOrder, BackupPricing, BackupSession};

function verify(bool $pass,string $name):void {
    if (!$pass) { throw new RuntimeException($name); }
    echo "PASS $name\n";
}
$b=TwoOrder::budget('800','200',1,'0.30');
verify(D::cmp($b['ordinary'],'100')===0,'Retained Main counted exactly once');
verify(D::cmp(TwoOrder::budget('700','300',1,'0.30')['ordinary'],'0')===0,'Combined ceiling');
verify(D::cmp(TwoOrder::spend(['remaining'=>'5','ordinary'=>'5'],'15','10','1'),'10')===0,'Dedust only to minimum');
verify(TwoOrder::relevant('101','100','1') && !TwoOrder::relevant('102','100','1'),'Inclusive retention boundary');
verify(TwoOrder::nextReview(0,60000,'100','95','1','1')===60000,'Movement away from Backup');
$prices=[];
$result=BackupPricing::select('sell','10','0.01',['projection'=>'10.40','clusters'=>[],'cap'=>'0.4'],0.72,
    fn()=>true,function($p)use(&$prices) {
        $prices[]=$p;
        return ['action'=>'sell','confidence'=>[0.65,0.72,0.71,0.76][count($prices)-1],'comparable'=>true];
    },fn()=>true);
verify($prices===['10.4','10.3','10.22','10.16'] && $result==='10.16','Sequential one-price inference and strict confidence');
$c=BackupPricing::partial([0,'10','11','9','10','1000'],'8',600000,750000);
verify($c[3]==='8' && D::cmp($c[5],'1250')===0,'Observed extremes and fractional volume');
$signal=['confidence'=>0.6,'model_id'=>'model','backup_context'=>['context_id'=>'history','supported'=>true,
    'server_atr'=>'10','local_atr'=>'10','period_ms'=>500,'candles'=>[[500,'100','103','95','100','5']],
    'observed'=>[0,'100','103','95','100','10'],'elapsed_ms'=>1000]];
$session=new BackupSession(fn($body)=>['context_id'=>'history','model_id'=>'model','projected_at_ms'=>1500,
    'comparable'=>true,'action'=>'buy','price'=>$body['candle'][4],'confidence'=>0.7]);
$config=Settings::validate(['account'=>'test','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD',
    'balances'=>['USD'=>'1000','BTC'=>'0'],'submission_delay_ms'=>0,'cancellation_delay_ms'=>100,'stale_ms'=>10000,
    'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1',
        'maker_fee'=>'0.01','taker_fee'=>'0.02','risk_factor'=>'0.30','period_ms'=>3000,'evaluation_ms'=>1000]]]);
$book=['symbol'=>'BTC/USD','type'=>'book','time_ms'=>1000,'bids'=>[['98','0']],'asks'=>[['100','1']]];
$buy=['type'=>'evaluate','time_ms'=>1000,'symbol'=>'BTC/USD','action'=>'buy','q3bar'=>'2','expires_at_ms'=>3000,'next_evaluation_ms'=>2000,'intelligence'=>['signal'=>$signal]];
$sim=new Engine($config,null,$session);
$sim->apply($book);$sim->apply($buy);
verify(count($sim->state['orders'])===2 && D::cmp($sim->free('USD'),'700')>=0,'Fee-inclusive pair cap after partial fill');
$buy['intelligence']['signal']['backup_answers']=$session->trace['requests'];
$copy=new Engine($config);$copy->apply($book);$copy->apply($buy);
verify($copy->state===$sim->state,'Captured evidence replays without transport');
$copy->apply(['type'=>'evaluate','time_ms'=>1100,'symbol'=>'BTC/USD','action'=>'hold']);
verify($copy->state['orders']['order-1']['status']==='open' && count($copy->state['orders'])===2,'HOLD retains partial without replenishment');
$copy->apply(['type'=>'evaluate','time_ms'=>1200,'symbol'=>'BTC/USD','action'=>'abstain']);
$copy->apply(['type'=>'clock','time_ms'=>1300]);
verify(!array_filter($copy->state['orders'],Engine::open(...)),'Abstention cancels both roles');
$buy['intelligence']['signal']['backup_answers'][0]['model_id']='other';
$copy=new Engine($config);$copy->apply($book);$copy->apply($buy);
verify(count($copy->state['orders'])===1,'Incomparable evidence preserves only Main');
$buy['intelligence']['signal']['backup_answers'][0]['model_id']='model';
$copy->apply($buy);
verify(count($copy->state['orders'])===2 && $copy->state['orders']['order-2']['parent']==='order-1',
    'An actionable review can add a qualified Backup without replacing the retained Main');
$sale=\Trademinator\Client\M6\MarketDetail::sales([['symbol'=>'BTC/USD','order_id'=>'103','side'=>'sell','quantity'=>'80',
    'price'=>'1.50','realized_profit'=>'19','allocations'=>[['lot_id'=>'A','quantity'=>'50','cost'=>'65'],['lot_id'=>'B','quantity'=>'30','cost'=>'36']]]],[],'BTC/USD');
verify(bccomp($sale['sales'][0]['percent'],'18.81',2)===0 && D::cmp($sale['profit'],'19')===0,'Unequal BUY lots use total matched basis');
verify(array_values(\Trademinator\Client\M5\ShortHistory::periods(['5m','15m','4h','1m'],14400000,4800000))===['1m','15m','5m'],'Smallest and two distinct shorter periods');
$config['opening_lots']=[['symbol'=>'BTC/USD','quantity'=>'1','unit_cost'=>'70'],['symbol'=>'BTC/USD','quantity'=>'1','unit_cost'=>'110']];
$config['balances']['BTC']='2';
$sell=new Engine($config);
$sell->apply($book);
$sell->apply(['type'=>'evaluate','time_ms'=>1000,'symbol'=>'BTC/USD','action'=>'sell']);
verify(!$sell->state['orders'],'Unprofitable newest lot blocks older profitable inventory');
$book['bids']=[['120','1']];$book['asks']=[['121','1']];$book['time_ms']=2000;
$sell->apply($book);
$sell->apply(['type'=>'evaluate','time_ms'=>2000,'symbol'=>'BTC/USD','action'=>'sell']);
verify($sell->state['fills'][0]['allocations'][0]['lot_id']==='opening-1','Profit capacity and paper fill consume newest lot first');
$reviewPath=sys_get_temp_dir().'/weekly-'.bin2hex(random_bytes(8)).'.json';
$start=strtotime('2026-12-17 12:00:00')*1000;
try {
    $review=new \Trademinator\Client\M3\WeeklyReview($reviewPath,$start);
    $due=$review->deadline();
    verify(date('D H:i',intdiv($due,1000))==='Sat 23:00','First review at local Saturday 23:00');
    $later=new \Trademinator\Client\M3\WeeklyReview($reviewPath,$due+86400000);
    verify($later->deadline()===$due,'Overdue review survives restart');
    $later->success($due+86400000,5000);
    verify($later->deadline()>$due && $later->deadline()<=$due+8*86400000,'Success advances by at most seven days');
} finally { if (is_file($reviewPath)) { unlink($reviewPath); } }
$history=[];
for ($i=0;$i<80;$i++) {
    $v=200-$i;
    $history[]=[$i*1000,(string)$v,(string)($v+1),(string)($v-1),(string)$v,'3'];
}
$forecast=BackupPricing::forecast('buy','121',$history,1000,3000,'4','6','0.01',[]);
verify($forecast['method']==='linear_regression' && D::cmp($forecast['projection'],'121')<0,'Cold-start directional regression');
$original=iterator_to_array(\Trademinator\Client\M5\ExcursionFit::validate($history,'buy',3));
$history[79][3]='1';
$changed=iterator_to_array(\Trademinator\Client\M5\ExcursionFit::validate($history,'buy',3));
verify(count($original)>8 && $original[0]===$changed[0] && count($original[0])>=10,'Walk-forward fits do not see later windows');
$dir=sys_get_temp_dir().'/competition-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
    $class=\Trademinator\Client\M5\Competition::class;
    $activity=[];
    for ($i=0;$i<12;$i++) { $activity[]=[$i*900000,'100','102','98','100',(string)($i+1)]; }
    verify(!$class::quiet($activity),'Busy windows defer routine calibration');
    $activity[11][5]='0';
    verify($class::quiet($activity),'Low relative volume selects a quiet calibration window');
    verify($class::profile($dir)===5 && $class::profile($dir,'15')===15,'CPU profile is local to the instance');
    touch($dir.'/client.sqlite.financial.lock');
    $class::enqueue($dir,'bitso|BTC/USD',$history,'buy',3);
    $guard=fopen($dir.'/weekly-review.lock','c+b');
    flock($guard,LOCK_SH);
    $probe=new $class($dir);
    $probe->tick();
    verify((new ReflectionProperty($class,'job'))->getValue($probe)===null,'Weekly history download excludes calibration');
    fclose($guard);
    $worker=new $class($dir);
    for ($i=0;$i<100 && glob($dir.'/*.job');$i++) { $worker->tick();usleep(10000); }
    $winner=$class::enqueue($dir,'bitso|BTC/USD',$history,'buy',3);
    verify(isset($winner['method'],$winner['atr_multiple']) && (!isset($winner['length']) || isset($winner['percentile'])),'Cooperative validation publishes a cached winner');
} finally { foreach(glob($dir.'/*') as $path) { unlink($path); }rmdir($dir); }
function paperWeek(array $config):array {
    $day=86400000;$interval=intdiv($day,3);
    $config['markets']['BTC/USD']['period_ms']=$day;
    $config['markets']['BTC/USD']['evaluation_ms']=$interval;
    $config['opening_lots']=[];$config['balances']['BTC']='0';
    $engine=new Engine($config);
    $t=$day;$events=[];
    for ($i=0;$i<21;$i++) {
        $next=TwoOrder::nextMain($t,$interval);
        if ($i%3===0) { $engine->apply(['type'=>'candle','symbol'=>'BTC/USD','time_ms'=>$t,'ohlcv'=>[$t-$day,'100','120','90','105','20']]); }
        $side=['buy','hold','sell'][$i%3];
        $engine->apply(['type'=>'book','symbol'=>'BTC/USD','time_ms'=>$t,
            'bids'=>[[$side==='sell'?'119':'98','10']],'asks'=>[[$side==='sell'?'120':'100','10']]]);
        $engine->apply(['type'=>'evaluate','time_ms'=>$t,'symbol'=>'BTC/USD','action'=>$side,
            'q3bar'=>'1','expires_at_ms'=>$next,'next_evaluation_ms'=>$next]);
        $events[]=$engine->state['balances'];
        $t=$next;
    }
    return [$engine->state,$events];
}
[$week,$balances]=paperWeek($config);
verify(count($week['decisions'])===21 && count($week['fills'])===14 && D::cmp($week['balances']['BTC'],'0')===0,'Seven simulated days, three UTC checks per daily candle and seven round trips');
verify([$week,$balances]===paperWeek($config),'Seven simulated days replay identically');

$schedule=new \Trademinator\Client\M2\Scheduler();
$schedule->configure('pair','1m',3,65000);
$schedule->review('pair',70000);
verify($schedule->claim('pair',70000)['at_ms']===70000 && $schedule->status('pair',70000)['next_check_at_ms']===80000,
    'Backup review leaves the UTC Main schedule intact');
$schedule->review('pair',76500,true);
verify($schedule->claim('pair',76500)['at_ms']===76500 && !$schedule->claim('pair',80000),'Manual evaluation supersedes a nearby scheduled slot');
$schedule->review('pair',78000,true);
verify(!$schedule->claim('pair',79000),'Manual double click cannot place another order');

$bars=new class {
    public array $timeframes=['1m'=>'1m'];
    public string $volume='10';
    public function fetch_ohlcv($symbol,$period,$from,$limit):array {
        $candles=[];
        for ($i=0;$i<=50;$i++) { $candles[]=[$i*60000,'100','102','98','101',$this->volume]; }
        return $candles;
    }
};
$source=new \Trademinator\Client\M5\ShortHistory($bars);
$enriched=$source->enrich(['backup_context'=>['supported'=>true,'closed_at_ms'=>3000000]],'BTC/USD',60000,3020000,3040000);
$ctx=$enriched['backup_context'];
verify(count($ctx['candles'])===50 && $ctx['elapsed_ms']===20000 && D::cmp($ctx['local_atr'],'4')===0,
    'One-minute markets use completed bars for ATR and keep partial volume separate');

$bars->volume='20';
$later=$source->enrich(['backup_context'=>['supported'=>true,'closed_at_ms'=>3000000]],'BTC/USD',60000,3030000,3040000);
verify(D::cmp($later['backup_context']['observed'][5],'20')===0,'A later observation refreshes partial volume within the candle');
$weeklyPath=sys_get_temp_dir().'/week-'.bin2hex(random_bytes(8));
try {
    $start=strtotime('2026-12-12 23:00:00')*1000;
    $weekly=new \Trademinator\Client\M3\WeeklyReview($weeklyPath,$start);
    for ($j=0;$j<=672;$j++) {
        $level=$j===100 || $j===101?0:1;
        $weekly->observe($start+$j*900000,array_fill(0,6,$level));
    }
    $weekly->success($start+604800000+1200000,1200000);
    verify(in_array($weekly->deadline(),[$start+604800000+90000000,$start+604800000+90900000],true),
        'Weekly optimization selects a contiguous quiet window with duration margin');
} finally { @unlink($weeklyPath); }
