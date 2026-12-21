<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,Backup,HistoryIndex};
use Trademinator\Client\M3\{Accounting,Numbers,Settings,ReplayScope,Reconciler,Transfers,WorkCache};
use Trademinator\Client\M5\{Journal,CycleArchive};
$checks=0;
function check(bool $ok,string $message):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo "PASS $message\n"; }
function trade(string $id,string $symbol,string $side,int $time,string $price='10'):array {
    return ['id'=>$id,'order'=>$id,'symbol'=>$symbol,'side'=>$side,'amount'=>'1','price'=>$price,'cost'=>$price,'timestamp'=>$time,'fees'=>[]];
}
function batch(array $trades):array {
    return ['complete'=>true,'at_ms'=>100000,'since_ms'=>0,'operations'=>[],'prices'=>[],'balances'=>[],
        'trades'=>$trades,'orders'=>array_map(static fn($t)=>['id'=>$t['id'],'symbol'=>$t['symbol'],'side'=>$t['side'],
            'type'=>'LIMIT','status'=>'filled','amount'=>'1','filled'=>'1','price'=>$t['price'],'cost'=>$t['cost'],'timestamp'=>$t['timestamp'],'client_order_id'=>null],$trades)];
}
$root=sys_get_temp_dir().'/tm-performance-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');$p=$db->pdo();$l=new Ledger($db);$a=new Accounting($db);
    $id=$l->createAccount('fixture','Independent currencies',null,['USD'=>'100','CAD'=>'100']);
    $eth=$l->registerMarket($id,'ETH/USD','ETH','USD');$btc=$l->registerMarket($id,'BTC/USD','BTC','USD');
    $settings=Settings::validate(['accounts'=>[['account_id'=>$id,'api_key_env'=>'UNUSED','secret_env'=>'UNUSED','history_since_ms'=>0]]])['accounts'][0];
    $trades=[trade('eth-buy','ETH/USD','BUY',1000),trade('btc-buy','BTC/USD','BUY',1000),trade('eth-sale','ETH/USD','SELL',3000,'20'),trade('btc-sale','BTC/USD','SELL',3000,'20')];
    $a->ingest($id,batch($trades),$settings);$a->rebuild($id);
    $next=batch([trade('eth-late','ETH/USD','BUY',2000,'11')]);
    check((new ReplayScope($db))->previewMarkets($id,$next)===[$eth],'preview isolates inventories that share quote-only cash');
    $r=new Reconciler($db);$r->validateInventory($id,$next,$settings);
    $copy=new PDO('sqlite:'.$r->inventoryPreview($id)['path']);
    check((int)$copy->query('SELECT COUNT(*) FROM markets')->fetchColumn()===1,'scratch validation copies only the affected component');$copy=null;
    $a->ingest($id,$next,$settings);
    check((new ReplayScope($db))->markets($id)===[$eth],'changed fill invalidates its currency component only');
    $before=$l->accountSnapshot($id);$full=new Database(':memory:');(new Ledger($full))->restoreAccountSnapshot($before);$reference=new Accounting($full);$reference->rebuild($id);
    $p->exec('CREATE TEMP TABLE replay_deleted(market_id TEXT); CREATE TEMP TRIGGER replay_count AFTER DELETE ON buys_vs_sells BEGIN INSERT INTO replay_deleted VALUES(OLD.market_id); END');
    $a->rebuildIfChanged($id);
    $q=$p->prepare('SELECT COUNT(*) FROM replay_deleted WHERE market_id=?');$q->execute([$btc]);
    check((int)$q->fetchColumn()===0,'independent completed allocations are not deleted or recreated');$q->closeCursor();
    foreach (['orders','operations','buys_vs_sells'] as $table) {
        check($a->rows('SELECT * FROM '.$table.' ORDER BY id')===$reference->rows('SELECT * FROM '.$table.' ORDER BY id'),'incremental '.$table.' equals explicit full replay');
    }
    check($l->expectedBalances($id)===(new Ledger($full))->expectedBalances($id),'incremental balances equal full replay');
    foreach ([$eth,$btc] as $market) { check($l->marketLots($market)===(new Ledger($full))->marketLots($market),'incremental acquisition lots equal full replay'); }
    try { $db->transaction(function()use($a,$id,$settings):void { $a->ingest($id,batch([trade('abandoned','ETH/USD','BUY',1500)]),$settings);$a->rebuildIfChanged($id);throw new RuntimeException('rollback'); }); } catch(RuntimeException $e) { if ($e->getMessage()!=='rollback') { throw $e; } }
    check(!$a->rebuildIfChanged($id),'rollback restores incremental proof and allocations');
    try {
        $db->transaction(function()use($db,$a,$id,$settings):void {
            $fee=trade('third-fee','ETH/USD','BUY',4000);$fee['fees']=[['currency'=>'BTC','cost'=>'0.1']];
            $a->ingest($id,batch([$fee]),$settings);
            check((new ReplayScope($db))->markets($id)===null,'new third-currency fees invalidate inventory independence');
            throw new RuntimeException('rollback');
        });
    } catch(RuntimeException $e) { if ($e->getMessage()!=='rollback') { throw $e; } }
    $other=new PDO('sqlite:'.$root.'/client.sqlite');$other->exec("UPDATE markets SET min_notional='1'");$other=null;
    check((new ReplayScope($db))->previewMarkets($id,$next)===null,'another writer invalidates the component proof');
    $a->rebuild($id);
    $l->registerMarket($id,'ETH/CAD','ETH','CAD');
    check((new ReplayScope($db))->markets($id)===null,'new shared quote market forces full replay');

    $x=new Database(':memory:');$xl=new Ledger($x);$sender=$xl->createAccount('fixture','Sender');$recipient=$xl->createAccount('fixture','Recipient');
    $add=static function(string $ref,string $account,string $kind)use($xl):string {
        return $xl->recordOperation(['account_id'=>$account,'exchange_operation_id'=>$ref,'kind'=>$kind,'currency'=>'USD','amount'=>'5','occurred_at'=>Numbers::iso(10000),
            'metadata'=>['m3'=>['evidence'=>['txid'=>'shared']]]]);
    };
    $add('withdrawal',$sender,'withdrawal');$add('deposit-a',$recipient,'deposit');$add('deposit-b',$recipient,'deposit');
    $settings=Settings::validate([]);$t=new Transfers($x,$settings);$pairs=$t->candidates();
    check(count($pairs)===2 && array_column($pairs,'confidence')===['medium','medium'],'matching preserves ambiguity for historical counterparts');
    $x->pdo()->exec('CREATE TEMP TABLE cache_writes(n INTEGER); CREATE TEMP TRIGGER candidate_write AFTER INSERT ON work_cache_transfers_values BEGIN INSERT INTO cache_writes VALUES(1); END');
    check((new Transfers($x,$settings))->candidates()===$pairs && (int)$x->pdo()->query('SELECT COUNT(*) FROM cache_writes')->fetchColumn()===0,'unchanged matching reuses a transaction-local result across instances');
    try { $x->transaction(function()use($x,$t):void { $x->pdo()->exec("DELETE FROM operations WHERE exchange_operation_id='deposit-b'");check(count($t->candidates())===1,'changed evidence invalidates matching');throw new RuntimeException('rollback'); }); } catch(RuntimeException $e) { if ($e->getMessage()!=='rollback') { throw $e; } }
    check($t->candidates()===$pairs,'abandoned matching results cannot survive rollback');
    $cache=new WorkCache($x,'bounded',['operations']);$token=$cache->token();
    for ($i=0;$i<20;$i++) { $cache->put((string)$i,$token,['ok'=>$i]); }
    check((int)$x->pdo()->query('SELECT COUNT(*) FROM work_cache_bounded_values')->fetchColumn()<=8,'work caches bound their entry count');
    $cache->put('oversize',$token,['data'=>str_repeat('x',2097153)]);check($cache->get('oversize',$token)===null,'oversized work results are not retained');

    $j=new Journal($root.'/live');$c=new PDO('sqlite:'.$root.'/live/live-orders.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $m=['account_id'=>'a','exchange'=>'fixture','symbol'=>'ETH/USD'];$j->mark($m,1000,'complete',[],1000);
    $put=$c->prepare('INSERT INTO market_cycle_events(account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms) VALUES(?,?,?,?,?,?,?)');
    for($i=0;$i<130;$i++) { $put->execute(['a','fixture','ETH/USD',1,'uncertain','[]',1]); }
    $put->execute(['a','fixture','ETH/USD',2,'complete','["eligible"]',2]);
    for($i=0;$i<3;$i++) { $j->compact(); }
    check(count(CycleArchive::timeline($c,$m,'eligible'))===1 && (int)$c->query('SELECT COUNT(*) FROM cycle_event_archives')->fetchColumn()>0,'bounded scan advances past protected events to later eligible history');
    check((int)$c->query("SELECT COUNT(*) FROM market_cycle_events WHERE phase='uncertain'")->fetchColumn()===130,'protected recovery events stay active');
    $c->exec("UPDATE market_cycle_events SET phase='complete' WHERE sequence=(SELECT MAX(sequence) FROM market_cycle_events WHERE slot=1)");
    for($i=0;$i<5;$i++) { $j->compact(); }
    check((int)$c->query('SELECT COUNT(*) FROM market_cycle_events WHERE slot=1')->fetchColumn()===0,'cursor revisits and archives a previously unresolved slot');
    check($db->integrityCheck()['ok'],'financial database integrity remains valid');
} finally {
    unset($j,$c,$r,$a,$l,$db,$p,$full,$reference,$x,$xl,$t,$cache);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $file) { $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()); }rmdir($root);
}
echo json_encode(['suite'=>'performance-iteration','checks'=>$checks,'status'=>'passed','network_requests'=>0]).PHP_EOL;
