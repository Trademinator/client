<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Database,Ledger,Paths};
use Trademinator\Client\M6\{Performance as P,ValuationArchive as V};
$checks=0;
function check(bool $ok,string $message):void {
    global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo 'PASS '.$message.PHP_EOL;
}
function rejects(callable $fn,string $message):void {
    try { $fn(); } catch (Throwable) { check(true,$message);return; }check(false,$message);
}
function raw(string $file,bool $legacy=false):PDO {
    $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=0;
        CREATE TABLE IF NOT EXISTS valuations(scope TEXT,ms INTEGER,digest TEXT,event INTEGER,usd REAL,payload TEXT,PRIMARY KEY(scope,ms)) WITHOUT ROWID;
        CREATE INDEX IF NOT EXISTS valuation_rollup ON valuations(event,ms);
        CREATE TABLE IF NOT EXISTS current(scope TEXT PRIMARY KEY,ms INTEGER,digest TEXT,payload TEXT) WITHOUT ROWID');
    if (!$legacy) { V::install($db); }return $db;
}
function payload(string $total='100',string $padding=''):string {
    return json_encode(['wallet'=>['USD'=>['total'=>$total,'free'=>$total,'used'=>'0']],
        'markets'=>[],'padding'=>$padding],JSON_THROW_ON_ERROR);
}
function seed(PDO $db,string $scope,int $ms,string $payload,int $event=0,?float $usd=100.0,bool $head=false):void {
    $digest=hash('sha256',$payload);
    $db->prepare('INSERT INTO valuations VALUES(?,?,?,?,?,?)')->execute([$scope,$ms,$digest,$event,$usd,$payload]);
    if ($head) { $db->prepare('INSERT OR REPLACE INTO current VALUES(?,?,?,?)')->execute([$scope,$ms,$digest,$payload]); }
}
function history(PDO $db,string $scope,int $from=0,int $to=PHP_INT_MAX,bool $current=false):array {
    return iterator_to_array(V::range($db,$scope,$from,$to,$current),false);
}
function drain(PDO $db,int $now):int {
    $total=0;
    for($i=0;$i<100;++$i) {
        $result=V::compact($db,$now);$total+=$result['archived'];
        if ($result['wrapped']) { return $total; }
    }
    throw new RuntimeException('Unbounded maintenance drain');
}
function table(PDO $db,string $name):array { return $db->query('SELECT * FROM '.$name.' ORDER BY 1,2')->fetchAll(PDO::FETCH_ASSOC); }
function cli(array $args):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($p)) { throw new RuntimeException('CLI unavailable'); }
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($p),$out,$err];
}
function worker(string $dir,int $now):array {
    $packet=['settings'=>['data_dir'=>$dir],'command'=>'valuations.record','owner'=>false,'args'=>['time'=>$now,'accounts'=>[]]];
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/m6/visual-worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fwrite($pipes[0],'0'.json_encode($packet));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];
}
$root=sys_get_temp_dir().'/tm-valuation-archive-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $at=1704067200000;$now=$at+400*86400000;$scope=json_encode(['paper','one','simulation']);
    $db=raw($root.'/batch.sqlite');
    for($i=0;$i<V::BATCH+7;++$i) { seed($db,$scope,$at+$i*900000,payload((string)(100+$i)),in_array($i,[127,128],true)?1:0,100.0+$i,$i===V::BATCH+6); }
    $original=table($db,'valuations');$head=table($db,'current');$cursor=table($db,'valuation_archive_cursor');
    $db->exec("CREATE TRIGGER fail_move BEFORE DELETE ON valuations BEGIN SELECT RAISE(ABORT,'injected fault'); END");
    rejects(fn()=>V::compact($db,$now),'failure after archive insertion aborts the entire batch');
    check(table($db,'valuations')===$original && table($db,'valuation_archives')===[] && table($db,'valuation_archive_cursor')===$cursor,
        'failed batch retains every source row and its original cursor');$db->exec('DROP TRIGGER fail_move');
    $r=V::compact($db,$now);
    check($r['scanned']===V::BATCH && $r['archived']===V::BATCH && $r['bytes']<=V::BYTES,'row and byte limits bound one archival pass');
    check(history($db,$scope)===$original && table($db,'current')===$head,'mixed active/archive history equals the exact original records');
    $pair=history($db,$scope,$at+127*900000,$at+129*900000);
    check(array_column($pair,'event')===[1,1] && count($pair)===2,'wallet-change pair survives a batch boundary across stores');
    check(V::latest($db,$scope,$at,$at+127*900000)===$original[127],'historical lookup includes an exact archived timestamp');
    check(V::latest($db,$scope,$at,$at+127*900000-1)===$original[126],'historical lookup never uses a later sample');
    check(V::latest($db,$scope,$at+1,$at+2)===null,'historical lookup respects the lower and upper bounds');
    check(history($db,'different-scope')===[],'valuation scope isolation holds across both stores');
    check(drain($db,$now)===6 && count(table($db,'valuations'))===1 && table($db,'current')===$head,'later bounded passes drain history while pinning the current observation');
    check(history($db,$scope,0,PHP_INT_MAX,true)===$original,'including current does not duplicate its existing historical sample');
    $logical=history($db,$scope);$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');unset($db);$db=raw($root.'/batch.sqlite');
    check(history($db,$scope)===$logical,'restart retains exact archived values, timestamps and flags');
    if (function_exists('gzdeflate')) {
        check((int)$db->query('SELECT SUM(length(payload)) FROM valuation_archives')->fetchColumn()<strlen(json_encode(array_slice($original,0,-1))),
            'archive compression reduces retained payload bytes');
    }
    // Requested corruption fails closed. Other scopes/dates and newer FX samples stay readable.
    $archived=table($db,'valuation_archives')[0];
    $db->prepare("UPDATE valuation_archives SET payload=X'00' WHERE scope=? AND ms=?")->execute([$archived['scope'],$archived['ms']]);
    rejects(fn()=>history($db,$scope,$at,$at+1),'requested damaged archived evidence raises an error');
    check(history($db,$scope,$at+900000,$at+1800000)===[$original[1]],'date-limited reads do not decode an unrelated damaged archive');
    check(V::latest($db,$scope,$at,$at+1800000)===$original[2],'latest price lookup does not decode older irrelevant payloads');
    rejects(fn()=>V::latest($db,$scope,$at,$at),'damaged selected historical-price evidence cannot silently fall back');
    $q=$db->prepare('UPDATE valuation_archives SET payload=? WHERE scope=? AND ms=?');$q->bindValue(1,$archived['payload'],PDO::PARAM_LOB);
    $q->bindValue(2,$archived['scope']);$q->bindValue(3,$archived['ms'],PDO::PARAM_INT);$q->execute();
    check(history($db,$scope)===$original,'restored payload recovers exact evidence');
    $plain=json_encode($original[0],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    $q->bindValue(1,'J'.$plain,PDO::PARAM_LOB);$q->execute();
    check(history($db,$scope,$at,$at+1)===[$original[0]],'uncompressed archives remain readable without requiring deflate');
    rejects(fn()=>seed($db,$scope,$at,payload()),'archived identity is reserved against accidental active reinsertion');
    $db->exec("CREATE TRIGGER fail_restore BEFORE INSERT ON valuations BEGIN SELECT RAISE(ABORT,'update fault'); END");
    $values=array_values($original[0]);$values[3]=1;
    $db->beginTransaction();$failed=false;
    try { V::write($db,$values);$db->commit(); } catch(Throwable) { $failed=true;$db->rollBack(); }
    check($failed && history($db,$scope)===$original,'failed reactivation preserves the archive and all original evidence');
    $db->exec('DROP TRIGGER fail_restore');$db->beginTransaction();V::write($db,$values);$db->commit();
    check(history($db,$scope,$at,$at+1)[0]['event']===1 && count(table($db,'valuation_archives'))===count($original)-2,
        'revisited historical identity atomically returns to active storage before update');

    $protected=raw($root.'/protected.sqlite');
    for($i=0;$i<V::BATCH+3;++$i) { seed($protected,'p'.str_pad((string)$i,4,'0',STR_PAD_LEFT),$at,payload(),head:true); }
    seed($protected,'eligible',$at+1,payload());
    $r=V::compact($protected,$now);
    check($r['scanned']===V::BATCH && $r['pinned']===V::BATCH && $r['archived']===0,'protected records count toward the scan bound');
    check(V::compact($protected,$now)['archived']===1,'a protected prefix cannot starve later eligible records');
    $protected->prepare('UPDATE current SET ms=ms+1 WHERE scope=?')->execute(['p0000']);
    check(drain($protected,$now)===0 && drain($protected,$now)===1,'cursor wrapping revisits a formerly pinned observation');
    $plan=$protected->query('EXPLAIN QUERY PLAN SELECT scope,ms FROM valuations INDEXED BY valuation_archive_scan WHERE ms<'.$now.' AND (ms,scope)>('.$at.", 'p0000') ORDER BY ms,scope LIMIT 128")->fetchAll();
    check(str_contains(json_encode($plan),'valuation_archive_scan') && !str_contains(json_encode($plan),'TEMP B-TREE'),
        'maintenance seeks through an indexed time cursor without a full-history sort');

    $wide=raw($root.'/wide.sqlite');
    for($i=0;$i<3;++$i) { seed($wide,'wide',$at+$i,payload(padding:str_repeat('x',2300000))); }
    $r=V::compact($wide,$now);
    check($r['archived']===1 && $r['bytes']<=V::BYTES,'uncompressed byte limit applies even to highly compressible records');
    seed($wide,'huge',$at+4,payload(padding:str_repeat('x',V::BYTES+1)));
    seed($wide,'later',$at+5,payload());drain($wide,$now);
    check(count(table($wide,'valuations'))===1 && count(history($wide,'huge'))===1 && count(history($wide,'later'))===1,
        'oversized legacy records remain intact and active without blocking later samples');
    $r=V::compact($wide,$now);check($r['oversized']===1 && $r['archived']===0,'oversized records are explicitly reported');
    seed($wide,'hot',$now-1000,payload());
    drain($wide,$now);check($wide->query("SELECT count(*) FROM valuations WHERE scope='hot'")->fetchColumn()===1,'recent observations remain active');

    // Legacy read snapshots survive additive installation and concurrent WAL moves.
    $legacy=raw($root.'/legacy.sqlite',true);
    for($i=0;$i<4;++$i) { seed($legacy,'legacy',$at+$i,payload((string)(10+$i))); }
    $before=table($legacy,'valuations');
    check(history($legacy,'legacy')===$before && !$legacy->query("SELECT 1 FROM sqlite_master WHERE name='valuation_archives'")->fetchColumn(),
        'legacy readers need no schema migration');
    $read=new PDO('sqlite:'.$root.'/legacy.sqlite',null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
    $stream=V::range($read,'legacy',0,PHP_INT_MAX);$stream->rewind();$captured=[];
    V::install($legacy);V::compact($legacy,$now);
    while($stream->valid()) { $captured[]=$stream->current();$stream->next(); }
    check($captured===$before && history($read,'legacy')===$before,'reader snapshot sees complete history during migration and atomic archival');
    check(!$read->inTransaction(),'stream completion releases its read snapshot');
    $short=V::range($read,'legacy',0,PHP_INT_MAX);$short->rewind();unset($short);
    check(!$read->inTransaction(),'abandoned range releases its cursor and read transaction');
    $badInstall=raw($root.'/install-fault.sqlite',true);seed($badInstall,'old',$at,payload());
    $badInstall->exec('CREATE INDEX valuation_archive_scan ON valuations(ms)');
    rejects(fn()=>V::install($badInstall),'injected schema installation failure is rejected');
    check(!$badInstall->query("SELECT 1 FROM sqlite_master WHERE name='valuation_archives'")->fetchColumn()
        && count(table($badInstall,'valuations'))===1,'failed installation leaves no partial archive schema or changed source rows');

    // Real observations preserve wallet-change pairs after a long offline interval.
    $dir=$root.'/observations';Backup::ensureDirectory($dir);
    $a=['mode'=>'live','id'=>'same','exchange'=>'fixture','wallet'=>[['currency'=>'USD','total'=>'100','free'=>'100','used'=>'0']],'markets'=>[]];
    P::observe($dir,['time'=>$at,'accounts'=>[$a]]);P::observe($dir,['time'=>$at+900000,'accounts'=>[$a]]);
    P::compact($dir,$now);$observed=raw($dir.'/valuations.sqlite');$liveScope=json_encode(['live','same','']);
    $a['wallet'][0]['free']='80';$a['wallet'][0]['used']='20';
    P::observe($dir,['time'=>$now,'accounts'=>[$a]]);
    $all=history($observed,$liveScope);
    check(count($all)===3 && array_column(array_slice($all,-2),'event')===[1,1],
        'late reservation change retains before/after evidence across a long pause');
    check(json_decode($all[1]['payload'],true)['wallet']['USD']['free']==='100'
        && json_decode($all[2]['payload'],true)['wallet']['USD']['used']==='20','original free/used/total wallet values survive');
    P::observe($dir,['time'=>$now,'accounts'=>[$a]]);P::observe($dir,['time'=>$at,'accounts'=>[$a]]);
    check(history($observed,$liveScope)===$all,'duplicate and older observations remain idempotent');
    $paper=$a;$paper['mode']='paper';$paper['simulation']='new';P::observe($dir,['time'=>$now,'accounts'=>[$paper]]);
    check(count(history($observed,json_encode(['paper','same','new'])))===1 && history($observed,$liveScope)===$all,
        'live accounts and paper simulations with reused IDs remain independent');
    $incomplete=$a;$incomplete['wallet'][0]['total']='999';P::observe($dir,['time'=>$now+1,'accounts'=>[$incomplete],'warnings'=>['snapshot_truncated']]);
    check(history($observed,$liveScope)===$all,'truncated operational snapshot cannot replace valuation evidence');

    $a['markets']=[['symbol'=>'USD/CAD','current'=>'1.333333333333333333333333','period_ms'=>86400000,'at'=>$now+60000]];
    P::observe($dir,['time'=>$now+60000,'accounts'=>[$a]]);
    check(count(history($observed,$liveScope))===3 && count(history($observed,$liveScope,0,PHP_INT_MAX,true))===4,
        'new current price inside a sampling bucket remains visible without fabricating a historical sample');
    P::compact($dir,$now+60000);
    $a['wallet'][0]['free']='70';$a['wallet'][0]['used']='30';
    P::observe($dir,['time'=>$now+120000,'accounts'=>[$a]]);
    $pair=history($observed,$liveScope,$now+60000,$now+120001);
    check(count($pair)===2 && array_column($pair,'event')===[1,1],
        'wallet change materializes an unsampled current observation and its after-event pair atomically');
    check(json_decode($pair[0]['payload'],true)['markets']['USD/CAD'][0]==='1.333333333333333333333333',
        'before-event historical price retains its full decimal precision');
    $edges=raw($root.'/edges.sqlite');
    seed($edges,'edge',$at,payload('0.123456789012345678901234'),1,null);
    seed($edges,'edge',$at+1,payload('0'),0,0.0);
    $edgeBefore=history($edges,'edge');V::compact($edges,$now);
    check(history($edges,'edge')===$edgeBefore,'archival preserves decimal payloads, explicit null prices and floating-point zero exactly');

    require __DIR__.'/valuation-report-fixture.php';
    valuationReportChecks($root.'/reports',$at,$now);

    $workerDir=$root.'/worker';Backup::ensureDirectory($workerDir);$wd=raw($workerDir.'/valuations.sqlite');
    seed($wd,'worker',$at,payload());Paths::atomicStatusJson($workerDir.'/background-budget.json',['at'=>time(),'level'=>'reduced','budget'=>1]);
    [$code,$out,$err]=worker($workerDir,$now);
    check($code===0 && $out==='' && count(table($wd,'valuation_archives'))===0,'host resource pressure defers background valuation archival');
    unlink($workerDir.'/background-budget.json');[$code,$out,$err]=worker($workerDir,$now);
    check($code===0 && $out==='' && count(table($wd,'valuation_archives'))===1,'ordinary valuation worker runs one bounded pass without the hourly flag: '.$out.$err);
    seed($wd,'manual',$at+1,payload());$lock=(new Paths(new Config(['data_dir'=>$workerDir])))->acquireLock();
    try { [$code]=cli(['valuation-compact','--data-dir='.$workerDir]);check($code!==0,'manual compaction respects the running instance lock'); }
    finally { flock($lock,LOCK_UN);fclose($lock); }
    [$code,$out,$err]=cli(['valuation-compact','--data-dir='.$workerDir]);
    check($code===0 && json_decode($out,true)['archived']===1,'manual compaction reports a bounded archival batch');
    check(P::compact($root.'/absent',$now)['archived']===0 && !file_exists($root.'/absent/valuations.sqlite'),'maintenance never creates a missing valuation store');
    foreach([$db,$protected,$wide,$legacy,$observed,$wd] as $connection) {
        check($connection->query('PRAGMA integrity_check')->fetchColumn()==='ok','valuation database integrity passes');
    }
} finally {
    unset($db,$protected,$wide,$legacy,$read,$stream,$observed,$wd,$badInstall,$edges,$connection);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m6-valuation-archive','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
