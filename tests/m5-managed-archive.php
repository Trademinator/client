<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Database,HardPoints,Ledger,Paths};
use Trademinator\Client\M3\{FinancialGeneration,Numbers};
use Trademinator\Client\M5\{Comptability,Journal,ManagedArchive};
use Trademinator\Client\M6\{Operations,OrderHistory};

$checks=0;
function check(bool $ok,string $label):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($label); }echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $fn,string $label):void { try { $fn(); } catch(Throwable) { check(true,$label);return; }check(false,$label); }
function raw(string $path):PDO { return new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); }
function remember(Journal $j,array $m,string $id,?string $parent=null):void {
    $j->remember($m,$id,['role'=>$parent===null?'main':'backup','side'=>'buy','price'=>'10'],$parent,'client-'.$id,1000);
}
function receipt(Journal $j,array $m,?array $ids=null):void {
    $scan=$j->closureCandidates($m);$terminal=[];
    foreach ($scan['rows'] as $row) { if ($ids===null || in_array($row['order_id'],$ids,true)) { $terminal[$row['order_id']]='cancelled'; } }
    $j->recordClosures($m,$scan,$terminal,2000,['revision'=>3,'generation'=>'fixture'],static function():void {});
}
function countRows(PDO $db,string $table):int { return (int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(); }
function snapshot(PDO $db):array {
    $out=[];foreach (['managed_orders','clustered_backups','managed_order_archives','managed_order_closures','managed_archive_cursors','market_cycles','market_cycle_events','cycle_archive_state','cycle_event_orders','cycle_event_archives','cycle_archive_orders'] as $table) {
        $out[$table]=$db->query('SELECT * FROM '.$table)->fetchAll();
    }return $out;
}
function passes(Journal $j,array $m,int $passes=8):int {
    $moved=0;for ($i=0;$i<$passes;++$i) { $n=$j->compactManaged($m)['archived'];check($n<=64,'maintenance batch respects its row bound');$moved+=$n; }return $moved;
}
function cli(string $root,array $m):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','managed-compact','--data-dir='.$root,
        '--account='.$m['account_id'],'--exchange='.$m['exchange'],'--symbol='.$m['symbol']],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($p),$out,$err];
}
$root=sys_get_temp_dir().'/tm-managed-'.bin2hex(random_bytes(5));Backup::ensureDirectory($root);
try {
    $m=['account_id'=>'account-a','exchange'=>'fixture','symbol'=>'XRP/USD'];
    $j=new Journal($root.'/unit/live');$db=raw($root.'/unit/live/live-orders.sqlite');
    remember($j,$m,'main');remember($j,$m,'backup','main');$j->cluster($m,'backup',true);
    remember($j,$m,'unknown');$identity=$j->identity($m,'backup');
    $j->mark($m,1,'complete',[],100);receipt($j,$m,['main','backup']);
    check(passes($j,$m)===2 && countRows($db,'managed_orders')===1,'only certified rows archive; Main waits until its active Backup has moved');
    check($j->identity($m,'backup')===$identity && $j->cluster($m,'backup'),'archived identity and cluster flag round-trip exactly');
    check(!$j->cluster($m,'main') && $j->identity($m,'missing')===null,'absent cluster and identity semantics remain unchanged');
    check($j->identity(['account_id'=>'other']+$m,'backup')===null && !$j->cluster(['symbol'=>'ETH/USD']+$m,'backup'),'archive lookup is account and market scoped');
    rejects(fn()=>remember($j,$m,'backup','main'),'remember rejects an exchange ID already in the archive');
    rejects(fn()=>$db->exec("INSERT OR IGNORE INTO managed_orders VALUES('account-a','fixture','XRP/USD','backup',NULL,'main',NULL,'buy','10',1)"),'SQLite reserves archived IDs even for INSERT OR IGNORE');
    $reopened=new Journal($root.'/unit/live');check($reopened->identity($m,'backup')===$identity,'restart preserves archived identities');
    $j->renew($m,'backup',9999);
    check(countRows($db,'managed_order_archives')===0 && $j->identity($m,'main')!==null && $j->identity($m,'backup')['expires_at_ms']===9999
        && $j->cluster($m,'backup') && countRows($db,'managed_order_closures')===0,'renewal atomically restores Backup and parent, preserving clustering and revoking receipts');
    remember($j,$m,'replacement');$j->reparent($m,'backup','replacement');
    check($j->identity($m,'backup')['parent_id']==='replacement','replacement reparents a restored Backup');
    $j->cluster($m,'orphan',true);check(passes($j,$m)===0 && $j->cluster($m,'orphan'),'orphan cluster markers and unproven rows are never pruned');

    // Current-cycle and unresolved older-cycle evidence survive even with valid receipts.
    $p=new Journal($root.'/protected/live');$pd=raw($root.'/protected/live/live-orders.sqlite');
    foreach (['current','recover','closed','unproven'] as $id) { remember($p,$m,$id); }
    $p->mark($m,1,'submitting_backup',['recover'],100);$p->mark($m,1,'uncertain',['recover'],101);
    $p->mark($m,2,'reconciling',['current'],200);$p->mark($m,2,'complete',[],201);
    receipt($p,$m,['current','recover','closed']);
    check(passes($p,$m)===1 && countRows($pd,'managed_orders')===3,'all references in the current slot and unresolved old slots stay active');
    check($p->backupInterrupted($m,1),'interrupted Backup recovery evidence remains usable');
    $p->mark($m,3,'uncertain',[],300);
    check(passes($p,$m)===0,'an uncertain market with unknown IDs defers the entire archival batch');
    $p->mark($m,3,'complete',[],301);
    check(passes($p,$m)===1 && $p->identity($m,'current')!==null && countRows($pd,'managed_orders')===2,'completed older cycles release their identities without losing lookup');
    $p->mark($m,4,'submitting_backup',['current'],400);
    check((int)$pd->query("SELECT COUNT(*) FROM managed_orders WHERE order_id='current'")->fetchColumn()===1,'a new recovery reference restores an archived identity before committing the fence');

    // Failure after archive insertion must roll back payload, marker, receipt, cursor and cycle together.
    $f=new Journal($root.'/failure/live');$fd=raw($root.'/failure/live/live-orders.sqlite');remember($f,$m,'fail');$f->cluster($m,'fail',true);
    $f->mark($m,1,'complete',[],1);receipt($f,$m);$f->compactManaged($m);$before=snapshot($fd);
    $fd->exec("CREATE TRIGGER fail_move BEFORE DELETE ON managed_orders BEGIN SELECT RAISE(ABORT,'injected failure'); END");
    rejects(fn()=>$f->mark($m,2,'complete',[],2),'injected deletion failure aborts the complete mark');
    check(snapshot($fd)===$before,'payload, receipt, marker, cursor and cycle all roll back atomically');
    $fd->exec('DROP TRIGGER fail_move');
    $reader=raw($root.'/failure/live/live-orders.sqlite');$reader->beginTransaction();$lookup=ManagedArchive::reader($reader);$old=$lookup($m,'fail');
    $f->compactManaged($m);
    check($lookup($m,'fail')===$old,'concurrent reader sees a consistent pre-move snapshot');$reader->rollBack();
    check($lookup($m,'fail')===$old && $f->cluster($m,'fail'),'subsequent reader sees the identical post-move identity');
    $saved=$fd->query('SELECT * FROM managed_order_archives')->fetch();$fd->exec("UPDATE managed_order_archives SET payload=X'00'");
    rejects(fn()=>$f->identity($m,'fail'),'corrupt requested identity fails closed');rejects(fn()=>$f->cluster($m,'fail'),'corrupt cluster metadata never silently disables retention checks');
    $save=$fd->prepare('UPDATE managed_order_archives SET payload=?');$save->bindValue(1,$saved['payload'],PDO::PARAM_LOB);$save->execute();
    $fd->exec("CREATE TRIGGER fail_restore BEFORE INSERT ON managed_orders BEGIN SELECT RAISE(ABORT,'restore failure'); END");$before=snapshot($fd);
    rejects(fn()=>$f->renew($m,'fail',3000),'failed restoration rejects renewal');check(snapshot($fd)===$before,'failed restoration leaves the archive and duplicate reservation intact');
    $fd->exec('DROP TRIGGER fail_restore');

    // A blocked prefix does not starve later orders; row and byte limits are independent.
    $b=new Journal($root.'/backlog/live');$bd=raw($root.'/backlog/live/live-orders.sqlite');$b->mark($m,1,'complete',[],1);
    for ($i=0;$i<180;++$i) { remember($b,$m,'row-'.$i); }
    for ($i=0;$i<4;++$i) { $scan=$b->closureCandidates($m);check(count($scan['rows'])<=64,'evidence capture scans at most 64 identities');$ids=array_filter(array_column($scan['rows'],'order_id'),fn($id)=>(int)substr($id,4)>=70);receipt($b,$m,array_values($ids)); }
    check(passes($b,$m,5)===110 && countRows($bd,'managed_orders')===70,'unproven first 70 records do not starve a later certified backlog');
    $huge=str_repeat('x',ManagedArchive::BYTES+1);$bd->prepare('UPDATE managed_orders SET client_id=? WHERE order_id=?')->execute([$huge,'row-0']);unset($huge);
    $scan=$b->closureCandidates($m);check(!in_array('row-0',array_column($scan['rows'],'order_id'),true),'oversized legacy records stay active without entering a PHP batch');
    [$exit,$out,$err]=cli($root.'/backlog',$m);check($exit===0 && isset(json_decode($out,true)['archived']),'offline scoped maintenance command succeeds: '.$err);
    $lock=(new Paths(new Config(['data_dir'=>$root.'/backlog'])))->acquireLock();
    try { [$exit]=cli($root.'/backlog',$m);check($exit!==0,'offline maintenance respects the daemon lock'); } finally { flock($lock,LOCK_UN);fclose($lock); }
    [$exit]=cli($root.'/empty',$m);check($exit===0 && !is_file($root.'/empty/live/live-orders.sqlite'),'paper-only instances do not acquire an invented journal');

    $guarded=new Journal($root.'/unindexed/live');$gd=raw($root.'/unindexed/live/live-orders.sqlite');
    remember($guarded,$m,'guarded');$guarded->mark($m,2,'complete',[],2000);receipt($guarded,$m);
    $gd->prepare('INSERT INTO market_cycle_events(account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms) VALUES(?,?,?,?,?,?,?)')
        ->execute([...array_values($m),1,'uncertain','["guarded"]',1000]);
    check($guarded->compactManaged($m)['archived']===0,'unindexed legacy recovery evidence defers managed archival without scanning history');
    $guarded->compact();check(passes($guarded,$m,2)===0 && countRows($gd,'managed_orders')===1,'indexed unresolved recovery evidence continues to protect its identity');

    // Byte-limited batches are bounded even when compression would make the result tiny.
    $wide=new Journal($root.'/wide/live');$wd=raw($root.'/wide/live/live-orders.sqlite');$wide->mark($m,1,'complete',[],1);
    for ($i=0;$i<55;++$i) { $wide->remember($m,'wide-'.str_pad((string)$i,3,'0',STR_PAD_LEFT),['role'=>'main','side'=>'buy','price'=>'10'],null,str_repeat('x',100000),1); }
    $scan=$wide->closureCandidates($m);check(count($scan['rows'])<55 && count($scan['rows'])>1,'raw byte budget limits evidence staging before the row cap');
    receipt($wide,$m);$pass=$wide->compactManaged($m)['archived'];
    $rawBytes=0;foreach ($wd->query('SELECT * FROM managed_order_archives') as $a) { $rawBytes+=strlen(json_encode(ManagedArchive::unpack($a),JSON_THROW_ON_ERROR)); }
    check($pass>0 && $pass<55 && $rawBytes<=ManagedArchive::BYTES,'compressed moves still enforce the raw 4 MiB transaction budget');
    $plan=$wd->query("EXPLAIN QUERY PLAN SELECT order_id FROM managed_orders WHERE account_id='a' AND exchange='fixture' AND symbol='XRP/USD' AND order_id>'last' ORDER BY order_id LIMIT 64")->fetchAll();
    check(str_contains(json_encode($plan),'SEARCH') && !str_contains(json_encode($plan),'TEMP B-TREE'),'candidate keyset scan uses the scoped primary key without sorting account history');
    $scan=$wide->closureCandidates($m);$before=snapshot($wd);$guards=0;
    rejects(fn()=>$wide->recordClosures($m,$scan,array_fill_keys(array_column($scan['rows'],'order_id'),'cancelled'),2000,
        ['revision'=>3,'generation'=>'fixture'],static function()use(&$guards):void { if (++$guards===2) { throw new RuntimeException('late generation drift'); } }),
        'generation guard can reject the receipt immediately before commit');
    check(snapshot($wd)===$before,'late generation drift rolls back receipts and evidence cursor');

    // Reporting can read a legacy journal without migrating it; migration itself does not archive data.
    Backup::ensureDirectory($root.'/legacy/live');$legacy=raw($root.'/legacy/live/live-orders.sqlite');
    $legacy->exec($db->query("SELECT sql FROM sqlite_master WHERE name='managed_orders'")->fetchColumn());
    $legacy->exec("INSERT INTO managed_orders VALUES('account-a','fixture','XRP/USD','legacy',NULL,'main',NULL,'buy','10',1)");
    $legacyReader=ManagedArchive::reader($legacy);check($legacyReader($m,'legacy')['role']==='main'
        && !(bool)$legacy->query("SELECT 1 FROM sqlite_master WHERE name='managed_order_archives'")->fetchColumn(),'legacy history reads remain read-only');
    $legacyJournal=new Journal($root.'/legacy/live');check($legacyJournal->identity($m,'legacy')['role']==='main'
        && (int)$legacy->query('PRAGMA user_version')->fetchColumn()===2 && countRows($legacy,'managed_order_archives')===0,'legacy journal migrates additively without inventing closure evidence');

    // Real M3 preparation is the only production source of receipts; no exchange calls are needed.
    $financial=new Database($root.'/integration/client.sqlite');$ledger=new Ledger($financial);
    $account=$ledger->createAccount('fixture','Archive integration',null,['USD'=>'100']);
    $marketId=$ledger->registerMarket($account,'XRP/USD','XRP','USD');$financial->pdo()->prepare("UPDATE markets SET state='ACTIVE' WHERE id=?")->execute([$marketId]);
    $scope=['account_id'=>$account,'exchange'=>'fixture','symbol'=>'XRP/USD'];
    $hard=new HardPoints($financial,$root.'/integration');$hard->createT0($account,true);
    $live=new Journal($root.'/integration/live');$ld=raw($root.'/integration/live/live-orders.sqlite');
    foreach (['terminal','missing','mismatch'] as $id) { remember($live,$scope,$id); }
    $live->mark($scope,1,'complete',[],1);$now=1797300000000;$complete=true;$drift=false;$badWallet=false;
    $orders=[['id'=>'terminal','symbol'=>'XRP/USD','side'=>'BUY','type'=>'LIMIT','status'=>'cancelled','amount'=>'1','filled'=>'0','price'=>'10',
        'cost'=>'0','client_order_id'=>'client-terminal','timestamp'=>$now-1000],
        ['id'=>'mismatch','symbol'=>'XRP/USD','side'=>'BUY','type'=>'LIMIT','status'=>'cancelled','amount'=>'1','filled'=>'0','price'=>'11',
        'cost'=>'0','client_order_id'=>'client-mismatch','timestamp'=>$now-1000]];
    $snapshot=static function(string $id,array $context)use(&$orders,&$complete,&$drift,&$badWallet,$now,$financial,$account):array {
        if ($drift) { FinancialGeneration::advance($financial,$account); }
        return ['complete'=>$complete,'started_at_ms'=>$now,'at_ms'=>$now,'since_ms'=>$context['since_ms'],'orders'=>$orders,
            'trades'=>[],'operations'=>[],'markets'=>[],'prices'=>[],'balances'=>['USD'=>['free'=>$badWallet?'99':'100','used'=>'0','total'=>$badWallet?'99':'100']]];
    };
    $bridge=new Comptability($financial,['account_id'=>$account,'history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]],$snapshot);
    $run=fn()=>$bridge->withOwnership($scope,fn()=>$live->locked($scope,fn()=>$bridge->reconcile($scope,[],$now,[],$live)));
    $complete=false;rejects($run,'incomplete financial snapshot cannot certify closure');check(countRows($ld,'managed_order_closures')===0,'failed reconciliation leaves no eligibility receipts');
    $complete=true;$drift=true;rejects($run,'generation change during reconciliation blocks eligibility');$drift=false;
    $orders[0]['status']='open';rejects($run,'an unverified open order cannot acquire a terminal receipt');$orders[0]['status']='cancelled';
    $badWallet=true;rejects($run,'terminal status without successful wallet reconciliation is insufficient');$badWallet=false;
    check(countRows($ld,'managed_order_closures')===0,'all rejected snapshots leave eligibility empty');
    $result=$run();check($result['reconciled'] && countRows($ld,'managed_order_closures')===1,'successful real M3 reconciliation certifies only matching terminal identities');
    check($ld->query('SELECT order_id FROM managed_order_closures')->fetchColumn()==='terminal','missing and price-mismatched managed rows receive no receipts');
    $args=['mode'=>'live','account'=>$account,'symbol'=>'XRP/USD','order'=>'terminal'];
    $history=OrderHistory::page($financial->pdo(),$root.'/integration',$args,false);
    $financialBefore=$ledger->accountSnapshot($account,true);$generation=FinancialGeneration::snapshot($financial);
    check(passes($live,$scope)===1,'a reconciled terminal identity archives');
    check(OrderHistory::page($financial->pdo(),$root.'/integration',$args,false)===$history,'order-history projection is identical after managed archival');
    check($ledger->accountSnapshot($account,true)===$financialBefore && FinancialGeneration::snapshot($financial)===$generation,'archival changes no balances, lots, financial orders, readiness or generation');
    $ledger->createCheckpoint($marketId);$points=new \Trademinator\Client\M3\HardPoints($financial,$root.'/integration');$candidate=$points->capture($account);
    $verification=$snapshot($account,['since_ms'=>0]);$verification['at_ms']=$candidate['cutoff_ms']+1;
    check($points->verifyPending($account,$verification)['verification']==='verified','real H1 verification succeeds before prefix promotion');
    $points->promote($account,$candidate['token']);
    $historical=OrderHistory::page($financial->pdo(),$root.'/integration',$args,false)['orders'][0];
    check($historical['archive']!==null && $historical['role']==='main' && $historical['id']==='terminal','permanent hard-point history retains archived managed identity');
    check($live->identity($scope,'missing')!==null && $live->compactManaged($scope)['archived']===0,'absence after a hard-point rebase never creates closure evidence');
    // Exercise dashboard lookup with an archived identity, as after restoring an older financial snapshot.
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$marketId,'exchange_order_id'=>'terminal','side'=>'BUY','quantity'=>'1','price'=>'10','status'=>'open']);
    $view=Operations::snapshot($financial->pdo(),$root.'/integration',[],[]);
    $projected=$view['accounts'][0]['markets'][0]['orders'][0];
    check($projected['role']==='main' && $projected['evaluation_at_ms']===1000,'dashboard reads archived identities without changing financial state');
    $live->mark($scope,2,'uncertain',['terminal'],3000);
    check((int)$ld->query("SELECT COUNT(*) FROM managed_orders WHERE order_id='terminal'")->fetchColumn()===1,'rediscovered exchange IDs restore active identity for recovery');
    check($ld->query('PRAGMA integrity_check')->fetchColumn()==='ok','integrity survives archival, hard-point projection and restoration');
} finally {
    unset($j,$db,$reopened,$p,$pd,$f,$fd,$reader,$lookup,$saved,$save,$b,$bd,$financial,$ledger,$hard,$live,$ld,$bridge,$run,$wide,$wd,$legacy,$legacyJournal,$legacyReader,$guarded,$gd);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m5-managed-archive','checks'=>$checks,'status'=>'passed','network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
