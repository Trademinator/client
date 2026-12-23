<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Database,Ledger,Paths};
use Trademinator\Client\M2\Markets;
use Trademinator\Client\M3\FinancialLease;
use Trademinator\Client\M5\{AccountingPort,ExchangePort,Journal,Qualification,Worker,WorkerLease};
$checks=0;
function workerCheck(bool $value,string $name):void {
 global $checks;if(!$value){throw new RuntimeException('FAIL '.$name);}++$checks;echo 'PASS '.$name.PHP_EOL;
}
/** Local fixture without CCXT, credentials or network transport. */
final class WorkerVenue implements ExchangePort {
 public array $log=[],$orders=[],$submissions=[],$cancellations=[];
 public ?Closure $hook=null;public bool $loseAcknowledgement=false;
 public array $wallet=['USD'=>['free'=>'100','used'=>'0','total'=>'100'],'XRP'=>['free'=>'10','used'=>'0','total'=>'10']];
 public function event(string $event):void {$this->log[]=$event;($this->hook??static function():void{})($event);}
 public function rules(array $m):array {$this->event('rules');return ['tick_size'=>'0.01','amount_step'=>'0.1','minimum_amount'=>'0.1','minimum_cost'=>'10','highest_fee'=>'0.02','fee_asset'=>'quote','buy_gtd'=>false];}
 public function openOrders(array $m):array {$this->event('open');return array_keys(array_filter($this->orders,static fn(array $r):bool=>$r['symbol']===$m['symbol']&&in_array($r['status'],['open','partially_filled'],true)));}
 public function order(array $m,string $id):array {$this->event('order:'.$id);return $this->orders[$id];}
 public function cancel(array $m,string $id):void {$this->event('cancel:'.$id);$this->cancellations[]=$id;$this->orders[$id]['status']='cancelled';}
 public function balances(array $m):array {$this->event('wallet');return $this->wallet;}
 public function submit(array $m,array $order,?Closure $guard=null):array {
  $this->event('submit_read:'.$order['role']);if($guard===null){throw new RuntimeException('Missing final guard.');}$guard();
  $id='offline-exchange-'.(count($this->submissions)+1);$this->event('submit:'.$order['role']);$this->submissions[]=$order;
  $this->orders[$id]=['id'=>$id,'symbol'=>$m['symbol'],'side'=>strtoupper($order['side']),'type'=>'LIMIT','status'=>'open','amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
  if($this->loseAcknowledgement){throw new RuntimeException('private-secret-sentinel lost acknowledgement '.$id);}return ['id'=>$id];
 }
 public function manual(string $id):void {$this->orders[$id]=['id'=>$id,'symbol'=>'XRP/USD','side'=>'BUY','type'=>'LIMIT','status'=>'open','amount'=>'2','filled'=>'0','price'=>'2'];}
}
final class WorkerAccounting implements AccountingPort {
 public function __construct(private readonly Database $db,private readonly WorkerVenue $venue,private readonly Closure $clock){}
 public function withOwnership(array $m,callable $work):mixed {$lease=FinancialLease::acquire($this->db);try{return $work();}finally{$lease->close();}}
 public function reconcile(array $m,array $ids,int $after):array {$this->venue->event('comptability');return ['reconciled'=>true,'at_ms'=>($this->clock)(),'balances'=>$this->venue->wallet];}
 public function invalidate(array $m):void {$this->venue->event('invalidate');}
 public function assertCurrent(array $m):void {}
 public function sellCapacity(array $m,string $p,array $r,string $profit,string $reserved):string {return '0';}
}
/** Each scenario owns a fresh synthetic ledger and supervisor directory. */
final class WorkerFixture {
 public Database $db;public WorkerVenue $venue;public array $market,$job,$config;
 public string $directory,$jobFile,$data;public int $now=1000000,$factoryCalls=0,$consultCalls=0,$strategyCalls=0;
 public string $action='buy';public Closure $clock,$factory,$qualified;
 public function __construct(string $root,bool $enabled=true) {
  $this->directory=$root.'/job-'.bin2hex(random_bytes(6));$this->data=$this->directory.'/data';Backup::ensureDirectory($this->data);
  $this->db=new Database($this->data.'/client.sqlite');$ledger=new Ledger($this->db);$account=$ledger->createAccount('bitso','offline-worker');
  $id=$ledger->registerMarket($account,'XRP/USD','XRP','USD');$subscription='00000000-0000-4000-8000-000000000015';
  $this->db->pdo()->prepare("UPDATE markets SET state='ACTIVE',subscription_id=? WHERE id=?")->execute([$subscription,$id]);
  $this->market=(new Markets($this->db))->get($id);
  $this->config=(new Config(['data_dir'=>$this->data,'live_execution'=>$enabled?['enabled'=>true,
   'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>[Journal::market($this->market)]]:[]]))->toArray();
  Paths::atomicJson($this->directory.'/config.json',$this->config);
  $this->job=['version'=>Worker::JOB_VERSION,'job_id'=>bin2hex(random_bytes(32)),'generation'=>bin2hex(random_bytes(32)),
   'operation'=>'evaluate','market'=>$this->market,'subscription'=>['subscription_id'=>$subscription,'exchange'=>'bitso','symbol'=>'XRP/USD',
    'period'=>'1m','is_active'=>true],'period'=>'1m','slot_ms'=>$this->now,'dispatch_deadline_ms'=>$this->now+5000,
   'next_evaluation_ms'=>$this->now+60000,'config_sha256'=>hash_file('sha256',$this->directory.'/config.json')];
  $this->jobFile=$this->directory.'/job.json';$this->writeJob();$this->clock=fn():int=>$this->now;$this->venue=new WorkerVenue();
  $this->qualified=static fn(array $m):Qualification=>new Qualification([$m+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);
  $this->factory=function(Config $config,Database $db):array {
   ++$this->factoryCalls;return ['exchange'=>$this->venue,'accounting'=>new WorkerAccounting($db,$this->venue,$this->clock),
    'consult'=>function():array {++$this->consultCalls;$this->venue->event('server');return ['eligible'=>true,'action'=>$this->action,'expires_at_ms'=>$this->now+60000];},
    'strategy'=>function():array {++$this->strategyCalls;$this->venue->event('strategy');$c=['risk_factor'=>'0.5','quote_markets'=>1,'liquidity_cap'=>'100','minimum_profit'=>'0'];
     return ['main'=>['price'=>'2.009','liquidity_cap'=>'15']+$c,'backup'=>['price'=>'1.999']+$c];}];
  };
 }
 public function writeJob():void {
  Paths::atomicJson($this->jobFile,$this->job);Paths::atomicStatusJson($this->directory.'/lease.json',[
   'job_id'=>$this->job['job_id'],'generation'=>$this->job['generation'],'job_sha256'=>hash_file('sha256',$this->jobFile),'heartbeat_ms'=>$this->now]);
 }
 public function run(bool $qualified=true):array {
  $exit=Worker::run($this->jobFile,$this->factory,$qualified?$this->qualified:null,$this->clock);
  return ['exit'=>$exit]+json_decode(file_get_contents($this->directory.'/status.json'),true,32,JSON_THROW_ON_ERROR);
 }
 public function journal():Journal {return new Journal($this->data.'/live');}
 public function revokeOn(string $target,?Closure $change=null):void {
  $this->venue->hook=function(string $event)use($target,$change):void {
   if($event!==$target){return;}$this->venue->hook=null;if($change!==null){$change();}else{unlink($this->directory.'/lease.json');}
  };
 }
}
$root=sys_get_temp_dir().'/tm-m5-worker-'.bin2hex(random_bytes(8));Backup::ensureDirectory($root);
try {
 $f=new WorkerFixture($root);
 $f->run();
 $f->venue->manual('untouched-manual');
 $eid='01932123-4321-7000-8123-000000000001';
 \Trademinator\Client\M2\Emergency::receive($f->data,403,['meta'=>['http_status'=>403,'instance_id'=>\Trademinator\Client\M2\CommercialState::instance($f->data),
  'revision'=>2,'instructions'=>[['id'=>$eid,'action'=>'CANCEL_MANAGED_ORDERS','reason'=>'PAYMENT_DISPUTE_OPENED']]]]);
 $f->job['operation']='recover';$f->job['subscription']=null;$f->job['period']=null;$f->job['emergency_id']=$eid;
 $f->writeJob();$result=$f->run();
 workerCheck($result['state']==='recovered' && count($f->venue->submissions)===2 && $f->venue->cancellations===['offline-exchange-1','offline-exchange-2']
  && $f->venue->orders['untouched-manual']['status']==='open','dispute worker cancels both managed orders and preserves manual spot orders');
 workerCheck(isset(\Trademinator\Client\M2\Emergency::read($f->data)['done'][$eid][$f->market['id']]),'verified cancellation survives a worker restart');
 $f=new WorkerFixture($root);
 $block=\Trademinator\Client\M3\WeeklyReview::path($f->data,$f->market['account_id']).'.blocks';
 Paths::atomicJson($block,['XRP/USD']);
 $result=$f->run();
 workerCheck($result['reason']==='weekly_reconciliation_required' && $f->factoryCalls===0,'Weekly block prevents evaluation before venue access');
 $f=new WorkerFixture($root);
 $block=\Trademinator\Client\M3\WeeklyReview::path($f->data,$f->market['account_id']).'.blocks';
 Paths::atomicJson($block,['BTC/USD']);
 $f->revokeOn('submit_read:backup',static fn()=>Paths::atomicJson($block,['XRP/USD']));
 $result=$f->run();
 workerCheck($result['reason']==='weekly_reconciliation_required' && array_column($f->venue->submissions,'role')===['main'],
    'Unrelated weekly block permits Main, then a new discrepancy stops Backup at final write guard');
 $f=new WorkerFixture($root,false);$result=$f->run();
 workerCheck($result['state']==='blocked'&&$result['reason']==='authorization_required'&&$f->factoryCalls===0,'disabled worker never constructs venue or accounting');
 $f=new WorkerFixture($root);$result=$f->run(false);
 workerCheck($result['reason']==='qualification_required'&&$f->factoryCalls===0&&!is_dir($f->data.'/live'),'configured scopes cannot bootstrap production qualification');
 $f=new WorkerFixture($root);$f->now+=5000;$result=$f->run();
 workerCheck($result['reason']==='dispatch_window_expired'&&$f->factoryCalls===0,'expired dispatch window never starts blocking execution work');
 $f=new WorkerFixture($root);$f->job['subscription']['symbol']='BTC/USD';$f->writeJob();$result=$f->run();
 workerCheck($result['state']==='failed'&&$f->factoryCalls===0,'mismatched subscription cannot redirect a worker');
 $f=new WorkerFixture($root);$leasePath=$f->directory.'/lease.json';
 $lease=new WorkerLease($leasePath,$f->job,hash_file('sha256',$f->jobFile),$f->clock);
 workerCheck($lease->active(),'bound supervisor heartbeat permits its own job');
 unlink($leasePath);workerCheck(!$lease->active(),'removed supervisor lease stops the child');
 $f->writeJob();workerCheck(!$lease->active(),'recreating a removed lease cannot revive the same child');
 $f=new WorkerFixture($root);$f->now+=WorkerLease::TIMEOUT_MS;$result=$f->run();
 workerCheck($result['reason']==='supervisor_heartbeat_expired'&&$f->factoryCalls===0,'missing supervisor heartbeat blocks at the timeout boundary');
 $f=new WorkerFixture($root);$lease=json_decode(file_get_contents($f->directory.'/lease.json'),true);
 $lease['generation']=str_repeat('a',64);Paths::atomicStatusJson($f->directory.'/lease.json',$lease);$result=$f->run();
 workerCheck($result['reason']==='supervisor_generation_changed'&&$f->factoryCalls===0,'new supervisor generation cannot authorize an old job');
 $f=new WorkerFixture($root);$lease=json_decode(file_get_contents($f->directory.'/lease.json'),true);
 $lease['job_sha256']=str_repeat('b',64);Paths::atomicStatusJson($f->directory.'/lease.json',$lease);$result=$f->run();
 workerCheck($result['reason']==='supervisor_job_changed'&&$f->factoryCalls===0,'lease binds exact immutable job bytes');
 $f=new WorkerFixture($root);$f->venue->manual('manual-before-slot');$result=$f->run();
 workerCheck($result['state']==='completed'&&$result['reason']==='submitted'&&count($f->venue->submissions)===2,'one qualified job runs existing Main and Backup evaluation');
 workerCheck($result['wallet_reviewed'] && $result['open'] && !$result['partial'] && $result['open_indices']===[0,1]
  && $result['fill_estimates_ms']===[], 'wallet and acceptance flags survive the worker boundary without invented estimates');
 workerCheck(array_search('cancel:manual-before-slot',$f->venue->log)<array_search('comptability',$f->venue->log)
  &&array_search('comptability',$f->venue->log)<array_search('server',$f->venue->log),'worker preserves cancellation then M3 then Server sequencing');
 $before=$f->venue->log;$result=$f->run();
 workerCheck($result['reason']==='duplicate_or_expired_slot'&&$f->consultCalls===1&&$f->venue->log===$before,'repeated slot cannot request intelligence or touch accepted orders');
 $f=new WorkerFixture($root);$f->venue->manual('first');$f->venue->manual('second');$f->revokeOn('open');$result=$f->run();
 workerCheck($result['state']==='revoked'&&$f->venue->cancellations===[]&&$f->consultCalls===0,'lease removed during open-order read prevents first cancellation');
 workerCheck($f->journal()->state($f->market)['phase']==='uncertain','revoked reconciliation retains a recovery marker');
 $f=new WorkerFixture($root);$f->venue->manual('first');$f->venue->manual('second');$f->revokeOn('cancel:first');$result=$f->run();
 workerCheck($result['state']==='revoked'&&$f->venue->cancellations===['first'],'cancel error handling cannot swallow revocation before next order');
 $f=new WorkerFixture($root);$f->revokeOn('submit_read:main');$result=$f->run();
 workerCheck($result['state']==='revoked'&&$f->venue->submissions===[],'final submission callback checks lease after adapter reads');
 $f=new WorkerFixture($root);$f->revokeOn('order:offline-exchange-1');$result=$f->run();
 workerCheck(count($f->venue->submissions)===1&&$f->journal()->state($f->market)['exchange_ids']===['offline-exchange-1'],'revocation after Main acceptance preserves its ID and prevents Backup');
 $f=new WorkerFixture($root);$f->revokeOn('submit_read:main',function()use($f):void {file_put_contents($f->directory.'/config.json',"\n",FILE_APPEND);});$result=$f->run();
 workerCheck($result['reason']==='configuration_changed'&&$f->venue->submissions===[],'immutable configuration drift blocks final submission');
 $f=new WorkerFixture($root);$f->venue->manual('manual');$f->revokeOn('open',function()use($f):void {
  $f->db->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$f->market['id']]);
 });$result=$f->run();
 workerCheck($result['reason']==='market_scope_changed'&&$f->venue->cancellations===[],'market stop during read revokes subsequent exchange writes');
 $f=new WorkerFixture($root);$f->revokeOn('submit_read:main',function()use($f):void {
  $f->db->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')->execute(['00000000-0000-4000-8000-000000000099',$f->market['id']]);
 });$result=$f->run();
 workerCheck($result['reason']==='market_scope_changed'&&$f->venue->submissions===[],'subscription replacement revokes pending submission');
 $f=new WorkerFixture($root);$f->venue->manual('uncertain-prior');
 $f->journal()->mark($f->market,$f->now-60000,'uncertain',['uncertain-prior'],$f->now-50000);$result=$f->run();
 workerCheck($result['state']==='completed'&&$f->venue->cancellations===['uncertain-prior']&&$f->consultCalls===1,'worker recovers previous uncertain cycle before evaluating new slot');
 $f=new WorkerFixture($root);$f->venue->manual('uncertain-same-slot');
 $f->journal()->mark($f->market,$f->now,'uncertain',['uncertain-same-slot'],$f->now);$result=$f->run();
 workerCheck($result['reason']==='duplicate_or_expired_slot'&&$f->consultCalls===0&&$f->venue->submissions===[],'recovery never retransmits failed slot');
 $f=new WorkerFixture($root);$f->venue->manual('stopping-order');
 $f->db->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$f->market['id']]);
 $f->market=(new Markets($f->db))->get($f->market['id']);$f->job['market']=$f->market;
 $f->job['operation']='recover';$f->job['subscription']=null;$f->job['period']=null;
 $f->job['slot_ms']=$f->job['dispatch_deadline_ms']=$f->job['next_evaluation_ms']=0;$f->writeJob();
 $f->journal()->mark($f->market,$f->now-60000,'uncertain',['stopping-order'],$f->now-50000);$result=$f->run();
 workerCheck($result['state']==='recovered'&&$f->consultCalls===0&&$f->strategyCalls===0&&$f->venue->submissions===[],'STOPPING recovery has no signal strategy or new-order path');
 $f=new WorkerFixture($root);$f->venue->loseAcknowledgement=true;$result=$f->run();
 workerCheck($result['state']==='failed'&&count($f->venue->submissions)===1&&$f->journal()->state($f->market)['phase']==='uncertain','lost acknowledgement is durable uncertainty without automatic retry');
 $report=file_get_contents($f->directory.'/status.json');
 workerCheck(!str_contains($report,'private-secret-sentinel')&&!str_contains($report,'offline-exchange-1')&&!str_contains($report,'USD'),'worker status excludes raw exchange text order identities and balances');
 $f->venue->loseAcknowledgement=false;$f->job['operation']='recover';$f->writeJob();$result=$f->run();
 workerCheck($result['state']==='recovered'&&count($f->venue->submissions)===1&&$f->consultCalls===1&&$f->venue->cancellations===['offline-exchange-1'],
  'restart recovery discovers unacknowledged exchange ID without replaying its signal');
 $f=new WorkerFixture($root);$financial=FinancialLease::acquire($f->db);
 try{$result=$f->run();}finally{$financial->close();}
 workerCheck($result['reason']==='financial_preparation_busy'&&$f->venue->log===[],'concurrent M3 ownership defers before any venue request');
 echo json_encode(['suite'=>'m5-worker','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
 unset($f,$financial,$lease);
 gc_collect_cycles();
 $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($iterator as $entry){if($entry->isDir()){rmdir($entry->getPathname());}else{unlink($entry->getPathname());}}rmdir($root);
}
