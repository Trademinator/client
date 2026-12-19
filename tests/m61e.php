<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M5\{BackupPricing,Calibration,Competition,ForecastMonitor,ReplayTape,TwoOrder};
use Trademinator\Client\M4\Decimal as D;

$checks=0;
function calibrated(bool $ok,string $name):void {
    global $checks;
    if (!$ok) { throw new RuntimeException($name); }
    ++$checks;
    echo "PASS $name\n";
}

function fitHistory(array $rows,string $side='buy',?ReplayTape $tape=null):?array {
    $trial=new Calibration();
    foreach ($trial->walk($rows,$side,2,$tape) as $when) {}
    return $trial->result();
}

$rows=$events=[];
$rules=['tick_size'=>'0.01','amount_step'=>'1','minimum_amount'=>'1','minimum_cost'=>'1',
    'maker_fee'=>'0.001','taker_fee'=>'0.002','stale_ms'=>60000];
for ($i=0;$i<60;$i++) {
    $time=$i*60000;
    $rows[]=[$time,'100','102','98','100','12'];
    $events[]=['type'=>'book','symbol'=>'BTC/USD','time_ms'=>$time,
        'bids'=>[['99','0.2'],['98','0.25'],['90','2']],'asks'=>[['101','0.1'],['102','1'],['110','2']]];
    $events[]=['type'=>'trade','symbol'=>'BTC/USD','time_ms'=>$time+30000,'source_time_ms'=>$time+30000,
        'side'=>'sell','price'=>'98','quantity'=>'1'];
}
$tape=new ReplayTape($rules,$events);
$window=$tape->window(120000,240000,true);
calibrated(count($window['trades'])===2,'Replay uses only observed prints inside the forecast window');
$partial=$window;$partial['trades']=array_slice($partial['trades'],0,1);
$loss=ReplayTape::loss($partial,98,100,98,2);
calibrated(abs($loss-(0.55*0.098+0.45*4)/2)<1e-8,'Queue depth, partial fill, maker fees and missed quantity are charged once');
calibrated(ReplayTape::loss($window,98,100,98,2)<$loss,'Further liquidity can finish the fill');
calibrated(ReplayTape::loss($window,97,100,98,2)===2.0,'Unreachable price receives no fill');
calibrated(ReplayTape::loss($window,89,100,98,2)===null,'Missing book depth is insufficient evidence');
$improved=$window;$improved['book']['asks']=[['97.5','1']];
calibrated(abs(ReplayTape::loss($improved,98,100,97.5,2)-0.0975)<1e-8,'Visible crossing liquidity earns price improvement at taker fees');
$gap=new ReplayTape($rules,[...$events,['type'=>'gap','time_ms'=>210000,'from_ms'=>190000]]);
calibrated($gap->window(120000,240000,true)===null,'No execution claims across a capture gap');
calibrated($tape->window(120000,240000,false)===null,'Sell replay cannot use sell aggressors as buyers');
$execution=fitHistory($rows,'buy',$tape);
calibrated($execution['objective']==='execution' && $execution['replays']>=8,'Execution evidence preferred on shared opportunities');
$ordinary=fitHistory($rows);
calibrated($ordinary['objective']==='asymmetric' && $ordinary['validation_samples']>=2,'Candle-only scoring uses asymmetric error with chronological holdout');
calibrated(count($ordinary['winner']['reference'])===$ordinary['samples'],'One normalized reference per resolved forecast');
$missing=$rows;unset($missing[10]);
calibrated(!Calibration::contiguous(array_values($missing)),'Gapped training data rejected');
calibrated(fitHistory(array_slice($rows,0,23))===null,'Small samples cannot publish a new winner');
$trend=$rows;
foreach ($trend as $i=>&$row) {
    $p=200-$i;
    $row=[$i*60000,(string)$p,(string)($p+1),(string)($p-1),(string)$p,'1'];
}
unset($row);
$fit=fitHistory($trend);
calibrated(Calibration::valid($fit['winner']) && $fit['winner']['method']==='linear_regression','A reliable directional fit can beat the historical baseline');
$other=$trend;$other[59][3]='1';
$trial=new Calibration();$trial->walk($other,'buy',2)->current();
$control=new Calibration();$control->walk($trend,'buy',2)->current();
$probe=new ReflectionProperty(Calibration::class,'scores');
calibrated($probe->getValue($trial)===$probe->getValue($control),'Future data cannot alter an earlier trial');
calibrated(!Calibration::valid(['atr_multiple'=>'1000']+$fit['winner']),'Out-of-grid coefficients rejected');
$forecast=BackupPricing::forecast('buy','141',$trend,60000,120000,'2','1','0.01',[],[],$fit['winner']);
calibrated(D::cmp($forecast['cap'],'1')<=0 && D::cmp($forecast['projection'],'140')>=0,'Server volatility boundary survives optimization');
calibrated(!TwoOrder::relevant('102','100','1','10','0.125') && TwoOrder::relevant('102','100','1','10'),'Backup retention coefficient stays independent of Main');
calibrated(TwoOrder::nextReview(0,60000,'100','95','1','1','0.5')===60000,'Review tuning cannot override movement away from limit');

$short=BackupPricing::forecast('buy','100',array_slice($rows,-16),60000,1800000,'2','3','0.01',[],[],$fit['winner']);
calibrated(($short['method']??null)==='open_extreme','Insufficient history after a gap preserves the one-bar fallback');
$dir=sys_get_temp_dir().'/m61e-'.bin2hex(random_bytes(10));mkdir($dir,0700);
try {
    $scope='bitso|BTC/USD|60000';
    $path=$dir.'/backup-'.hash('sha256',$scope.'|buy|2');
    $cache=['winner'=>['reference'=>array_fill(0,8,0.01)],'at'=>time()-7200,'cpu'=>1,'epoch'=>'one'];
    for ($i=0;$i<4;$i++) {
        $bars=array_slice($rows,0,16+$i*2);
        calibrated(!ForecastMonitor::update($path,$bars,'buy',2,$cache,['price'=>96,'scale'=>2]),'Unresolved forecasts cannot trigger early competition');
    }
    calibrated(ForecastMonitor::update($path,array_slice($rows,0,24),'buy',2,$cache,[]),'Last forecast resolves without another submission');
    $stats=json_decode(file_get_contents($path.'.errors'),true);
    calibrated(count($stats['errors'])===4 && $stats['errors'][0]==1,'Monitoring uses absolute error over ATR independently of training penalty');
    calibrated(!ForecastMonitor::update($path,$rows,'buy',2,['cpu'=>10000]+$cache,[]),'High CPU cost extends cooldown');
    calibrated(!ForecastMonitor::update($path,$rows,'buy',2,['epoch'=>'two']+$cache,[]),'A new competition requires fresh predictions');
    Competition::enqueue($dir,$scope,array_slice($trend,0,20),'buy',2);
    calibrated(!is_file($path.'.job'),'Short initial history collected without premature scoring');
    Competition::enqueue($dir,$scope,array_slice($trend,15,20),'buy',2);
    calibrated(is_file($path.'.job'),'Overlapping pages build a contiguous local history');
    Competition::profile($dir,'100');
    $worker=new Competition($dir);
    $until=microtime(true)+5;
    while (is_file($path.'.job') && microtime(true)<$until) { $worker->tick();usleep(5000); }
    $winner=Competition::enqueue($dir,$scope,$trend,'buy',2);
    calibrated(Calibration::valid($winner) && !isset($winner['reference']),'Only bounded winner coefficients reach the pricing path');
    calibrated(Competition::enqueue($dir,$scope,$trend,'sell',2)===null,'Direction-specific winner isolation');
    Competition::enqueue($dir,$scope,$trend,'buy',2,['price'=>121,'scale'=>1,'epoch'=>'previous']);
    $observed=json_decode(file_get_contents($path.'.errors'),true);
    calibrated(empty($observed['pending']),'A delayed projection cannot contaminate its successor');
    $saved=json_decode(file_get_contents($path.'.winner'),true);
    $saved['at']=time()-604801;
    file_put_contents($path.'.winner',json_encode($saved));
    calibrated(Competition::enqueue($dir,$scope,$trend,'buy',2)===$winner && is_file($path.'.job'),'Weekly refresh keeps the previous winner available');
    $old=['method'=>'extreme','atr_multiple'=>'1.00000000','reference'=>[1,2,3]];
    file_put_contents($path.'.winner',json_encode(['winner'=>$old,'at'=>time()]));
    $legacy=Competition::enqueue($dir,$scope,$trend,'buy',2);
    calibrated($legacy['method']==='extreme' && !isset($legacy['reference'],$legacy['epoch']),'A usable legacy method remains active without mixing error scales');
    mkdir($dir.'/paper');
    $db=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $db->exec('CREATE TABLE runs(id TEXT,config TEXT,resolved_config TEXT);CREATE TABLE events(run_id TEXT,sequence INTEGER,payload TEXT)');
    $db->prepare('INSERT INTO runs VALUES (?,?,NULL)')->execute(['offline',json_encode(['source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'markets'=>['BTC/USD'=>$rules],'stale_ms'=>60000])]);
    $insert=$db->prepare('INSERT INTO events VALUES (?,?,?)');
    foreach ($events as $i=>$event) { $insert->execute(['offline',$i,json_encode($event)]); }
    unset($insert,$db);
    calibrated(ReplayTape::load($dir,$scope,0)?->window(120000,240000,true)!==null,'Committed paper market observations are readable offline');
    calibrated(ReplayTape::load($dir,'kraken|BTC/USD|60000',0)===null,'Never mix venue histories');
} finally {
    foreach (glob($dir.'/paper/*')?:[] as $file) { unlink($file); }
    if (is_dir($dir.'/paper')) { rmdir($dir.'/paper'); }
    foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
    rmdir($dir);
}
echo json_encode(['suite'=>'m61e','checks'=>$checks,'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0])."\n";
