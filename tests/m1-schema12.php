<?php
declare(strict_types=1);
require_once __DIR__.'/schema-fixture.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,Backup,OrderObservations};
function check(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}echo "PASS $message\n";}
$root=sys_get_temp_dir().'/tm-schema12-'.bin2hex(random_bytes(6));mkdir($root,0700);
try{
 $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Migration',null,['USD'=>'100']);$market=$ledger->registerMarket($id,'BTC/USD','BTC','USD');
 $order=['account_id'=>$id,'market_id'=>$market,'exchange_order_id'=>'legacy','side'=>'BUY','quantity'=>'1','price'=>'1','status'=>'open','occurred_at'=>'2026-01-01T00:00:00Z'];$ledger->recordOrder($order);$before=$ledger->accountSnapshot($id);unset($ledger,$db);
 $pdo=new PDO('sqlite:'.$root.'/client.sqlite');dropAccountingSchema13($pdo);$pdo->exec('DROP TABLE order_observations;DROP INDEX allocations_market;DROP INDEX orders_account_side_time;DROP INDEX orders_market_side_time;DROP INDEX orders_market_filled_time;DROP INDEX operations_account_kind;DROP INDEX orders_open_market;DELETE FROM schema_migrations WHERE version>=12');unset($pdo);
 mkdir($root.'/fault');copy($root.'/client.sqlite',$root.'/fault/client.sqlite');
 $pdo=new PDO('sqlite:'.$root.'/fault/client.sqlite');$pdo->exec("CREATE TRIGGER fail_twelve BEFORE INSERT ON schema_migrations WHEN NEW.version=12 BEGIN SELECT RAISE(ABORT,'fixture');END");unset($pdo);
 $failed=false;try{new Database($root.'/fault/client.sqlite');}catch(Throwable){$failed=true;}
 $pdo=new PDO('sqlite:'.$root.'/fault/client.sqlite');check($failed && Database::schemaVersion($pdo)===11 && !$pdo->query("SELECT 1 FROM sqlite_master WHERE name='order_observations'")->fetchColumn(),'failed schema 12 migration rolls back table, indexes and version');unset($pdo);
 $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
 check(Database::schemaVersion($db->pdo())===Database::SCHEMA_VERSION && $ledger->accountSnapshot($id)===$before,'schema 11 migration preserves the complete logical snapshot');
 $backups=(new Backup($db,$root))->list('pre-migration');check(count($backups)>=1,'migration creates a fully verified recovery backup');
 $order['price']='2';$ledger->recordOrder($order);$row=$db->pdo()->query('SELECT * FROM orders')->fetch(PDO::FETCH_ASSOC);
 check(count(OrderObservations::all($db->pdo(),$row))===2,'first post-migration update preserves legacy observations');
 $db->pdo()->exec('ALTER TABLE order_observations RENAME COLUMN payload TO damaged');unset($ledger,$db);
 $failed=false;try{new Database($root.'/client.sqlite');}catch(Throwable){$failed=true;}check($failed,'incomplete normalized evidence schema is rejected');
}finally{
 unset($ledger,$db,$pdo);$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
