<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{LiveFeed,WorkerFailure};
if (($argv[1]??'')==='--fatal') {
    $status=['run_id'=>'fixture'];
    $guard=new WorkerFailure($argv[3],$status);
    if ($argv[2]==='finished') { $guard->finish(); }
    if ($argv[2]==='oom') {
        ini_set('memory_limit','32M');$chunks=[];
        while(true) { $chunks[]=str_repeat('x',1048576); }
    }
    trigger_error('CANARY_SECRET_FATAL_PAYLOAD',E_USER_ERROR);
    exit(1);
}
function verifyFeed(bool $ok,string $name):void { if(!$ok){throw new RuntimeException($name);}echo 'PASS '.$name.PHP_EOL; }
$rest=new class {
    public string $id='binance';public int $precisionMode=\ccxt\TICK_SIZE;
    public array $fees=['trading'=>['maker'=>'0.001','taker'=>'0.001','percentage'=>true,'feeSide'=>'get']];
    public int $loads=0;public bool $fail=false;
    public array $markets=[],$markets_by_id=[],$symbols=[],$ids=[];
    public array $currencies=[],$currencies_by_id=[],$baseCurrencies=[],$quoteCurrencies=[],$codes=[],$options=[];
    public array $value=['symbol'=>'BTC/USDT','spot'=>true,'active'=>true,
        'precision'=>['price'=>'0.01','amount'=>'0.001'],
        'limits'=>['amount'=>['min'=>'0.001'],'cost'=>['min'=>'1']]];
    public function load_markets(bool $reload):void { verifyFeed($reload,'Refresh requests fresh metadata');++$this->loads;if($this->fail){throw new RuntimeException('refresh failed');} $this->markets=['BTC/USDT'=>$this->value];$this->markets_by_id=['BTCUSDT'=>[$this->value]];$this->symbols=['BTC/USDT'];$this->ids=['BTCUSDT']; }
    public function market(string $symbol):array {return $this->value;}
};
$ws=new class {public int $shares=0;public array $value=[];public function set_markets_from_exchange(object $r):void {++$this->shares;$this->value=$r->value;}};
$f=(new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
foreach(['rest'=>$rest,'ws'=>$ws] as $k=>$v){(new ReflectionProperty($f,$k))->setValue($f,$v);}
$age=new ReflectionProperty($f,'rulesLoadedAt');
$recorded=$f->rules('BTC/USDT');
verifyFeed($rest->loads===1 && $ws->shares===1,'Refresh shares the successful REST catalogue');
$f->rules('BTC/USDT');verifyFeed($rest->loads===1,'Fresh rules retain the existing 60-second cache');
$age->setValue($f,(int)floor(microtime(true)*1000)-60001);
$rest->value['precision']['price']='0.1';
try{$f->assertPaperRules('BTC/USDT',$recorded);throw new LogicException('accepted changed precision');}
catch(RuntimeException $e){verifyFeed(str_contains($e->getMessage(),'precision changed'),'Fresh precision change blocks evaluation');}
verifyFeed($ws->value['precision']['price']==='0.1','WebSocket receives refreshed metadata');
$age->setValue($f,0);$rest->fail=true;$shares=$ws->shares;
try{$f->rules('BTC/USDT');throw new LogicException('accepted failed refresh');}
catch(RuntimeException $e){verifyFeed($e->getMessage()==='refresh failed','Failed refresh propagates without stale authorization');}
verifyFeed($age->getValue($f)===0 && $ws->shares===$shares,'Failed refresh advances neither deadline nor shared metadata');
$rest->fail=false;$rest->value['active']=false;
try{$f->rules('BTC/USDT');throw new LogicException('accepted inactive market');}
catch(RuntimeException $e){verifyFeed(str_contains($e->getMessage(),'spot pair unavailable'),'Fresh inactive market blocks evaluation');}
$dir=sys_get_temp_dir().'/feed-memory-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try {
 foreach(['oom','fatal','finished'] as $mode){
    $path=$dir.'/'.$mode.'.json';
    $p=proc_open([PHP_BINARY,__FILE__,'--fatal',$mode,$path],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);
    verifyFeed($exit!==0,'Fatal fixture exits unsuccessfully: '.$mode);
    if($mode==='finished'){verifyFeed(!file_exists($path),'Completed worker cannot overwrite status at later shutdown');continue;}
    $json=file_get_contents($path);$r=json_decode($json,true,64,JSON_THROW_ON_ERROR);
    verifyFeed($r['state']==='failed' && $r['run_id']==='fixture' && !str_contains($json,'CANARY_'),'Fatal status is bounded and excludes raw payloads: '.$mode);
    verifyFeed($r['failure']['kind']===($mode==='oom'?'memory_exhausted':'fatal'),'Fatal status identifies cause: '.$mode);
    if($mode==='oom'){verifyFeed($r['failure']['limit_bytes']===33554432 && str_contains($r['error'],'memory limit'),'Actual exhaustion reports the limit and actionable message');}
 }
} finally {foreach(glob($dir.'/*') as $p){unlink($p);}rmdir($dir);}

// Exercise the installed Pro promise cache offline, including a retained socket after fallback.
$pro=new \Trademinator\Client\M4\BinancePro();
$rest->value['active']=true;
(new ReflectionProperty($f,'ws'))->setValue($f,$pro);
foreach (['0.1','0.01','0.001'] as $tick) {
    $rest->value['precision']['price']=$tick;
    $age->setValue($f,0);
    $f->rules('BTC/USDT');
    $resolved=\React\Async\await($pro->load_markets());
    verifyFeed($resolved===$rest->markets && $pro->markets_by_id===$rest->markets_by_id,
        'Resolved Pro catalogue follows current REST precision '.$tick);
}
$f->close();
verifyFeed($pro->marketsLoading===null && !$pro->markets && !$pro->markets_by_id && $rest->markets!==[],
    'Closed Pro releases both catalogue indexes and promise without clearing REST');
