<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{Timing,Store,Settings};

$checks = 0;
function assertTiming(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    $checks++;
    echo 'PASS '.$label.PHP_EOL;
}
$old = getenv('TRADEMINATOR_M4_TIMING');
$oldInterval = getenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS');
putenv('TRADEMINATOR_M4_TIMING=1');
putenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS=1000');
$log = [];
try {
    Timing::record('test.zero_ms',0.0);
    Timing::record('test.zero_ms',8.5);
    Timing::record('test.long_ms',31000);
    Timing::record('bad metric name',33);
    Timing::flush(static function($level,$name,$data)use(&$log):void { $log[]=[$level,$name,$data]; },true);
    assertTiming(count($log)===1 && $log[0][1]==='paper_timing','Opt-in diagnostic emits a single bounded summary');
    $metrics=$log[0][2]['metrics'];
    assertTiming(($metrics['test.zero_ms']['count']??null)===2
       && $metrics['test.zero_ms']['mean_ms']===4.25
       && $metrics['test.zero_ms']['max_ms']===8.5,'Metric counters summarize mean and maximum accurately');
    assertTiming(($metrics['test.long_ms']['bucket_counts'][8]??null)===1
       && !isset($metrics['bad metric name']),'Histogram handles long delays and rejects invalid labels');
    $log=[];
    Timing::flush(static function($level,$name,$data)use(&$log):void { $log[]=[$level,$name,$data]; },true);
    assertTiming($log===[],'Flushing removes emitted metrics');
    Timing::record('test.emit_failure_ms',1.0);
    Timing::flush(static function():void { throw new RuntimeException('diagnostic writer unavailable'); },true);
    $log=[];
    Timing::flush(static function($level,$name,$data)use(&$log):void { $log[]=[$level,$name,$data]; },true);
    assertTiming(isset($log[0][2]['metrics']['test.emit_failure_ms']),
        'Diagnostic write failure cannot interrupt trading and preserves unsent counters');
    $dir=sys_get_temp_dir().'/m4-timing-'.bin2hex(random_bytes(6));
    $store=new Store($dir);
    $settings=Settings::validate([
        'account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'reporting_currency'=>'USD','balances'=>['USD'=>'1000','XRP'=>'0'],
        'markets'=>['XRP/USD'=>[
            'tick_size'=>'0.00001','amount_step'=>'0.000001',
            'minimum_amount'=>'0.1','minimum_cost'=>'1',
            'period_ms'=>900000,'evaluation_ms'=>300000,
        ]],
    ]);
    $store->create('timing-fixture',$settings);
    $before=$store->run('timing-fixture')['state'];
    $store->apply('timing-fixture',[
        'id'=>'book1','type'=>'book','time_ms'=>1795519556090,
        'observed_at_ms'=>1795519556090,'symbol'=>'XRP/USD',
        'bids'=>[['1','100']],'asks'=>[['1.01','100']],
    ]);
    $after=$store->run('timing-fixture')['state'];
    assertTiming($after['sequence']===$before['sequence']+1,'Timing preserves financial ledger progression');
    $log=[];
    Timing::flush(static function($level,$name,$data)use(&$log):void { $log[]=[$level,$name,$data]; },true);
    $metrics=$log[0][2]['metrics']??[];
    assertTiming(isset($metrics['sqlite.writer_lock_wait_ms'],$metrics['sqlite.writer_lock_held_ms'],
       $metrics['sqlite.commit_ms'],$metrics['sqlite.read_state_ms']),'SQLite wait, held, commit and reads are instrumented');
    assertTiming($store->replay('timing-fixture','timing-replay')['matched'],'Financial ledger remains deterministic');
    putenv('TRADEMINATOR_M4_TIMING=0');
    Timing::record('disabled.should_not_emit',1000);
    $log=[];
    Timing::flush(static function($level,$name,$data)use(&$log):void { $log[]=[$level,$name,$data]; },true);
    assertTiming($log===[],'Disabled diagnostics do not emit events');
    echo json_encode(['suite'=>'m4-timing','checks'=>$checks,'status'=>'passed',
       'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    if($old===false) { putenv('TRADEMINATOR_M4_TIMING'); } else {putenv('TRADEMINATOR_M4_TIMING='.$old);}
    if($oldInterval===false) { putenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS'); } else {putenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS='.$oldInterval);}
}
