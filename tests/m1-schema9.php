<?php
declare(strict_types=1);
require_once __DIR__.'/schema-fixture.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\ReviewArchive;
$checks=0;
function check(bool $ok,string $message):void {
    global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo 'PASS '.$message.PHP_EOL;
}
function raw(string $path):PDO {
    return new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
$root=sys_get_temp_dir().'/tm-schema9-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('fixture','Schema eight',null,['USD'=>'100']);
    $market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');$ledger->reconcileAccount($account,['USD'=>'100']);$ledger->createCheckpoint($market);
    $id=hash('sha256',json_encode([$account,'deposit:fixture']));
    $db->pdo()->prepare("INSERT INTO transfer_labels VALUES(?,?,?,'deposit','USD','10',?,'fingerprint','user_deposit','explained','ndax_receipt_origin_unknown','{}',?,?)")
        ->execute([$id,$account,'deposit:fixture',gmdate('c'),gmdate('c'),gmdate('c')]);
    $before=$ledger->accountSnapshot($account,true);unset($ledger,$db);gc_collect_cycles();
    $pdo=raw($root.'/client.sqlite');
    dropAccountingSchema13($pdo);$pdo->exec('DROP TRIGGER IF EXISTS order_history_INSERT; DROP TRIGGER IF EXISTS order_history_UPDATE; DROP TRIGGER IF EXISTS order_history_DELETE; DROP TABLE order_history_fills; DROP TABLE order_history_index; DROP TABLE order_history_cursor; DROP TABLE IF EXISTS order_observations; DROP INDEX IF EXISTS allocations_market; DROP INDEX IF EXISTS orders_account_side_time; DROP INDEX IF EXISTS orders_market_side_time; DROP INDEX IF EXISTS orders_market_filled_time; DROP INDEX IF EXISTS operations_account_kind; DROP INDEX IF EXISTS orders_open_market; DROP TABLE checkpoint_nodes; DROP INDEX IF EXISTS checkpoint_archive_legacy; DROP INDEX IF EXISTS orders_checkpoint_quote; DROP INDEX IF EXISTS orders_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_quote; DROP INDEX IF EXISTS operations_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_lots; DROP TABLE transfer_label_archive; DROP TABLE movement_review_archive; DROP INDEX transfer_labels_archivable; DROP INDEX movement_reviews_archivable; DELETE FROM schema_migrations WHERE version>=9; PRAGMA wal_checkpoint(TRUNCATE)');
    $migrations=$pdo->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();
    check(Database::schemaVersion($pdo)===8,'fixture has the exact prior schema');
    check(ReviewArchive::history($pdo,'transfer_labels',$account)===$before['transfer_labels'],'legacy immutable review history reads without migration');
    $pdo=null;$failed=false;
    try { ReviewArchive::maintain($root); } catch(Throwable) { $failed=true; }
    $pdo=raw($root.'/client.sqlite');
    check($failed && Database::schemaVersion($pdo)===8,'background maintenance refuses to migrate an older running ledger');
    $pdo=null;Backup::ensureDirectory($root.'/fault');copy($root.'/client.sqlite',$root.'/fault/client.sqlite');
    $pdo=raw($root.'/fault/client.sqlite');$pdo->exec("CREATE TRIGGER fail_v9 BEFORE INSERT ON schema_migrations WHEN NEW.version=9 BEGIN SELECT RAISE(ABORT,'migration fault'); END");$pdo=null;
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    check(Database::schemaVersion($db->pdo())===Database::SCHEMA_VERSION && $ledger->accountSnapshot($account,true)===$before,'schema-9 migration preserves financial and review evidence exactly');
    check($db->pdo()->query('SELECT * FROM schema_migrations WHERE version<9 ORDER BY version')->fetchAll()===$migrations,'original migration timestamps remain intact');
    check((int)$db->pdo()->query('SELECT COUNT(*) FROM transfer_label_archive')->fetchColumn()===0,'migration leaves backlog for bounded maintenance');
    $copies=(new Backup($db,$root))->list('pre-migration');
    check(count($copies)===1 && Backup::verifySnapshot($copies[0]['path'])['schema_version']===8,'verified recovery backup precedes migration');
    $pdo=raw($copies[0]['path']);$hash=hash_file('sha256',$copies[0]['path']);
    check(ReviewArchive::history($pdo,'transfer_labels',$account)===$before['transfer_labels'] && hash_file('sha256',$copies[0]['path'])===$hash,
        'pre-upgrade snapshot remains readable and immutable');$pdo=null;
    $failed=false;try { new Database($root.'/fault/client.sqlite'); } catch(Throwable) { $failed=true; }
    $pdo=raw($root.'/fault/client.sqlite');
    check($failed && Database::schemaVersion($pdo)===8 && !$pdo->query("SELECT 1 FROM sqlite_master WHERE name='transfer_label_archive'")->fetchColumn(),
        'failed migration rolls back new tables, indexes and schema version');
    check(ReviewArchive::history($pdo,'transfer_labels',$account)===$before['transfer_labels'],'failed migration retains every original review');$pdo=null;
    (new ReviewArchive($db))->compact($account);unset($db,$ledger);gc_collect_cycles();
    $db=new Database($root.'/client.sqlite');
    check(count((new Backup($db,$root))->list('pre-migration'))===1 && (new Ledger($db))->accountSnapshot($account,true)===$before,
        'reopening neither repeats migration nor changes archived evidence');
    check($db->integrityCheck()['ok'],'schema-9 foreign keys and integrity checks pass');
} finally { unset($pdo,$db,$ledger);gc_collect_cycles();Backup::removeTree($root); }
echo json_encode(['suite'=>'m1-schema9','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
