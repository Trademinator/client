<?php
declare(strict_types=1);
require_once __DIR__.'/schema-fixture.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,CheckpointArchive,Database,HardPoints,Ledger};

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo 'PASS '.$message.PHP_EOL;
}
function raw(string $path):PDO {
    return new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
function legacy(string $path,string $account):void {
    $pdo=raw($path);$rows=CheckpointArchive::history($pdo,$account);$pdo->beginTransaction();
    $pdo->exec('DELETE FROM checkpoints');
    foreach ($rows as $row) {
        $pdo->prepare('INSERT INTO checkpoints('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
    }
    dropAccountingSchema13($pdo);$pdo->exec('DROP TRIGGER IF EXISTS order_history_INSERT; DROP TRIGGER IF EXISTS order_history_UPDATE; DROP TRIGGER IF EXISTS order_history_DELETE; DROP TABLE order_history_fills; DROP TABLE order_history_index; DROP TABLE order_history_cursor; DROP TABLE IF EXISTS order_observations; DROP INDEX IF EXISTS allocations_market; DROP INDEX IF EXISTS orders_account_side_time; DROP INDEX IF EXISTS orders_market_side_time; DROP INDEX IF EXISTS orders_market_filled_time; DROP INDEX IF EXISTS operations_account_kind; DROP INDEX IF EXISTS orders_open_market; DROP TABLE checkpoint_nodes; DROP INDEX IF EXISTS checkpoint_archive_legacy; DROP INDEX IF EXISTS orders_checkpoint_quote; DROP INDEX IF EXISTS orders_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_quote; DROP INDEX IF EXISTS operations_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_lots; DROP TABLE transfer_label_archive; DROP TABLE movement_review_archive; DROP INDEX transfer_labels_archivable; DROP INDEX movement_reviews_archivable');
    $pdo->exec('DROP TABLE checkpoint_archive');$pdo->exec('DELETE FROM schema_migrations WHERE version>=8');$pdo->commit();
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
}
$root=sys_get_temp_dir().'/tm-schema8-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('fixture','Schema seven',null,['USD'=>'100']);$market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    for ($i=0;$i<3;++$i) {
        $ledger->recordOperation(['account_id'=>$account,'market_id'=>$market,'exchange_operation_id'=>'deposit-'.$i,
            'kind'=>'deposit','currency'=>'BTC','amount'=>'1','price_basis'=>'0.123456789012345678901234']);
        $ledger->reconcileAccount($account,$ledger->expectedBalances($account));$ledger->createCheckpoint($market);
    }
    $hard=new HardPoints($db,$root);$t0=$hard->createT0($account,true);$before=$ledger->accountSnapshot($account);
    // Construct the exact pre-upgrade representation, including a permanent schema-7 hard point.
    $oldHistory=$hard->verify($account,$t0['id'])['snapshot']['checkpoints'];
    legacy($t0['path'].'/archive.sqlite',$account);
    $manifest=Backup::readJson($t0['path'].'/manifest.json');$manifest['archive']=Backup::verifySnapshot($t0['path'].'/archive.sqlite');
    Backup::atomicJson($t0['path'].'/manifest.json',$manifest);
    unset($ledger,$hard,$db);gc_collect_cycles();legacy($root.'/client.sqlite',$account);
    $pdo=raw($root.'/client.sqlite');$migrations=$pdo->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();
    check(Database::schemaVersion($pdo)===7 && CheckpointArchive::history($pdo,$account)===$before['checkpoints'],'legacy schema-7 history reads without mutating its representation');
    $pdo=null;Backup::ensureDirectory($root.'/fault');copy($root.'/client.sqlite',$root.'/fault/client.sqlite');
    $pdo=raw($root.'/fault/client.sqlite');$pdo->exec("CREATE TRIGGER fail_v8 BEFORE INSERT ON schema_migrations WHEN NEW.version=8 BEGIN SELECT RAISE(ABORT,'migration fault'); END");$pdo=null;
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    check(Database::schemaVersion($db->pdo())===Database::SCHEMA_VERSION && $ledger->accountSnapshot($account)===$before,'schema-8 migration preserves financial history, checkpoints, annotations and revisions');
    check((int)$db->pdo()->query('SELECT COUNT(*) FROM checkpoint_archive')->fetchColumn()===0,'migration is additive and leaves legacy backlog for bounded maintenance');
    check($db->pdo()->query('SELECT * FROM schema_migrations WHERE version<8 ORDER BY version')->fetchAll()===$migrations,'migration preserves previous migration timestamps');
    $backups=(new Backup($db,$root))->list('pre-migration');
    check(count($backups)===1 && Backup::verifySnapshot($backups[0]['path'])['schema_version']===7,'a fully verified schema-7 recovery copy exists before migration');
    $pdo=raw($backups[0]['path']);check(CheckpointArchive::history($pdo,$account)===$before['checkpoints'],'pre-migration backup retains every original checkpoint');$pdo=null;
    $failed=false;try { new Database($root.'/fault/client.sqlite'); } catch (Throwable) { $failed=true; }
    $pdo=raw($root.'/fault/client.sqlite');
    check($failed && Database::schemaVersion($pdo)===7 && $pdo->query("SELECT name FROM sqlite_master WHERE name='checkpoint_archive'")->fetchColumn()===false,'failed migration rolls back table creation and schema version');
    check(CheckpointArchive::history($pdo,$account)===$before['checkpoints'] && $pdo->query('PRAGMA foreign_key_check')->fetchAll()===[],'failed migration leaves all checkpoint rows and foreign keys intact');$pdo=null;
    $recovered=new Database($root.'/restored/client.sqlite');$restorer=new HardPoints($recovered,$root);
    $restorer->restore($account,$t0['id'],true);$restored=new Ledger($recovered);
    check($restored->checkpointHistory($account)===$oldHistory && $restored->expectedBalances($account)===$ledger->expectedBalances($account),'old schema-7 permanent hard points restore all historical checkpoints and exact balances');
    check(!$restored->accountState($account)['reconciled'] && $recovered->integrityCheck()['ok'],'old hard-point restore requires fresh readiness checks and passes integrity checks');
    (new CheckpointArchive($db))->compact($account);
    $backup=(new Backup($db,$root))->create('manual');$pdo=raw($backup['path']);
    check(CheckpointArchive::history($pdo,$account)===$before['checkpoints'] && Database::schemaVersion($pdo)===Database::SCHEMA_VERSION,'whole-database backups include compacted payloads and full history');$pdo=null;
    unset($ledger,$db);gc_collect_cycles();$db=new Database($root.'/client.sqlite');
    check(count((new Backup($db,$root))->list('pre-migration'))===1 && (new Ledger($db))->checkpointHistory($account)===$before['checkpoints'],'restart neither repeats migration nor loses archived checkpoints');
} finally {
    unset($pdo,$db,$ledger,$hard,$recovered,$restorer,$restored);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m1-schema8','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
