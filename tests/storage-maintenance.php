<?php
declare(strict_types=1);
require_once __DIR__.'/schema-fixture.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{CheckpointTree,Database,Ledger,CheckpointArchive,SqliteMaintenance};
use Trademinator\Client\M4\Archive;
function check(bool $ok,string $message):void { if (!$ok) { throw new RuntimeException($message); }echo "PASS $message\n"; }
function rejects(callable $f,string $label):void { try { $f(); } catch(Throwable) { check(true,$label);return; }throw new RuntimeException($label); }
$root=sys_get_temp_dir().'/tm-storage-'.bin2hex(random_bytes(8));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');$pdo=$db->pdo();$ledger=new Ledger($db);
    $account=$ledger->createAccount('fixture','Storage',null,['USD'=>'100']);$market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $ledger->reconcileAccount($account,['USD'=>'100']);$ledger->createCheckpoint($market);
    $before=$ledger->accountSnapshot($account);unset($ledger,$db,$pdo);
    $pdo=new PDO('sqlite:'.$root.'/client.sqlite');dropAccountingSchema13($pdo);$pdo->exec('DROP TABLE IF EXISTS order_observations; DROP INDEX IF EXISTS allocations_market; DROP INDEX IF EXISTS orders_account_side_time; DROP INDEX IF EXISTS orders_market_side_time; DROP INDEX IF EXISTS orders_market_filled_time; DROP INDEX IF EXISTS operations_account_kind; DROP INDEX IF EXISTS orders_open_market; DROP TABLE checkpoint_nodes; DROP INDEX IF EXISTS checkpoint_archive_legacy; DROP INDEX IF EXISTS orders_checkpoint_quote; DROP INDEX IF EXISTS orders_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_quote; DROP INDEX IF EXISTS operations_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_lots; DELETE FROM schema_migrations WHERE version>=11');$pdo=null;
    $fault=new PDO('sqlite:'.$root.'/client.sqlite');
    $fault->exec("CREATE TRIGGER fail_eleven BEFORE INSERT ON schema_migrations WHEN NEW.version=11 BEGIN SELECT RAISE(ABORT,'injected'); END");$fault=null;
    rejects(fn()=>new Database($root.'/client.sqlite'),'schema 11 migration failure rolls back');
    $fault=new PDO('sqlite:'.$root.'/client.sqlite');
    check(Database::schemaVersion($fault)===10,'failed schema 11 migration leaves schema 10 intact');
    $fault->exec('DROP TRIGGER fail_eleven');$fault=null;
    $db=new Database($root.'/client.sqlite');$pdo=$db->pdo();$ledger=new Ledger($db);
    check(Database::schemaVersion($pdo)===Database::SCHEMA_VERSION && $ledger->accountSnapshot($account)===$before,'schema 10 migration preserves the exact logical snapshot');
    $ids=[];$roots=[];$expected=[];$raw=0;$half=0;
    for ($i=0;$i<160;$i++) {
        for($j=0;$j<20;$j++) { $ids[]=hash('sha256','id-'.$i.'-'.$j); }
        $json=json_encode(['revision'=>$i,'refs'=>$ids,'lots'=>array_reverse(array_slice($ids,-40))],JSON_THROW_ON_ERROR);
        $roots[]=CheckpointTree::save($pdo,$json,$account);$expected[]=$json;$raw+=strlen($json);
        if($i===79) { $half=(int)$pdo->query('SELECT SUM(length(payload)+64) FROM checkpoint_nodes')->fetchColumn(); }
    }
    foreach($roots as $i=>$r) { check(CheckpointTree::read($pdo,$r,$account)===$expected[$i],"independent exact reconstruction $i"); }
    $stored=(int)$pdo->query('SELECT SUM(length(payload)+64) FROM checkpoint_nodes')->fetchColumn();
    echo json_encode(['logical_bytes'=>$raw,'stored_node_bytes'=>$stored,'half_node_bytes'=>$half])."\n";
    check($stored<$raw/4 && $stored<$half*3,'growing checkpoint fixture shares history with subquadratic measured storage');
    $other=$ledger->createAccount('fixture','Other',null,['USD'=>'1']);
    rejects(fn()=>CheckpointTree::read($pdo,$roots[0],$other),'one account cannot read another account tree');
    CheckpointTree::save($pdo,$expected[0],$other);
    $pdo->prepare('DELETE FROM exchange_accounts WHERE id=?')->execute([$other]);
    check(CheckpointTree::read($pdo,$roots[0],$account)===$expected[0]
        && (int)$pdo->query("SELECT COUNT(*) FROM checkpoint_nodes WHERE account_id='".$other."'")->fetchColumn()===0,'account deletion removes only its own shared blocks');
    $count=(int)$pdo->query('SELECT COUNT(*) FROM checkpoint_nodes')->fetchColumn();
    rejects(fn()=>$db->transaction(function()use($pdo,$account):void { CheckpointTree::save($pdo,str_repeat('rollback',5000),$account);throw new RuntimeException('rollback'); }),'failed archive transaction rolls back nodes');
    check((int)$pdo->query('SELECT COUNT(*) FROM checkpoint_nodes')->fetchColumn()===$count,'rollback leaves no new nodes');
    $bad=CheckpointTree::save($pdo,'corruption fixture',$account);$pdo->prepare('UPDATE checkpoint_nodes SET payload=? WHERE digest=?')->execute(['bad',substr($bad,1)]);
    rejects(fn()=>CheckpointTree::read($pdo,$bad,$account),'corrupt shared node fails closed');
    // Convert a legacy compressed checkpoint and validate its original digest and row.
    $row=$pdo->query('SELECT * FROM checkpoints LIMIT 1')->fetch(PDO::FETCH_ASSOC);$json=json_encode($row,JSON_THROW_ON_ERROR);
    $q=$pdo->prepare('INSERT INTO checkpoint_archive VALUES(?,?,?,?,?,?)');
    foreach([$row['id'],$account,$market,$row['activity_revision']] as $i=>$v) { $q->bindValue($i+1,$v); }
    $q->bindValue(5,'Z'.gzdeflate($json),PDO::PARAM_LOB);$q->bindValue(6,hash('sha256',$json));$q->execute();$pdo->exec('DELETE FROM checkpoints');
    check((new CheckpointArchive($db))->repack()===1 && $ledger->checkpointHistory($account)===[$row],'legacy checkpoint repack is byte-exact');
    check((new CheckpointArchive($db))->repack()===0,'repack skips already converted roots');
    // A pinned reader prevents full checkpoint progress, without preventing writes or maintenance return.
    $writer=new PDO('sqlite:'.$root.'/wal.sqlite');$writer->exec('PRAGMA journal_mode=WAL; PRAGMA wal_autocheckpoint=0; CREATE TABLE t(v TEXT); INSERT INTO t VALUES(1)');
    SqliteMaintenance::configure($writer);$writer->exec('PRAGMA wal_autocheckpoint=0');
    $reader=new PDO('sqlite:'.$root.'/wal.sqlite');$reader->beginTransaction();$reader->query('SELECT * FROM t')->fetchAll();
    for($i=0;$i<12;$i++) { $writer->exec("INSERT INTO t VALUES('".str_repeat('x',8192)."')"); }
    $result=SqliteMaintenance::work($root.'/wal.sqlite');
    check($result['remaining_frames']>0 && $result['synchronous']===2,'pinned reader is reported and FULL is retained');
    $writer->exec("INSERT INTO t VALUES('after')");$reader->commit();
    $result=SqliteMaintenance::work($root.'/wal.sqlite',true);
    check($result['remaining_frames']===0 && $result['optimized'],'checkpoint catches up after the reader releases its snapshot');
    $result=SqliteMaintenance::work($root.'/wal.sqlite',false,true);
    check($result['busy']===0 && $result['wal_bytes_after']===0,'explicit idle truncation reclaims WAL allocation');
    rejects(fn()=>SqliteMaintenance::work($root.'/absent.sqlite'),'maintenance never creates a missing database');
    // Oversized archive records retain exact bytes; only one oversized item moves per pass.
    $paper=new PDO('sqlite:'.$root.'/paper.sqlite');$paper->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $paper->exec('CREATE TABLE runs(id TEXT PRIMARY KEY,config TEXT,state TEXT); CREATE TABLE events(run_id TEXT,sequence INTEGER,id TEXT,digest TEXT,payload TEXT)');Archive::install($paper);
    $state=['orders'=>[],'pending'=>[],'lots'=>[],'fills'=>[],'decisions'=>[],'gaps'=>[],'sequence'=>13000];
    for($i=0;$i<130;$i++) { $state['gaps'][]=['symbol'=>'BTC/USD','data'=>$i<2?str_repeat((string)$i,5*1024*1024):'small']; }
    $original=$state;$paper->prepare('INSERT INTO runs VALUES(?,?,?)')->execute(['run','{}',json_encode($state)]);
    $payload=json_encode(['id'=>'large','padding'=>str_repeat('e',5*1024*1024)]);$digest=hash('sha256',$payload);
    $paper->prepare('INSERT INTO events VALUES(?,?,?,?,?)')->execute(['run',1,'large',$digest,$payload]);
    for($i=0;$i<3;$i++) {
        $paper->beginTransaction();$state=Archive::compact($paper,'run',$state);$paper->prepare('UPDATE runs SET state=?')->execute([json_encode($state)]);$paper->commit();
        if($i===0) { check(count($state['gaps'])===129,'one oversized state record moves alone'); }
    }
    check(Archive::statistics($paper,'run')['active_state_bytes']>0,'paper telemetry reads the selected run');
    check(Archive::read($paper,'run')['state']===$original,'oversized state reconstructs exactly with original order');
    $archived=$paper->query('SELECT * FROM archived_events')->fetch(PDO::FETCH_ASSOC);
    check($archived && Archive::unpack($archived['payload'],$archived['digest'])===$payload && (int)$paper->query('SELECT COUNT(*) FROM events')->fetchColumn()===0,'oversized event moves intact with duplicate identity and replay bytes');
    check((int)$pdo->query('PRAGMA synchronous')->fetchColumn()===2 && (int)$writer->query('PRAGMA synchronous')->fetchColumn()===2,'writer connections keep FULL durability');
    echo "PASS storage maintenance suite\n";
} finally {
    unset($q,$db,$pdo,$ledger,$paper,$reader,$writer);
    foreach(glob($root.'/*')?:[] as $p) { if(is_file($p)) { unlink($p); } }
    // Migration backup subdirectories are temporary test evidence.
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $p) { $p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname()); }rmdir($root);
}
