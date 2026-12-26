<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M4\{ServerRequestFailed,Settings,Store,Worker};
if (($argv[1]??'')==='worker') {
    $feed=new class {
        public function market(string $s):array{return ['spot'=>true];}
        public function book(string $s):array{return ['timestamp'=>(int)(microtime(true)*1000),'transport'=>'fixture','bids'=>[['1','100']],'asks'=>[['1.01','100']]];}
        public function trades(string $s,?int $since):array{return [];}
        public function candles(string $s,string $p,int $n):array{$at=intdiv((int)(microtime(true)*1000),900000)*900000;return [[$at-900000,'1','1','1','1','10']];}
        public function close():void{}
    };
    $calls=0;
    exit(Worker::run($argv[2],static fn()=>$feed,static function()use(&$calls):array {
        if(++$calls===1){throw new ServerRequestFailed(409,0,'stale_model');}
        return ['signal'=>['action'=>'hodl']];
    }));
}
$dir=sys_get_temp_dir().'/m4-inference-status-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
putenv('M4_STATUS_KEY=fixture');
$settings=Settings::validate(['account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso',
    'reporting_currency'=>'USD','balances'=>['USD'=>'1000','XRP'=>'0'],
    'markets'=>['XRP/USD'=>['tick_size'=>'0.00001','amount_step'=>'0.000001','minimum_amount'=>'0.1','minimum_cost'=>'1',
        'period_ms'=>900000,'evaluation_ms'=>300000,'intelligence'=>['subscription'=>'00000000-0000-4000-8000-000000000001',
            'model_id'=>'00000000-0000-4000-8000-000000000002','period'=>'15m']]]]);
(new Store($dir.'/paper'))->create('status-fixture',$settings);
$config=new Config(['data_dir'=>$dir,'server_url'=>'https://example.invalid','server_api_key_env'=>'M4_STATUS_KEY',
    'paper_trading'=>['enabled'=>true,'run_id'=>'status-fixture',...$settings]]);
$runtime=$dir.'/runtime';mkdir($runtime,0700);Paths::atomicJson($runtime.'/config.json',$config->toArray());touch($runtime.'/lease');
$proc=proc_open([PHP_BINARY,__FILE__,'worker',$runtime.'/config.json'],[0=>['pipe','r'],1=>['file',$dir.'/out.log','w'],2=>['file',$dir.'/err.log','w']],$pipes);
if(!is_resource($proc)){throw new RuntimeException('Cannot start isolated worker');}fclose($pipes[0]);
$seen=$retained=$cleared=false;$deadline=microtime(true)+18;
try {
    while(microtime(true)<$deadline) {
        touch($runtime.'/lease');if(!is_file($runtime.'/sample')){touch($runtime.'/sample');}
        $view=is_file($runtime.'/operations.json')?json_decode(file_get_contents($runtime.'/operations.json'),true):null;
        $status=is_file($runtime.'/status.json')?json_decode(file_get_contents($runtime.'/status.json'),true):null;
        $market=$view['markets'][0]??[];$error=$market['inference_error']??null;
        if(($error['reason']??null)==='stale_model' && ($error['http_status']??null)===409 && ($market['sampled_at_ms']??0)>0){$seen=true;}
        if($seen && $error && ($status['markets']['XRP/USD']['event']??null)==='paper_market_event'){$retained=true;}
        if($retained && array_key_exists('inference_error',$market) && $error===null && ($market['decision']['action']??null)==='hodl'){$cleared=true;break;}
        if(!proc_get_status($proc)['running']){break;}usleep(20000);
    }
} finally {
    @unlink($runtime.'/lease');
    $end=microtime(true)+5;while(proc_get_status($proc)['running'] && microtime(true)<$end){usleep(20000);}
    if(proc_get_status($proc)['running']){proc_terminate($proc);}proc_close($proc);putenv('M4_STATUS_KEY');
}
foreach(['inference diagnostic reaches operations'=>$seen,'feed updates retain unresolved diagnostic'=>$retained,'successful inference clears diagnostic'=>$cleared] as $name=>$ok){
    if(!$ok){throw new RuntimeException($name.'; '.file_get_contents($dir.'/err.log'));}echo 'PASS '.$name.PHP_EOL;
}
echo json_encode(['suite'=>'m4-inference-status','status'=>'passed','checks'=>3,'network_requests'=>0,'exchange_orders_submitted'=>0]).PHP_EOL;
