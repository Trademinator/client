<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\Config;
use Trademinator\Client\M4\{Live,Server,Settings,Store};

$originalEnabled=getenv('TRADEMINATOR_M4_TIMING');
$originalInterval=getenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS');
$originalKey=getenv('M4_TIMING_TEST_KEY');
putenv('TRADEMINATOR_M4_TIMING=1');
putenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS=1000');
putenv('M4_TIMING_TEST_KEY=fixture');
$events=[];
$checks=0;
function assertLiveTiming(bool $condition,string $message):void {
    global $checks;
    if(!$condition) { throw new RuntimeException($message); }
    echo "PASS $message\n";$checks++;
}
try {
    $dir=sys_get_temp_dir().'/m4-timing-live-'.bin2hex(random_bytes(6));
    $config=new Config(['data_dir'=>$dir,'server_url'=>'https://example.invalid','server_api_key_env'=>'M4_TIMING_TEST_KEY']);
    $store=new Store($dir.'/paper');
    $settings=Settings::validate([
        'account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'reporting_currency'=>'USD','balances'=>['USD'=>'1000','XRP'=>'0'],
        'stale_ms'=>30000,
        'markets'=>['XRP/USD'=>[
            'tick_size'=>'0.00001','amount_step'=>'0.000001',
            'minimum_amount'=>'0.1','minimum_cost'=>'1',
            'period_ms'=>900000,'evaluation_ms'=>300000,
            'intelligence'=>[
                'subscription'=>'00000000-0000-4000-8000-000000000001',
                'model_id'=>'00000000-0000-4000-8000-000000000002',
                'period'=>'15m','warmup'=>3,
            ],
        ]],
    ]);
    $store->create('timed-live',$settings);
    $feed=new class {
        public function market(string $symbol):array {return ['spot'=>true];}
        public function book(string $symbol):array {
            return ['timestamp'=>(int)(microtime(true)*1000),'transport'=>'rest',
                'bids'=>[['1','100']],'asks'=>[['1.01','100']]];
        }
        public function trades(string $symbol,?int $since):array {return [];}
        public function candles(string $symbol,string $period,int $limit):array {
            $now=intdiv((int)(microtime(true)*1000),900000)*900000;
            return [[$now-1800000,'1','1','1','1','10'],
                [$now-900000,'1','1','1','1','10']];
        }
        public function close():void {}
    };
    $server=new Server($config,static fn():array=>['signal'=>['action'=>'hodl']]);
    $result=Live::run($store,'timed-live',$server,2,
        static function(array $record)use(&$events):void {$events[]=$record;},static fn()=>$feed);
    $timing=array_values(array_filter($events,static fn($e)=>$e['event']==='paper_timing'));
    assertLiveTiming(count($timing)>=1,'Live worker emits timing diagnostics with opt-in enabled');
    $metrics=[];
    foreach($timing as $event) {
        assertLiveTiming(!isset($event['context']['metrics']['__truncated__']),
            'Diagnostic event fits within the existing sanitized event limit');
        $metrics=array_merge($metrics,$event['context']['metrics']??[]);
    }
    assertLiveTiming(isset($metrics['market.XRP/USD.book_fetch_ms'],
        $metrics['market.XRP/USD.trades_fetch_ms'],
        $metrics['market.XRP/USD.candles_fetch_ms'],
        $metrics['market.XRP/USD.inference_ms'],
        $metrics['market.XRP/USD.cycle_ms'],
        $metrics['sqlite.commit_ms']),
        'Live diagnostic contains market stages, full cycle and SQLite commit');
    assertLiveTiming(($result['gaps']??[])===[] && ($result['verified']??false)===true
        && ($result['live_orders_submitted']??-1)===0,
        'Timing does not create a gap or authorize a real order');
    assertLiveTiming($store->replay('timed-live','timed-live-replay')['matched'],
        'Timed live session produces deterministic financial ledger replay');
    echo json_encode(['suite'=>'m4-timing-live','checks'=>$checks,
        'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0],
        JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    foreach(['TRADEMINATOR_M4_TIMING'=>$originalEnabled,
             'TRADEMINATOR_M4_TIMING_INTERVAL_MS'=>$originalInterval,
             'M4_TIMING_TEST_KEY'=>$originalKey] as $key=>$value) {
        if($value===false){putenv($key);}else{putenv($key.'='.$value);}
    }
}
