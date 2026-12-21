<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Database,HardPoints,Ledger};
use Trademinator\Client\M5\{CycleArchive,Journal};
use Trademinator\Client\M6\OrderHistory;

$checks=0;
function check(bool $ok,string $label):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($label); }echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $fn,string $label):void { try { $fn(); } catch(Throwable) { check(true,$label);return; }check(false,$label); }
function pages(array $orders):array {
    $pages=[[]];$size=0;$index=0;
    foreach ($orders as $o) {
        $bytes=strlen(json_encode($o,JSON_THROW_ON_ERROR))+1;
        if ($size+$bytes>400000 || count($pages[$index])>=20) { ++$index;$size=0;$pages[$index]=[]; }
        $pages[$index][]=$o;$size+=$bytes;
    }return $pages;
}
function corruptFor(PDO $db,array $scope,string $id):array {
    $q=$db->prepare('SELECT b.* FROM cycle_archive_orders i JOIN cycle_event_archives b ON b.id=i.archive_id
        WHERE i.account_id=? AND i.exchange=? AND i.symbol=? AND i.order_id=? LIMIT 1');
    $q->execute([...array_values($scope),$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if (!$row) { throw new RuntimeException('Missing archive fixture.'); }
    $db->prepare("UPDATE cycle_event_archives SET payload=X'00' WHERE id=?")->execute([$row['id']]);return $row;
}
function restoreBlock(PDO $db,array $row):void {
    $q=$db->prepare('UPDATE cycle_event_archives SET payload=? WHERE id=?');$q->bindValue(1,$row['payload'],PDO::PARAM_LOB);
    $q->bindValue(2,$row['id'],PDO::PARAM_INT);$q->execute();
}
$root=sys_get_temp_dir().'/tm-cycle-history-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $database=new Database($root.'/client.sqlite');$db=$database->pdo();$ledger=new Ledger($database);
    $account=$ledger->createAccount('bitso','Cycle history',null,['USD'=>'100']);$market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $hard=new HardPoints($database,$root);$hard->createT0($account,true);
    $scope=['account_id'=>$account,'exchange'=>'bitso','symbol'=>'BTC/USD'];
    $j=new Journal($root.'/live');$journal=new PDO('sqlite:'.$root.'/live/live-orders.sqlite',null,null,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    for ($i=1;$i<=45;++$i) {
        $id='order-'.$i;$at=1700000000000+$i*1000;
        $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>$id,'side'=>'BUY',
            'quantity'=>'1','price'=>'10','status'=>'cancelled','occurred_at'=>gmdate('c',intdiv($at,1000)),'updated_at'=>gmdate('c',intdiv($at,1000))]);
        $j->remember($scope,$id,['role'=>'main','side'=>'buy','price'=>'10'],null,null,$at+60000);
        $j->mark($scope,$i,'reconciling',[$id],$at);$j->mark($scope,$i,'complete',[$id],$at+1);
    }
    $args=['mode'=>'live','account'=>$account,'symbol'=>'BTC/USD'];
    $eager=iterator_to_array(OrderHistory::stream($db,$root,['_details'=>true]+$args,false),false);$expected=pages($eager);
    check(count($expected)===3 && array_column($expected[0],'id')===array_map(fn($i)=>'order-'.$i,range(45,26)),'fixture has three deterministic newest-first pages');
    foreach ($expected as $number=>$orders) {
        $page=OrderHistory::page($db,$root,['page'=>$number]+$args,false);
        check($page['orders']===$orders && $page['more']===($number<count($expected)-1),'deferred page '.$number.' matches the complete eager timeline projection');
    }
    $q=$journal->query('EXPLAIN QUERY PLAN SELECT archive_id FROM cycle_archive_orders WHERE account_id="a" AND exchange="bitso" AND symbol="BTC/USD" AND order_id="one"');
    check(str_contains(json_encode($q->fetchAll()),'SEARCH'),'archive lookup uses an order-scoped index');
    $damaged=corruptFor($journal,$scope,'order-44');
    check(OrderHistory::page($db,$root,['page'=>1]+$args,false)['orders']===$expected[1],
        'later pages never decode an earlier page archived payload');
    check(OrderHistory::page($db,$root,['order'=>'order-1']+$args,false)['orders']===[$expected[2][4]],
        'an exact order request never decodes an unrelated archived payload');
    rejects(fn()=>OrderHistory::page($db,$root,$args,false),'a damaged displayed timeline fails instead of silently omitting history');
    restoreBlock($journal,$damaged);
    $one=OrderHistory::page($db,$root,['order'=>'order-1']+$args,false);
    check(count($one['orders'])===1 && count(array_filter($one['orders'][0]['events'],fn($e)=>$e['origin']==='client'))===2,
        'single-order lookup returns all archived client events');

    // The same exchange order ID in another wallet/symbol must not select these blocks.
    $foreign=['account_id'=>'another-account']+$scope;
    $j->mark($foreign,1,'complete',['order-1'],1);$j->mark($foreign,2,'complete',[],2);
    $foreignBlock=corruptFor($journal,$foreign,'order-1');
    check(OrderHistory::page($db,$root,['order'=>'order-1']+$args,false)===$one,'unrelated account archive corruption does not enter an order lookup');
    restoreBlock($journal,$foreignBlock);

    // Fill three order timelines enough to cross the existing 400 kB boundary before 20 orders.
    $insert=$journal->prepare('INSERT INTO market_cycle_events(account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms) VALUES(?,?,?,?,?,?,?)');
    $journal->beginTransaction();
    foreach ([45,44,43] as $order) {
        for ($i=0;$i<2300;++$i) {
            $row=$scope+['slot'=>45,'phase'=>'awaiting_evaluation','exchange_ids'=>json_encode(['order-'.$order]),'updated_at_ms'=>1700001000000+$i];
            $insert->execute(array_values($row));$row['sequence']=(int)$journal->lastInsertId();CycleArchive::index($journal,$row);
        }
    }
    $journal->commit();
    $eager=iterator_to_array(OrderHistory::stream($db,$root,['_details'=>true]+$args,false),false);$expected=pages($eager);
    check(count($expected[0])<20,'large complete timelines exercise byte-limited pagination');
    foreach ($expected as $number=>$orders) {
        $page=OrderHistory::page($db,$root,['page'=>$number]+$args,false);
        check($page['orders']===$orders && $page['more']===($number<count($expected)-1),'byte-boundary page '.$number.' preserves every event with no skipped or repeated orders');
    }
    $j->mark($scope,46,'complete',[],1700002000000);
    do { $pass=$j->compact(); } while ($pass['indexed'] || $pass['archived']);
    foreach ($expected as $number=>$orders) { check(OrderHistory::page($db,$root,['page'=>$number]+$args,false)['orders']===$orders,'compacting a large timeline preserves page '.$number.' exactly'); }
    $current=$j->state($scope);$before=$ledger->accountSnapshot($account);
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));$ledger->createCheckpoint($market);
    $candidate=$hard->proposeT1($account);$hard->promoteT1($account,$candidate['token']);
    $archived=OrderHistory::page($db,$root,['order'=>'order-1']+$args,false)['orders'][0];
    check($archived['archive']!==null && $archived['events']===$one['orders'][0]['events'],
        'orders moved to permanent financial hard points retain their complete journal timelines');
    check($j->state($scope)===$current && count($before['orders'])===45,'reporting and hard-point reads never alter the live recovery cycle');
    check($journal->query('PRAGMA integrity_check')->fetchColumn()==='ok','timeline indexing and archived reads leave the journal intact');
} finally {
    unset($db,$database,$ledger,$hard,$j,$journal,$q,$insert);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m6-cycle-history','checks'=>$checks,'status'=>'passed','network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
