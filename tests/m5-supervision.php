<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Control,Daemon,Database,Ledger,Paths};
use Trademinator\Client\M2\Markets;
use Trademinator\Client\M3\FinancialLease;
use Trademinator\Client\M5\{Authorization,CcxtExchange,Comptability,ExchangePort,Execution,Journal,Qualification,Runtime,WorkerLease};

// Subprocess fixture, never a production qualification provider or venue.
if (($argv[1]??null)==='--child') {
    $file=$argv[2];$dir=dirname($file);$job=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    $lease=new WorkerLease($dir.'/lease.json',$job,hash_file('sha256',$file));
    $publish=static function(string $state,string $reason)use($dir,$job):void {
        Paths::atomicStatusJson($dir.'/status.json',['version'=>'m5-worker-status-v1','job_id'=>$job['job_id'],
            'generation'=>$job['generation'],'operation'=>$job['operation'],'state'=>$state,'reason'=>$reason,
            'updated_at_ms'=>(int)floor(microtime(true)*1000),'private_fixture'=>'must_not_reach_parent']);
    };
    $publish($job['operation']==='recover'?'recovering':'evaluating','evaluating_slot');
    $until=microtime(true)+10;
    while ($lease->active() && microtime(true)<$until) {
        if (is_file($dir.'/release')) {
            if ($job['operation']==='recover') {
                $config=Config::load($dir.'/config.json');$journal=new Journal($config->dataDir.'/live');
                $row=$journal->state($job['market']);
                $journal->locked($job['market'],fn()=>$journal->mark($job['market'],(int)$row['slot'],'uncertain',$row['exchange_ids'],(int)floor(microtime(true)*1000)));
                $publish('failed','worker_failed');exit(1);
            }
            $publish('completed','hold');exit(0);
        }
        usleep(10000);
    }
    $publish('revoked','supervisor_lease_removed');exit(0);
}
// Exercise IPC with a deliberately blocked isolated worker, using the actual Daemon loop.
if (($argv[1]??null)==='--daemon-fixture') {
    $config=Config::load($argv[2]);$db=new Database($config->dataDir.'/client.sqlite');
    $market=(new Markets($db))->all()[0];$scope=Journal::market($market);
    $runtime=new Runtime($config,$db,static function():void{},[PHP_BINARY,__FILE__,'--child'],null,
        new Qualification([$scope+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]));
    $dispatched=false;
    $daemon=new Daemon($config,static function()use($runtime,$market,&$dispatched):void {
        $runtime->tick();
        if(!$dispatched){$dispatched=true;$now=(int)floor(microtime(true)*1000);
            $runtime->dispatch(['market'=>$market,'subscription'=>['subscription_id'=>$market['subscription_id'],
                'exchange'=>$market['exchange'],'symbol'=>$market['symbol'],'period'=>'1m','is_active'=>true],
                'period'=>'1m','slot'=>['at_ms'=>$now,'deadline_ms'=>$now+15000],'next_evaluation_ms'=>$now+30000]);}
    },static fn():array=>['live_execution'=>$runtime->status()],static fn(Config $candidate)=>$runtime->reconfigure($candidate));
    $daemon->setStopHandler(fn()=>$runtime->stop());$daemon->setShutdownHandler(fn()=>$runtime->close());
    exit($daemon->run(20));
}
$checks=0;
function supervisionCheck(bool $ok,string $message):void {
    global $checks;if (!$ok) { throw new RuntimeException($message); }++$checks;echo 'PASS '.$message.PHP_EOL;
}
function supervisionRejects(callable $work,string $message):void {
    try {$work();}catch(Throwable){supervisionCheck(true,$message);return;}supervisionCheck(false,$message);
}
function supervisionWait(callable $condition,?Runtime $runtime=null):void {
    $until=microtime(true)+4;
    do { $runtime?->tick();if ($condition()) { return; }usleep(20000); }while(microtime(true)<$until);
    throw new RuntimeException('Timed out waiting for offline supervisor fixture.');
}
function supervisionJob(string $dir):string {
    $files=glob($dir.'/runtime/execution-*/job.json')?:[];
    if(count($files)!==1){throw new RuntimeException('Expected one private job.');}return dirname($files[0]);
}
final class SupervisionRecoveryVenue implements ExchangePort {
    public int $reads=0,$writes=0;
    public function rules(array $market):array {++$this->reads;throw new RuntimeException('Recovery cannot plan.');}
    public function openOrders(array $market):array {++$this->reads;return [];}
    public function order(array $market,string $id):array {++$this->reads;throw new RuntimeException('No fixture orders.');}
    public function balances(array $market):array {++$this->reads;return [];}
    public function cancel(array $market,string $id):void {++$this->writes;throw new RuntimeException('No fixture orders.');}
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array {++$this->writes;throw new RuntimeException('Recovery cannot submit.');}
}
final class SupervisionCancelVenue {
    public int $cancelled=0;public ?Closure $read=null;
    public function __construct(public string $id){}
    public function load_markets():array {if($this->id!=='ndax'){$this->read?->__invoke();}return [];}
    public function load_accounts():array {$this->read?->__invoke();return [];}
    public function cancel_order(string $id,string $symbol):array {++$this->cancelled;return [];}
}
// Leave room for ipc-data/runtime/control.sock under the macOS temporary directory.
$root=sys_get_temp_dir().'/m5-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
$runtime=$process=null;
try {
    $data=$root.'/data';Backup::ensureDirectory($data);
    $db=new Database($data.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('bitso','Offline supervision');
    $subscription=['subscription_id'=>'00000000-0000-4000-8000-000000000015','exchange'=>'bitso','symbol'=>'XRP/USD','period'=>'1m','is_active'=>true];
    $market=(new Markets($db))->activate($account,$subscription,59);$scope=Journal::market($market);$id=$market['id'];
    $values=['data_dir'=>$data,'server_url'=>'','tick_ms'=>100,'exchange'=>['accounts'=>[]],'paper_trading'=>['enabled'=>false]];
    $policy=['enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>[$scope]];
    $enabled=new Config($values+['live_execution'=>$policy]);$disabled=new Config($values);
    supervisionCheck(!$disabled->liveExecution['enabled'],'existing configuration disables execution');
    supervisionRejects(fn()=>new Config($values+['live_execution'=>['enabled'=>true,'controlled_live'=>true]]),'configuration cannot supply controlled-live qualification');
    supervisionRejects(fn()=>new Config($values+['live_execution'=>['enabled'=>true,'scopes'=>[$scope]]]),'authorization requires exact acknowledgement');
    $qualification=new Qualification([$scope+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);
    $log=static function():void{};$command=[PHP_BINARY,__FILE__,'--child'];
    $runtime=new Runtime($enabled,$db,$log,$command);
    $now=(int)floor(microtime(true)*1000);
    $context=['market'=>$market,'subscription'=>$subscription,'period'=>'1m','slot'=>['at_ms'=>$now-10,'deadline_ms'=>$now+30000],'next_evaluation_ms'=>$now+20000,'generation'=>1];
    $runtime->tick();$runtime->dispatch($context);
    supervisionCheck($runtime->status()['state']==='unqualified'&&!$runtime->hasWorker()&&!is_dir($data.'/live'),'default supervisor cannot spawn an unqualified worker');
    $runtime->close();
    $abandoned=$data.'/runtime/execution-'.str_repeat('a',32);Backup::ensureDirectory($abandoned);file_put_contents($abandoned.'/lease.json','old');
    $runtime=new Runtime($enabled,$db,$log,$command,null,$qualification);
    supervisionCheck(!file_exists($abandoned.'/lease.json'),'daemon restart revokes abandoned job permission');rmdir($abandoned);
    $lease=FinancialLease::acquire($db);try{supervisionCheck(!$runtime->ready($context)&&!$runtime->hasWorker(),'busy whole-ledger ownership defers before claiming');
        supervisionCheck($runtime->deferFinancialStart(),'waiting M5 slot prevents another M3 capture from overtaking the current owner');}finally{$lease->close();}
    $runtime->tick();
    supervisionCheck(!$runtime->deferFinancialStart(),'handoff preference expires with the next supervisor turn');
    supervisionCheck($runtime->ready($context),'released financial ownership admits a current dispatch');
    $started=microtime(true);$runtime->dispatch($context);
    supervisionCheck(microtime(true)-$started<1&&$runtime->hasWorker(),'launch returns promptly while the worker is blocked');
    $dir=supervisionJob($data);
    supervisionWait(fn()=>($runtime->status()['last_worker']['state']??null)==='evaluating',$runtime);
    $job=json_decode(file_get_contents($dir.'/job.json'),true);
    supervisionCheck($job['dispatch_deadline_ms']===$context['slot']['deadline_ms']&&$job['next_evaluation_ms']===$context['next_evaluation_ms'],'claim deadline and actual next evaluation remain distinct even with overlap');
    supervisionCheck(!$runtime->ready($context)&&$runtime->pending($market),'one child prevents duplicate dispatch and premature settlement');
    supervisionCheck(!str_contains(json_encode($runtime->status()),'must_not_reach_parent'),'supervisor accepts only safe status fields');
    $runtime->invalidate($id);supervisionCheck(!file_exists($dir.'/lease.json'),'catalog or schedule invalidation immediately removes write permission');
    supervisionWait(fn()=>!$runtime->hasWorker(),$runtime);
    $runtime->dispatch($context);supervisionCheck(!$runtime->hasWorker(),'revoked slot is never relaunched');
    $now=(int)floor(microtime(true)*1000);$context['slot']=['at_ms'=>$now,'deadline_ms'=>$now+10000];$context['next_evaluation_ms']=$now+20000;
    $runtime->dispatch($context);$dir=supervisionJob($data);
    $runtime->reconfigure($disabled);supervisionCheck(!file_exists($dir.'/lease.json')&&!$runtime->owns($market),'reload revokes old child before applying new policy');
    supervisionWait(fn()=>!$runtime->hasWorker(),$runtime);$runtime->close();
    // An unresolved journal keeps STOPPING even across disable/restart. Recovery does not use M2 intelligence.
    $journal=new Journal($data.'/live');$journal->locked($scope,fn()=>$journal->mark($scope,$now-100,'uncertain',[],$now));
    $runtime=new Runtime($disabled,$db,$log,$command,null,$qualification);
    $markets=new Markets($db,fn($m)=>$runtime->pending($m));
    supervisionCheck($markets->stop($id)['state']==='STOPPING','disabled supervisor retains uncertain STOPPING market');
    $runtime->tick();supervisionCheck(!$runtime->hasWorker(),'disabled scope cannot cancel or recover');
    $runtime->reconfigure($enabled);$runtime->tick();$dir=supervisionJob($data);
    $job=json_decode(file_get_contents($dir.'/job.json'),true);
    supervisionCheck($job['operation']==='recover'&&$job['subscription']===null&&$job['period']===null&&$runtime->status()['state']==='recovering','authorized STOPPING uncertainty dispatches recovery without intelligence');
    touch($dir.'/release');supervisionWait(fn()=>!$runtime->hasWorker(),$runtime);
    $runtime->tick();supervisionCheck(!$runtime->hasWorker()&&$runtime->pending($market),'failed recovery is not an automatic cancellation retry');
    $journal->locked($scope,fn()=>$journal->mark($scope,$now-100,'complete',[],$now));$markets->settleStopping();
    supervisionCheck($markets->get($id)['state']==='STOPPED','terminal recovery evidence permits STOPPING settlement');
    // Normal accepted orders remain resting; do not issue recovery cancellations.
    $market=$markets->activate($account,$subscription,59);
    $journal->locked($scope,fn()=>$journal->mark($scope,$now,'awaiting_evaluation',['offline-resting'],$now));
    supervisionCheck($markets->stop($id)['state']==='STOPPING','accepted but not yet ingested order also prevents settlement');
    $runtime->tick();supervisionCheck(!$runtime->hasWorker(),'normal awaiting-evaluation phase is not uncertain recovery');
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$id,'exchange_order_id'=>'offline-resting',
        'side'=>'BUY','order_type'=>'LIMIT','status'=>'cancelled','quantity'=>'1','price'=>'1']);
    $markets->settleStopping();supervisionCheck($markets->get($id)['state']==='STOPPING','terminal order without fresh wallet reconciliation cannot settle');
    $ledger->reconcileAccount($account,[]);$markets->settleStopping();
    supervisionCheck($markets->get($id)['state']==='STOPPED','fresh wallet and terminal order permit normal deactivation');
    $runtime->close();$runtime=null;
    // Exercise actual Comptability recovery-only mode without a network or fake financial operations.
    $recoveryDb=new Database(':memory:');$recoveryLedger=new Ledger($recoveryDb);
    $recoveryAccount=$recoveryLedger->createAccount('fixture','Offline recovery');
    $recoveryMarket=$recoveryLedger->registerMarket($recoveryAccount,'XRP/USD','XRP','USD');
    $recoveryDb->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$recoveryMarket]);
    $m=['account_id'=>$recoveryAccount,'exchange'=>'fixture','symbol'=>'XRP/USD'];
    $snapshot=static fn(string $account,array $context):array=>['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,
        'since_ms'=>$context['since_ms'],'orders'=>[],'trades'=>[],'operations'=>[],'markets'=>[],'prices'=>[],'balances'=>[]];
    $accountSettings=['account_id'=>$recoveryAccount,'history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]];
    $bridge=new Comptability($recoveryDb,$accountSettings,$snapshot);
    supervisionRejects(fn()=>$bridge->withOwnership($m,static fn()=>null),'ordinary Comptability refuses STOPPING evaluation');$bridge->close();
    $bridge=new Comptability($recoveryDb,$accountSettings,$snapshot,recoveryOnly:true);
    $recoveryJournal=new Journal($root.'/recovery');$recoveryJournal->locked($m,fn()=>$recoveryJournal->mark($m,$now-100,'uncertain',[],$now-100));
    $venue=new SupervisionRecoveryVenue();$exec=new Execution($recoveryJournal,$venue,$bridge,
        new Authorization(array_replace($policy,['scopes'=>[$m]])),new Qualification([$m+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]),static fn():int=>$now);
    supervisionCheck($exec->recover($m)['status']==='recovered'&&$recoveryLedger->accountState($recoveryAccount)['reconciled'],
        'STOPPING uncertainty reconciles through real shared M3 accounting');
    $reads=$venue->reads;supervisionRejects(fn()=>$exec->evaluate($m,$now,$now+10000,static fn()=>[],static fn()=>[]),'recovery-only accounting cannot evaluate new orders');
    supervisionCheck($venue->reads===$reads&&$venue->writes===0,'recovery-only restriction precedes venue access');$bridge->close();
    foreach(['cryptocom','ndax'] as $exchange) {
        $m=array_replace($scope,['exchange'=>$exchange]);$auth=new Authorization(array_replace($policy,['scopes'=>[$m]]));
        $q=new Qualification([$m+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);$allowed=true;
        $guard=static function()use(&$allowed):void {if(!$allowed){throw new RuntimeException('Revoked fixture');}};
        $venue=new SupervisionCancelVenue($exchange);$adapter=new CcxtExchange($venue,$m,$auth,$q,lifecycle:$guard);
        $adapter->cancel($m,'offline-existing-order');$venue->read=static function()use(&$allowed):void{$allowed=false;};
        supervisionRejects(fn()=>$adapter->cancel($m,'offline-existing-order'),$exchange.' cancellation metadata read rechecks lifecycle');
        supervisionCheck($venue->cancelled===1,$exchange.' revoked cancellation never reaches the venue');
    }
    // Run a real local control endpoint while a fixture child is blocked on its lease.
    $ipcData=$root.'/ipc-data';Backup::ensureDirectory($ipcData);$ipcDb=new Database($ipcData.'/client.sqlite');
    $ipcAccount=(new Ledger($ipcDb))->createAccount('bitso','IPC fixture');$ipcMarket=(new Markets($ipcDb))->activate($ipcAccount,$subscription);
    unset($ipcDb);$ipcValues=array_replace($values,['data_dir'=>$ipcData]);
    $ipcPolicy=array_replace($policy,['scopes'=>[Journal::market($ipcMarket)]]);$ipcFile=$root.'/ipc.json';
    Paths::atomicJson($ipcFile,$ipcValues+['live_execution'=>$ipcPolicy]);$ipcConfig=Config::load($ipcFile);
    $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
    $process=proc_open([PHP_BINARY,__FILE__,'--daemon-fixture',$ipcFile],
        [0=>['file',$null,'r'],1=>['file',$root.'/ipc.log','a'],2=>['file',$root.'/ipc.log','a']],$pipes);
    supervisionWait(function()use($ipcConfig):bool{try{$s=Control::request($ipcConfig,'status');return ($s['ledger']['live_execution']['last_worker']['state']??null)==='evaluating';}catch(Throwable){return false;}});
    $dir=supervisionJob($ipcData);$start=microtime(true);$state=Control::request($ipcConfig,'status');
    supervisionCheck(microtime(true)-$start<1&&$state['ledger']['live_execution']['worker_count']===1,'real IPC remains responsive during a blocked worker');
    Paths::atomicJson($ipcFile,$ipcValues);$start=microtime(true);Control::request($ipcConfig,'reload');
    supervisionCheck(microtime(true)-$start<2&&!file_exists($dir.'/lease.json'),'real IPC reload returns after revoking the blocked worker');
    Control::request($ipcConfig,'stop');supervisionWait(fn()=>!proc_get_status($process)['running']);proc_close($process);$process=null;
    supervisionCheck(!is_dir($dir),'real IPC shutdown reaps the old worker and private job');
    // Actual CLI with no Server URL and no exchange credentials/network transport.
    $configFile=$root.'/config.json';$cliData=$root.'/cli';$values['data_dir']=$cliData;
    Paths::atomicJson($configFile,$values);$config=Config::load($configFile);
    $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
    $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','run','--config='.$configFile,'--seconds=30'],
        [0=>['file',$null,'r'],1=>['file',$root.'/daemon.log','a'],2=>['file',$root.'/daemon.log','a']],$pipes);
    $status=null;
    supervisionWait(function()use($config,&$status):bool {try{$status=Control::request($config,'status');return ($status['state']??null)==='running';}catch(Throwable){return false;}});
    supervisionCheck($status['ledger']['live_execution']['state']==='disabled'&&!$status['trading_enabled'],'actual Client IPC reports disabled live execution');
    Paths::atomicJson($configFile,$values+['live_execution'=>$policy]);$start=microtime(true);$reload=Control::request($config,'reload');
    supervisionCheck($reload['config_generation']===2&&microtime(true)-$start<2,'actual Client reload remains responsive');
    supervisionWait(function()use($config,&$status):bool{$status=Control::request($config,'status');return $status['ledger']['live_execution']['state']==='unqualified';});
    supervisionCheck(!$status['ledger']['live_order_execution']&&$status['ledger']['live_execution']['worker_count']===0&&!file_exists($cliData.'/live/live-orders.sqlite'),'enabled configuration still cannot qualify or start execution');
    Control::request($config,'stop');supervisionWait(fn()=>!proc_get_status($process)['running']);proc_close($process);$process=null;
    $status=json_decode(file_get_contents((new Paths($config))->statusFile),true);
    supervisionCheck($status['state']==='stopped'&&!$status['trading_enabled'],'actual Client stops cleanly with execution disabled');
    echo json_encode(['suite'=>'m5-supervision','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $runtime?->close();
    if(is_resource($process)){if(proc_get_status($process)['running']){proc_terminate($process,9);}proc_close($process);}
    unset($journal,$runtime,$markets,$db,$ledger);
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry){if($entry->isDir()){@rmdir($entry->getPathname());}else{@unlink($entry->getPathname());}}@rmdir($root);
}
