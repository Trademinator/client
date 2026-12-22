<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,OrderObservations,Backup,BackgroundTask,WorkerBudget,LogWriter,Config,Paths,Daemon,Diagnostics};
use Trademinator\Client\M2\Markets;
use Trademinator\Client\M6\{ValuationInbox,Performance,MarketMetadata};
function check(bool $ok,string $name):void{if(!$ok){throw new RuntimeException($name);}echo "PASS $name\n";}
function reject(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}throw new RuntimeException($name);}
final class MetadataFixture {
    public array $markets=[],$currencies=[];public int $loads=0;public string $apiKey='CACHE_SECRET_CANARY';
    public function __construct(public array $source=['BTC/USD'=>['symbol'=>'BTC/USD','spot'=>true]]){}
    public function load_markets(bool $reload=false):void{++$this->loads;$this->markets=$this->source;$this->currencies=['USD'=>['id'=>'USD']];}
    public function set_markets(array $markets,array $currencies):void{$this->markets=$markets;$this->currencies=$currencies;}
}
$root=sys_get_temp_dir().'/tm-efficiency-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
 $db=new Database($root.'/client.sqlite');$pdo=$db->pdo();$ledger=new Ledger($db);
 $account=$ledger->createAccount('fixture','Test',null,['USD'=>'100']);$market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
 $pdo->exec("UPDATE markets SET state='STOPPED'");$other=new PDO('sqlite:'.$root.'/client.sqlite');$other->exec('BEGIN IMMEDIATE');$pdo->exec('PRAGMA busy_timeout=0');
 (new Markets($db))->settleStopping();check(true,'idle settlement does not contend for another writer lock');$other->exec('ROLLBACK');
 $pdo->exec("UPDATE markets SET state='STOPPING'");$calls=0;
 $markets=new Markets($db,static function()use(&$calls){return ++$calls>1;});$markets->settleStopping();
 check($calls===2 && $markets->get($market)['state']==='STOPPING','settlement rechecks execution evidence under the writer lock');
 (new Markets($db))->settleStopping();check($markets->get($market)['state']==='STOPPED','confirmed terminal state settles');
 $order=['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'observed','side'=>'BUY','quantity'=>'1','price'=>'1','status'=>'open','occurred_at'=>'2026-01-01T00:00:00Z'];
 $id=$ledger->recordOrder($order);
 for($i=2;$i<=80;$i++){$order['price']=(string)$i;$ledger->recordOrder($order);}
 $row=$pdo->query('SELECT * FROM orders')->fetch(PDO::FETCH_ASSOC);$events=OrderObservations::all($pdo,$row);
 check($row['observations_json']==='[]' && count($events)===80 && $events[0]['price']==='1' && $events[79]['price']==='80','all observations remain ordered while the hot order blob stays empty');
 $snapshot=$ledger->accountSnapshot($account);$ledger->recordOrder($order);
 check(count(OrderObservations::all($pdo,$row))===80,'identical updates do not append observations');
 $pdo->exec("CREATE TEMP TRIGGER fail_order BEFORE UPDATE ON orders BEGIN SELECT RAISE(ABORT,'fixture');END");$order['price']='81';
 reject(fn()=>$ledger->recordOrder($order),'failed order mutation rolls back observation insertion');$pdo->exec('DROP TRIGGER fail_order');
 check(count(OrderObservations::all($pdo,$row))===80,'rollback preserves the complete old timeline');
 $ledger->restoreAccountSnapshot($snapshot);check($ledger->accountSnapshot($account)===$snapshot,'logical snapshot restore preserves exact historical observations');
 $ledger->recordOrder($order);$row=$pdo->query('SELECT * FROM orders')->fetch(PDO::FETCH_ASSOC);
 check(count(OrderObservations::all($pdo,$row))===81,'new updates safely normalize restored legacy blobs');
 $plans=[
  ["SELECT * FROM orders WHERE account_id='x' AND side='SELL' ORDER BY occurred_at,id",'orders_account_side_time'],
  ["SELECT * FROM orders WHERE market_id='x' AND side='BUY' ORDER BY occurred_at,id",'orders_market_side_time'],
  ["SELECT average_price FROM orders WHERE market_id='x' AND filled_quantity<>'0' ORDER BY occurred_at DESC,id DESC LIMIT 1",'orders_market_filled_time'],
  ["SELECT * FROM operations WHERE account_id='x' AND kind='withdrawal'",'operations_account_kind'],
  ["SELECT * FROM buys_vs_sells WHERE market_id='x'",'allocations_market']];
 foreach($plans as [$sql,$index]){check(str_contains(json_encode($pdo->query('EXPLAIN QUERY PLAN '.$sql)->fetchAll()),$index),'query planner uses '.$index);}
 $log=$root.'/fixture.log';$writer=new LogWriter($log);$rotations=0;$rotate=function()use($log,&$rotations){rename($log,$log.'.'.++$rotations);};
 $writer->append("aaaa\n",10,false,$rotate);$writer->append("bbbb\n",10,false,$rotate);$writer->append("cccc\n",10,false,$rotate);
 check($rotations===1 && file_get_contents($log.'.1')==="aaaa\nbbbb\n" && file_get_contents($log)==="cccc\n",'persistent logging preserves complete lines and exact size rotation');$writer->close();
 $config=new Config(['data_dir'=>$root.'/daemon','logging'=>['console_level'=>'critical']]);$paths=new Paths($config);$paths->ensure();$count=0;
 $daemon=new Daemon($config,null,function()use(&$count){++$count;return ['ready'=>true];});
 $tick=new ReflectionMethod($daemon,'tick');$tick->invoke($daemon);$tick->invoke($daemon);
 check($count===1,'component status is not rebuilt on every idle tick');$daemon->status();check($count===2,'live status explicitly refreshes readiness');
 $publish=new ReflectionMethod($daemon,'writeStatus');$publish->invoke($daemon);$before=file_get_contents($paths->statusFile);
 (new ReflectionProperty($daemon,'ticks'))->setValue($daemon,99);$publish->invoke($daemon);
 check(file_get_contents($paths->statusFile)===$before,'volatile tick counters do not rewrite unchanged status');
 (new ReflectionProperty($daemon,'statusAt'))->setValue($daemon,0);$publish->invoke($daemon);
 check(json_decode(file_get_contents($paths->statusFile),true)['ticks']===99,'bounded heartbeat publishes fresh volatile counters');
 (new ReflectionProperty($daemon,'state'))->setValue($daemon,'failed');$publish->invoke($daemon);
 check(json_decode(file_get_contents($paths->statusFile),true)['state']==='failed','failure state is published immediately');
 $cache=$root.'/metadata';mkdir($cache);$client=new MetadataFixture();MarketMetadata::load($client,$cache,'fixture','BTC/USD',1000);
 $fresh=new MetadataFixture();check(MarketMetadata::load($fresh,$cache,'fixture','BTC/USD',1001) && $fresh->loads===0,'chart metadata cache avoids repeat market loading');
 $expired=new MetadataFixture();check(!MarketMetadata::load($expired,$cache,'fixture','BTC/USD',5000) && $expired->loads===1,'expired market metadata is refreshed');
 $unknown=new MetadataFixture(['ETH/USD'=>['symbol'=>'ETH/USD','spot'=>true]]);MarketMetadata::load($unknown,$cache,'fixture','ETH/USD',5001);
 check($unknown->loads===1,'unknown symbols force a public metadata refresh');
 check(!str_contains(file_get_contents(glob($cache.'/chart-markets/*.json')[0]),'CACHE_SECRET_CANARY'),'market cache never serializes client credentials');
 for($c=0;$c<12;$c++){MarketMetadata::load(new MetadataFixture(),$cache,'fixture'.$c,'BTC/USD',6000);}
 check(count(glob($cache.'/chart-markets/*.json'))===8,'public metadata cache has a hard entry bound');
 $held=fopen($cache.'/chart-markets/write.lock','c');flock($held,LOCK_EX);
 $uncached=new MetadataFixture();MarketMetadata::load($uncached,$cache,'busy-cache','BTC/USD',6001);
 check($uncached->loads===1 && isset($uncached->markets['BTC/USD']),'cache contention does not fail a successful chart fetch');flock($held,LOCK_UN);fclose($held);
 $queueDir=$root.'/valuations';mkdir($queueDir);$inbox=new ValuationInbox($queueDir);
 $ops=['time'=>1000000,'accounts'=>[['mode'=>'live','id'=>'wallet','wallet'=>[['currency'=>'USD','total'=>'100','free'=>'100','used'=>'0']],'markets'=>[]]]];
 $inbox->push($ops);$ops['time']+=1000;$ops['accounts'][0]['wallet'][0]['total']='110';$inbox->push($ops);
 $ops['time']+=1000;$ops['accounts'][0]['wallet'][0]['total']='120';$inbox->push($ops);$inbox->push($ops);
 $qdb=new PDO('sqlite:'.$queueDir.'/valuation-inbox.sqlite');check((int)$qdb->query('SELECT COUNT(*) FROM captures')->fetchColumn()===3,'durable valuation capture deduplicates identical delivery without collapsing wallet transitions');
 $inbox=new ValuationInbox($queueDir);check($inbox->drain()===3 && !$inbox->pending(),'worker restart drains every accepted capture');
 $values=new PDO('sqlite:'.$queueDir.'/valuations.sqlite');
 check((int)$values->query('SELECT COUNT(*) FROM valuations WHERE event=1')->fetchColumn()===3,'batched valuation delivery preserves all before-and-after wallet observations');
 $inbox->push($ops);check($inbox->drain()===1 && (int)$values->query('SELECT COUNT(*) FROM valuations WHERE event=1')->fetchColumn()===3,'re-delivery after a committed destination write is idempotent');
 $ops['time']+=1000;$ops['accounts'][0]['wallet'][0]['total']='130';$inbox->push($ops);
 $values->exec("CREATE TRIGGER fixture_fail BEFORE INSERT ON valuations BEGIN SELECT RAISE(ABORT,'fixture');END");
 check($inbox->drain()===0 && $inbox->pending(),'failed destination commit leaves capture durable');$values->exec('DROP TRIGGER fixture_fail');
 check($inbox->drain()===1 && !$inbox->pending(),'failed capture retries successfully without loss');
 putenv('TRADEMINATOR_BACKGROUND_MEMORY_LIMIT=512M');$one=WorkerBudget::reserve($root,'chart');$two=WorkerBudget::reserve($root,'chart');
 check($one!==null && $two!==null && WorkerBudget::reserve($root,'chart')===null,'aggregate optional worker budgets prevent over-admission');WorkerBudget::release($one);WorkerBudget::release($two);putenv('TRADEMINATOR_BACKGROUND_MEMORY_LIMIT');
 check(WorkerBudget::limit('chart')==='256M' && WorkerBudget::limit('visual')==='384M' && WorkerBudget::limit('execution')==='512M','role budgets distinguish chart, report and critical execution workloads');
 $backupRoot=$root.'/backup';mkdir($backupRoot);$bdb=new Database($backupRoot.'/client.sqlite');$bl=new Ledger($bdb);$aid=$bl->createAccount('fixture','Backup',null,[]);
 $backup=new Backup($bdb,$backupRoot,function($point)use($bdb,$aid){if($point==='backup.after_snapshot'){$bdb->pdo()->prepare('UPDATE exchange_accounts SET baseline_completed_trades=1001 WHERE id=?')->execute([$aid]);}});
 $result=$backup->tick(snapshotCounts:true);check($result['daily']['completed_trades']===0,'backup manifest uses captured snapshot count despite a concurrent live change');
 $task=new BackgroundTask();check($task->start($backupRoot,'backup',[dirname(__DIR__).'/tools/create-backups.php','--data-dir='.$backupRoot]),'routine backup starts as a supervised child');
 $deadline=microtime(true)+20;$result=null;while($result===null && microtime(true)<$deadline){usleep(10000);$result=$task->poll();}
 check(($result['status']??null)==='complete' && isset($result['backups']['trades']),'background backup worker creates and verifies the due trade snapshot');
 check((int)$pdo->query('PRAGMA synchronous')->fetchColumn()===2 && (int)$qdb->query('PRAGMA synchronous')->fetchColumn()===2,'ledger and valuation capture retain FULL durability');
 check($db->integrityCheck()['ok'],'normalized evidence passes integrity and foreign-key checks');
 Diagnostics::start($root,'efficiency-fixture');$hold=[];
 for($sample=0;$sample<6;$sample++){$hold[]=str_repeat('m',12*1024*1024);Diagnostics::sample(true);}
 $warning=Diagnostics::takeMemoryWarning();check(($warning['growth_bytes']??0)>50*1024*1024,'sustained memory growth raises a bounded diagnostic warning');
 Diagnostics::sample(true);check(Diagnostics::takeMemoryWarning()===null,'memory trend alerts are rate limited');unset($hold);Diagnostics::shutdown();
 echo "PASS daemon efficiency suite\n";
}finally{
 isset($task)&&$task->close();unset($db,$pdo,$other,$ledger,$inbox,$qdb,$values,$daemon,$bdb,$bl,$backup);
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
