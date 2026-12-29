<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Paths};
use Trademinator\Client\M6\{Auth,Foundation,Operators,Settings};

$root=sys_get_temp_dir().'/m63bc-browser-'.bin2hex(random_bytes(8));mkdir($root,0700);
$old=[];foreach(['HOME','XDG_DATA_HOME','LOCALAPPDATA'] as $key){$old[$key]=getenv($key);putenv($key.'='.$root);}
$webs=[];$browser=null;$exit=null;
try {
    $password=bin2hex(random_bytes(16));$ports=[];
    for($i=1;$i<=2;$i++){
        $config=new Config(['data_dir'=>$root.'/source-'.$i,'web_ui'=>['name'=>'Source '.$i,'bind'=>'127.0.0.1']]);
        (new Paths($config))->ensure();$dir=Settings::directory($config->dataDir);
        (new Auth($dir))->provision($password,false);
        $operators=new Operators($dir);
        $scope=['accounts'=>['a1'],'exchanges'=>['kraken'],'modes'=>['live'],'symbols'=>['*']];
        foreach(['101'=>'Observer','202'=>'Accountant'] as $identity=>$role){
            $pair=$operators->begin();$operators->claim($pair['code'],(string)$identity);
            $operators->approve($pair['id'],(string)$identity,$role,['role'=>$role,'scope'=>$scope]);
            $operators->context((string)$identity,1,['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD']);
        }
        $pair=$operators->begin();$operators->claim($pair['code'],'303');
        $market=['id'=>'00000000-0000-0000-0000-000000000001','symbol'=>'BTC/USD','state'=>'running','current'=>'12.34567890123456789','period'=>'1h','at'=>(int)(microtime(true)*1000),'next'=>null,'orders'=>[],'sales'=>[],'decision'=>[]];
        $snapshot=['time'=>(int)(microtime(true)*1000),'execution'=>['writes_enabled'=>false],'paper'=>'running','warnings'=>[],
            'accounts'=>[['id'=>'a1','label'=>'Permitted '.$i,'mode'=>'live','exchange'=>'kraken','state'=>'READY','wallet'=>[['currency'=>'USD','free'=>'12.34567890123456789','used'=>'0','total'=>'12.34567890123456789']],'markets'=>[$market]],
                         ['id'=>'a2','label'=>'Forbidden '.$i,'mode'=>'live','exchange'=>'kraken','state'=>'READY','wallet'=>[['currency'=>'USD','free'=>'999999','used'=>'0','total'=>'999999']],'markets'=>[$market]]]];
        $provider=static function(string $command,array $args)use($snapshot):array {
            return match($command){
                'operations.snapshot'=>$snapshot,
                'credits'=>['balance'=>1000,'markets'=>[],'choices'=>[],'recent_activity'=>[]],
                'chart.read'=>['period'=>'1h','period_ms'=>3600000,'source'=>'Fixture','candles'=>[[1700000000000,'10','12','9','11','1']],'owner'=>true,'model_id'=>'owner-only'],
                'orders.scopes'=>['runs'=>[]],
                'orders.history'=>['orders'=>[['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD','exchange'=>'kraken','id'=>'order-1','side'=>'buy','status'=>'open','price'=>'12.34567890123456789','quantity'=>'1','filled'=>'0','remaining'=>'1','created_ms'=>1700000000000,'updated_ms'=>1700000000000,'fills'=>[],'events'=>[],'secret'=>'owner-only']],'page'=>0,'more'=>false],
                'performance.read'=>['currency'=>'USD','mode'=>'live','accounts'=>1,'period'=>['summary'=>['profit'=>'0.1234567890123456789','balance'=>'12.34567890123456789']],'warnings'=>['shortened']],
                'reviews.account'=>['account'=>'a1','state'=>'READY','items'=>[],'page'=>0,'total'=>0],
                default=>[],
            };
        };
        $web=new Foundation($config,static fn()=>['state'=>'running','mode'=>'local_core','trading_enabled'=>false,'uptime_seconds'=>1],commercialCommand:$provider);
        $web->start();$webs[]=$web;$ports[]=$web->overview()['instance']['port'];
    }
    $browser=proc_open(['node',__DIR__.'/webui/operators.mjs'],[['pipe','r'],STDOUT,STDERR],$pipes,null,['HOME'=>$old['HOME']]+getenv());
    if(!is_resource($browser))throw new RuntimeException('Cannot start browser tests');
    fwrite($pipes[0],json_encode(compact('password','ports'),JSON_THROW_ON_ERROR));fclose($pipes[0]);
    $until=microtime(true)+180;
    while(microtime(true)<$until){
        foreach($webs as $web)$web->poll();
        $state=proc_get_status($browser);
        if(!$state['running']){$exit=$state['exitcode'];proc_close($browser);$browser=null;break;}
        usleep(1000);
    }
    if($exit!==0)throw new RuntimeException('M6.3B/C browser acceptance failed: '.var_export($exit,true));
    echo "PASS M6.3B/C browser acceptance; two isolated instances, no exchange transports\n";
}finally{
    if(is_resource($browser)){proc_terminate($browser);proc_close($browser);}
    foreach($webs as $web)$web->close();
    foreach($old as $key=>$value)putenv($value===false?$key:$key.'='.$value);
    Backup::removeTree($root);
}
