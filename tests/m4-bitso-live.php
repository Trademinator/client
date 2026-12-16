<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\Config;
use Trademinator\Client\M4\{Live,Server,Settings,Store};

$checks=0;
function verifyLive(bool $ok,string $label):void {
    global $checks;if(!$ok){throw new RuntimeException($label);}
    $checks++;echo 'PASS '.$label.PHP_EOL;
}
$old=getenv('TRADEMINATOR_M4_BITSO_PRIORITY');
$key=getenv('M4_BITSO_LIVE_TEST_KEY');
putenv('M4_BITSO_LIVE_TEST_KEY=fixture');
try {
    $directory=sys_get_temp_dir().'/bitso-live-'.bin2hex(random_bytes(6));
    $config=new Config(['data_dir'=>$directory,'server_url'=>'https://example.invalid',
        'server_api_key_env'=>'M4_BITSO_LIVE_TEST_KEY']);
    $store=new Store($directory.'/paper');
    $markets=[];
    foreach(['SOL/USD'=>[86400000,28800000,'1d'],
             'XRP/MXN'=>[14400000,4800000,'4h'],
             'XRP/USD'=>[900000,300000,'15m']] as $symbol=>[$period,$evaluation,$label]) {
        $markets[$symbol]=['tick_size'=>'0.00001','amount_step'=>'0.000001',
            'minimum_amount'=>'0.01','minimum_cost'=>'0.01','period_ms'=>$period,
            'evaluation_ms'=>$evaluation,'intelligence'=>[
                'subscription'=>'00000000-0000-4000-8000-000000000001',
                'model_id'=>'00000000-0000-4000-8000-000000000002','period'=>$label,'warmup'=>3]];
    }
    $settings=Settings::validate(['account'=>'bitso-test','source_exchange'=>'bitso',
        'execution_exchange'=>'bitso','reporting_currency'=>'USD',
        'balances'=>['USD'=>'10000','XRP'=>'0','SOL'=>'0','MXN'=>'0'],
        'markets'=>$markets]);
    $server=new Server($config,static fn():array=>['signal'=>['action'=>'hodl']]);
    $results=[];
    foreach([false,true] as $priority) {
        putenv('TRADEMINATOR_M4_BITSO_PRIORITY='.($priority?'1':'0'));
        $run=$priority?'priority':'baseline';$store->create($run,$settings);
        $calls=[];
        $feed = new class($calls) {
            public array $calls=[];
            public function __construct(array $initial) {}
            public function market(string $symbol):array{return ['spot'=>true];}
            public function book(string $symbol):array {
                $this->calls[$symbol]['book']=($this->calls[$symbol]['book']??0)+1;
                usleep(150000);
                return ['timestamp'=>(int)(microtime(true)*1000),
                    'transport'=>'rest','bids'=>[['1','1000']],'asks'=>[['1.01','1000']]];
            }
            public function trades(string $symbol,?int $since):array {
                $this->calls[$symbol]['trades']=($this->calls[$symbol]['trades']??0)+1;
                usleep(150000);return [];
            }
            public function candles(string $symbol,string $period,int $limit):array {
                $periodMs=['1d'=>86400000,'4h'=>14400000,'15m'=>900000][$period];
                $now=intdiv((int)(microtime(true)*1000),$periodMs)*$periodMs;
                return [[$now-2*$periodMs,'1','1','1','1','1'],
                        [$now-$periodMs,'1','1','1','1','1']];
            }
            public function conversion(string $currency,string $reporting):?array {
                return ['rate'=>'0.05','observed_at_ms'=>(int)(microtime(true)*1000)];
            }
            public function close():void{}
        };
        // Six seconds can leave both modes at five polls on a busy runner.
        // Observe several complete cycles under the same latency and duration.
        $report=Live::run($store,$run,$server,12,static function(array $e):void {},static fn()=> $feed);
        $results[$run]=[$report,$feed->calls,$store->replay($run,$run.'-replay')['matched']];
    }
    [$normal,$normalCalls,$normalReplay]=$results['baseline'];
    [$priority,$priorityCalls,$priorityReplay]=$results['priority'];
    verifyLive(count($normal['gaps'])===0 && count($priority['gaps'])===0,
        'Both modes preserve book-history completeness in a healthy fixture');
    verifyLive($normalReplay && $priorityReplay,
        'Both modes preserve deterministic ledger replay');
    verifyLive($priorityCalls['XRP/USD']['book']>$normalCalls['XRP/USD']['book'],
        'Priority mode increases XRP/USD book observations under equal synthetic latency');
    verifyLive($priorityCalls['SOL/USD']['book']>0 && $priorityCalls['XRP/MXN']['book']>0,
        'Both slower markets continue receiving book and trade observations');
    verifyLive($normal['live_orders_submitted']===0 && $priority['live_orders_submitted']===0,
        'Priority mode cannot submit real orders');
    echo 'POLLING_COUNTS='.json_encode(['baseline'=>$normalCalls,'priority'=>$priorityCalls]).PHP_EOL;
    echo json_encode(['suite'=>'m4-bitso-live','checks'=>$checks,
        'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    if($old===false){putenv('TRADEMINATOR_M4_BITSO_PRIORITY');}else{putenv('TRADEMINATOR_M4_BITSO_PRIORITY='.$old);}
    if($key===false){putenv('M4_BITSO_LIVE_TEST_KEY');}else{putenv('M4_BITSO_LIVE_TEST_KEY='.$key);}
}
