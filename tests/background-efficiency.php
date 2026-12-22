<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Paths,Diagnostics};
use Trademinator\Client\M2\CommercialState;
use Trademinator\Client\M4\ReplayIndex;
use Trademinator\Client\M5\{CalibrationQueue,CalibrationArchive,Competition};
use Trademinator\Client\M6\{LogArchive,OperationVersions,ChartStore};
function check(bool $ok,string $name):void{if(!$ok){throw new RuntimeException($name);}echo "PASS $name\n";}
function reject(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}throw new RuntimeException($name);}
$root=sys_get_temp_dir().'/tm-background-'.bin2hex(random_bytes(6));mkdir($root,0700);
try{
 $file=$root.'/snapshot.json';Paths::atomicJson($file,['allowed'=>true]);$at=filemtime($file);
 check(CommercialState::read($file)===['allowed'=>true],'commercial state first read');
 $reflection=new ReflectionClass(CommercialState::class);$cache=$reflection->getProperty('cache')->getValue();$handle=$cache[$file]['handle']??null;
 CommercialState::read($file);check(($reflection->getProperty('cache')->getValue()[$file]['handle']??null)===$handle,'unchanged commercial contents reuse one decoded entry');unset($cache);
 // External process-style atomic publication bypasses the local invalidation hook.
 $tmp=$root.'/replacement';file_put_contents($tmp,'{"allowed":false}');touch($tmp,$at);rename($tmp,$file);
 check(CommercialState::read($file)===['allowed'=>false],'same-second external replacement invalidates permissions');
 Paths::atomicJson($file,['allowed'=>true]);check(CommercialState::read($file)['allowed'],'local writes explicitly invalidate cached content');
 unlink($file);check(CommercialState::read($file)===[],'missing state cannot reuse cached authority');
 file_put_contents($file,'broken');reject(fn()=>CommercialState::read($file),'malformed state fails closed');
 for($i=0;$i<12;$i++){Paths::atomicJson($root.'/state'.$i.'.json',['i'=>$i]);CommercialState::read($root.'/state'.$i.'.json');}
 check(count($reflection->getProperty('cache')->getValue())<=8,'commercial cache has a hard entry bound');
 for($i=0;$i<10;$i++){$large=$root.'/large'.$i.'.json';file_put_contents($large,'['.str_repeat('0,',50000).'0]');CommercialState::read($large);}
 check(array_sum(array_column($reflection->getProperty('cache')->getValue(),'heap'))<=16777216,'commercial cache bounds decoded allocations as well as encoded bytes');
 $snapshot=['protocol_version'=>1,'markets'=>[],'checked_at'=>gmdate('c',time()-121),'live_disclosures_current'=>true];
 check(!CommercialState::permits($snapshot,'x','BTC/USD','live_trading'),'cached contents cannot extend permission expiry');
 $dir=$root.'/jobs';mkdir($dir);$path=$dir.'/backup-'.str_repeat('a',64);$other=$dir.'/backup-'.str_repeat('b',64);
 file_put_contents($path.'.job','broken');touch($path.'.job',100);file_put_contents($other.'.job','broken');touch($other.'.job',200);
 check(CalibrationQueue::oldest($dir)===$path.'.job','queue selects the oldest job without sorting an array');
 $token=CalibrationQueue::token($dir);CalibrationQueue::notify($dir);check(CalibrationQueue::token($dir)!==$token,'enqueue notification changes independently of timestamp resolution');
 $competition=new Competition($dir);$competition->tick();check(!is_file($path.'.job') && is_file($other.'.job'),'failed job removal preserves other pending work');unlink($other.'.job');
 file_put_contents($path.'.lock','');$old=time()-100*86400;$original=['winner'=>'{"winner":{"method":"windows"}}','bars'=>'[[1,2,3,4,5,6]]','errors'=>'{"pending":{}}','attempt'=>'{"until":1}'];
 foreach($original as $kind=>$raw){file_put_contents($path.'.'.$kind,$raw);touch($path.'.'.$kind,$old);}
 file_put_contents($path.'.job','pending');check(CalibrationArchive::maintain($dir)===0,'pending calibration prevents archival');unlink($path.'.job');
 $lock=fopen($path.'.lock','c+b');flock($lock,LOCK_EX);check(CalibrationArchive::maintain($dir)===0,'scope lock prevents archival of in-use evidence');flock($lock,LOCK_UN);
 check(CalibrationArchive::maintain($dir)===1 && is_file($path.'.cold') && !is_file($path.'.winner'),'inactive calibration moves only after durable archival');
 check(is_file($path.'.lock'),'permanent scope lock identity is retained');
 // Simulate an interrupted retirement: one original active file still exists.
 file_put_contents($path.'.bars',$original['bars']);flock($lock,LOCK_EX);CalibrationArchive::activate($path);flock($lock,LOCK_UN);fclose($lock);
 foreach($original as $kind=>$raw){check(file_get_contents($path.'.'.$kind)===$raw,'reactivation preserves '.$kind.' evidence');}
 $history=new PDO('sqlite:'.$dir.'/calibration-history.sqlite');check((int)$history->query('SELECT count(*) FROM artifacts')->fetchColumn()===4 && (int)$history->query('SELECT count(*) FROM heads')->fetchColumn()===0,'reactivation retains historical generations');
 foreach($original as $kind=>$raw){touch($path.'.'.$kind,$old);}touch($path.'.use',$old);clearstatcache();
 $history->exec("CREATE TRIGGER archive_fault BEFORE INSERT ON artifacts WHEN NEW.kind='bars' BEGIN SELECT RAISE(ABORT,'fixture');END");
 reject(fn()=>CalibrationArchive::maintain($dir),'failed archival transaction preserves original files');
 check(is_file($path.'.winner') && (int)$history->query('SELECT COUNT(*) FROM artifacts')->fetchColumn()===4,'failed archival appends no partial generation');$history->exec('DROP TRIGGER archive_fault');
 $lock=fopen($path.'.lock','c+b');flock($lock,LOCK_EX);CalibrationArchive::activate($path);flock($lock,LOCK_UN);fclose($lock);
 foreach($original as $kind=>$raw){touch($path.'.'.$kind,$old);}touch($path.'.use',$old);clearstatcache();
 check(CalibrationArchive::maintain($dir)===1 && (int)$history->query('SELECT COUNT(*) FROM artifacts')->fetchColumn()===8,'later retirement appends a generation without deleting older evidence');
 $history->exec("UPDATE artifacts SET digest='damaged' WHERE generation=(SELECT generation FROM heads LIMIT 1) AND kind='winner'");
 $lock=fopen($path.'.lock','c+b');flock($lock,LOCK_EX);reject(fn()=>CalibrationArchive::activate($path),'corrupt archived evidence fails before reactivation');flock($lock,LOCK_UN);fclose($lock);
 check(!is_file($path.'.bars') && is_file($path.'.cold'),'corrupt reactivation does not publish a partial scope');
 $runs=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$runs->exec('CREATE TABLE runs(id TEXT PRIMARY KEY,config TEXT,resolved_config TEXT)');
 $insert=$runs->prepare('INSERT INTO runs VALUES(?,?,NULL)');
 for($i=0;$i<70;$i++){$insert->execute(['run'.$i,json_encode(['source_exchange'=>$i%2?'venue':'other','execution_exchange'=>'venue','markets'=>['BTC/USD'=>[]]])]);}
 ReplayIndex::install($runs);ReplayIndex::maintain($runs);
 $ids=ReplayIndex::candidates($runs,'venue','BTC/USD')->fetchAll(PDO::FETCH_COLUMN);check(count($ids)===35 && $ids[0]==='run69','partial backfill combines indexed and legacy matching runs newest first');
 ReplayIndex::maintain($runs);ReplayIndex::maintain($runs);check((int)$runs->query('SELECT complete FROM replay_cursor')->fetchColumn()===1,'bounded passes complete scope backfill');
 $runs->exec("UPDATE runs SET resolved_config='{}' WHERE id='run69'");check(ReplayIndex::candidates($runs,'venue','BTC/USD')->fetchColumn()==='run67','config corrections update the scope index atomically');
 $insert->execute(['damaged-fixture',json_encode(['source_exchange'=>'venue','execution_exchange'=>'venue','markets'=>['BTC/USD'=>[]]])]);check(ReplayIndex::candidates($runs,'venue','BTC/USD')->fetchColumn()==='run67','damaged runs never become replay candidates');
 $plan=json_encode($runs->query("EXPLAIN QUERY PLAN SELECT run_id FROM replay_scopes WHERE source='venue' AND execution='venue' AND symbol='BTC/USD' ORDER BY position DESC")->fetchAll());check(str_contains($plan,'replay_scope_lookup'),'replay scope selection uses the composite index');
 $versions=new OperationVersions();$source=new PDO('sqlite::memory:');$source->exec("CREATE TABLE operations(account_id TEXT,exchange_operation_id TEXT,occurred_at TEXT);INSERT INTO operations VALUES('a','corrected','2100-01-01'),('b','other-account','2020-01-01')");$versions->remember($source,'a');
 $remaining=$versions->unseen([['exchange_operation_id'=>'corrected'],['exchange_operation_id'=>'other-account'],['exchange_operation_id'=>'new']]);check(array_column($remaining,'exchange_operation_id')===['other-account','new'],'supersession includes newer corrections outside report dates and respects account scope');unset($versions);
 $source->exec("WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x<100000) INSERT INTO operations SELECT 'large','operation-'||x,'2020-01-01' FROM n");
 $baseline=memory_get_usage(true);memory_reset_peak_usage();$versions=new OperationVersions();$versions->remember($source,'large');
 check(memory_get_peak_usage(true)-$baseline<4194304 && $versions->unseen([['exchange_operation_id'=>'operation-100000']])===[],'100000 operation identities remain on disk with bounded PHP memory');unset($versions);
 $charts=$root.'/charts';mkdir($charts);$cacheMethod=new ReflectionMethod(ChartStore::class,'cache');$evict=new ReflectionMethod(ChartStore::class,'evict');$chart=$cacheMethod->invoke(null,$charts.'/chart-cache.sqlite',64);
 $q=$chart->prepare('INSERT INTO bars VALUES(?,?,?,?,?,?,?,?,?,?,?)');$chart->beginTransaction();for($i=0;$i<5000;$i++){$q->execute(['v','X/USD','1d',$i,str_repeat('1',1000),'1','1','1','1',$i,$i]);}$chart->commit();
 $chart=$cacheMethod->invoke(null,$charts.'/chart-cache.sqlite',1);$before=(int)$chart->query('SELECT COUNT(*) FROM bars')->fetchColumn();$pages=(int)$chart->query('PRAGMA page_count')->fetchColumn();$evict->invoke(null,$chart,1);
 check($before-(int)$chart->query('SELECT COUNT(*) FROM bars')->fetchColumn()===512,'one chart eviction deletes at most 512 rows');check((int)$chart->query('PRAGMA page_count')->fetchColumn()===$pages,'request eviction does not vacuum the physical file');
 $q=null;$chart=null;$maint=ChartStore::maintain($charts);clearstatcache(true,$charts.'/chart-cache.sqlite');check($maint['status']==='complete' && filesize($charts.'/chart-cache.sqlite')<=1048576,'scheduled maintenance shrinks a reduced chart limit');
 $logs=$root.'/logs';mkdir($logs);mkdir($logs.'/archive');$archive=new LogArchive($logs);$archive->poll();$process=new ReflectionProperty(LogArchive::class,'process');$deadline=microtime(true)+10;
 while($process->getValue($archive)!==null && microtime(true)<$deadline){usleep(10000);$archive->poll();}
 check($process->getValue($archive)===null,'initial archive recovery/retention sweep completes');(new ReflectionProperty(LogArchive::class,'next'))->setValue($archive,0);$archive->poll();check($process->getValue($archive)===null,'idle minute does not launch an archive process');
 file_put_contents($logs.'/client.jsonl',"{\"level\":\"info\"}\n");$archive->rotate($logs.'/client.jsonl');$archive->poll();check(is_resource($process->getValue($archive)),'rotation promptly admits compression without waiting for retention');$archive->close();
 Diagnostics::start($root,'efficiency');$stamp=$root.'/diagnostics/retention.lock';file_put_contents($stamp,(string)(time()+1));$stampBefore=file_get_contents($stamp);Diagnostics::sample(true);check(file_get_contents($stamp)===$stampBefore,'ordinary diagnostic sample does not repeat shared retention');Diagnostics::shutdown();
 check((int)$history->query('PRAGMA synchronous')->fetchColumn()===2,'calibration history preserves FULL durability');
 echo "PASS background efficiency suite\n";
}finally{
 foreach(array_keys((new ReflectionProperty(CommercialState::class,'cache'))->getValue()) as $file){CommercialState::invalidate($file);}
 isset($archive)&&$archive->close();unset($history,$runs,$insert,$source,$chart,$q,$competition,$versions);
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
