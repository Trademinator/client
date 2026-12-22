<?php
declare(strict_types=1);
require_once __DIR__.'/schema-fixture.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,HistoryIndex,Backup};
use Trademinator\Client\M3\Numbers;
$checks=0;
function check(bool $ok,string $message):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo "PASS $message\n"; }
$root=sys_get_temp_dir().'/tm-schema10-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');$l=new Ledger($db);$id=$l->createAccount('fixture','History index',null,['USD'=>'100']);$market=$l->registerMarket($id,'ETH/USD','ETH','USD');
    for($i=0;$i<130;$i++) {
        $l->recordOrder(['account_id'=>$id,'market_id'=>$market,'exchange_order_id'=>'order-'.$i,'side'=>'BUY','quantity'=>'1','price'=>'1','status'=>'cancelled',
            'occurred_at'=>Numbers::iso(1000+$i),'metadata'=>['m3'=>['fills'=>['alpha'=>['id'=>'alpha','timestamp'=>2000+$i],'beta'=>['id'=>'beta','timestamp'=>3000+$i]]]]]);
    }
    $before=$l->accountSnapshot($id);unset($l,$db);
    $p=new PDO('sqlite:'.$root.'/client.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    dropAccountingSchema13($p);$p->exec('DROP TRIGGER order_history_INSERT; DROP TRIGGER order_history_UPDATE; DROP TRIGGER order_history_DELETE;
        DROP TABLE order_history_index; DROP TABLE order_history_fills; DROP TABLE order_history_cursor; DROP TABLE IF EXISTS order_observations; DROP INDEX IF EXISTS allocations_market; DROP INDEX IF EXISTS orders_account_side_time; DROP INDEX IF EXISTS orders_market_side_time; DROP INDEX IF EXISTS orders_market_filled_time; DROP INDEX IF EXISTS operations_account_kind; DROP INDEX IF EXISTS orders_open_market; DROP TABLE checkpoint_nodes; DROP INDEX IF EXISTS checkpoint_archive_legacy; DROP INDEX IF EXISTS orders_checkpoint_quote; DROP INDEX IF EXISTS orders_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_quote; DROP INDEX IF EXISTS operations_checkpoint_debits; DROP INDEX IF EXISTS operations_checkpoint_lots;DELETE FROM schema_migrations WHERE version>=10');
    check(Database::schemaVersion($p)===9,'migration starts from genuine schema nine');$p=null;
    mkdir($root.'/fault',0700);copy($root.'/client.sqlite',$root.'/fault/client.sqlite');
    $fault=new PDO('sqlite:'.$root.'/fault/client.sqlite');$fault->exec("CREATE TRIGGER fail_ten BEFORE INSERT ON schema_migrations WHEN NEW.version=10 BEGIN SELECT RAISE(ABORT,'fixture');END");$fault=null;
    $failed=false;try { new Database($root.'/fault/client.sqlite'); } catch(Throwable) { $failed=true; }
    $fault=new PDO('sqlite:'.$root.'/fault/client.sqlite');
    check($failed && Database::schemaVersion($fault)===9,'failed migration rolls back reporting tables and version');$fault=null;
    $db=new Database($root.'/client.sqlite');$l=new Ledger($db);$p=$db->pdo();
    check(Database::schemaVersion($p)===Database::SCHEMA_VERSION && $l->accountSnapshot($id)===$before,'schema ten preserves all financial evidence');
    check((int)$p->query('SELECT COUNT(*) FROM order_history_index')->fetchColumn()===64 && !HistoryIndex::ready($p),'startup backfills at most 64 historical orders');
    check((int)$p->query('SELECT COUNT(*) FROM order_history_fills')->fetchColumn()===128,'text trade keys retain every distinct fill');
    $old=$p->query('SELECT after_row FROM order_history_cursor')->fetchColumn();
    try { $db->transaction(function()use($p):void { HistoryIndex::maintain($p);throw new RuntimeException('rollback'); }); } catch(RuntimeException) {}
    check($p->query('SELECT after_row FROM order_history_cursor')->fetchColumn()===$old
        && (int)$p->query('SELECT COUNT(*) FROM order_history_index')->fetchColumn()===64,'index backfill and cursor roll back atomically');
    for($i=0;$i<3;$i++) { $db->transaction(fn()=>HistoryIndex::maintain($p)); }
    check(HistoryIndex::ready($p) && (int)$p->query('SELECT COUNT(*) FROM order_history_index')->fetchColumn()===130,'bounded passes complete the legacy index');
    $row=$p->query('SELECT id,metadata_json FROM orders LIMIT 1')->fetch(PDO::FETCH_ASSOC);$meta=json_decode($row['metadata_json'],true);$meta['m3']['fills']['alpha']['timestamp']=999999;
    $p->prepare('UPDATE orders SET metadata_json=? WHERE id=?')->execute([json_encode($meta),$row['id']]);
    $q=$p->prepare('SELECT last_ms FROM order_history_index WHERE order_id=?');$q->execute([$row['id']]);check((int)$q->fetchColumn()===999999,'late fill correction immediately updates the reporting index');$q->closeCursor();
    $p->prepare('DELETE FROM orders WHERE id=?')->execute([$row['id']]);
    $q=$p->prepare('SELECT COUNT(*) FROM order_history_fills WHERE order_id=?');$q->execute([$row['id']]);check((int)$q->fetchColumn()===0,'removed financial rows cannot leave phantom reporting events');$q->closeCursor();
    check($db->integrityCheck()['ok'],'schema ten integrity and foreign keys pass');
} finally {
    unset($q,$p,$l,$db,$fault);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f) { $f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname()); }rmdir($root);
}
echo json_encode(['suite'=>'m1-schema10','checks'=>$checks,'status'=>'passed']).PHP_EOL;
