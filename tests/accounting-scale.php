<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
require __DIR__.'/schema-fixture.php';
use Trademinator\Client\M1\{Database,Ledger,Backup};
use Trademinator\Client\M3\{Accounting,AccountingReplay,ActiveLots,HistoryWatermark,HistorySpool,InventoryPreview,Numbers,Profit,ReceiptStore,Reconciler,Settings,Transfers};
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){throw new RuntimeException($label);}++$n;echo "PASS $label\n";}
function rejects(callable $work,string $label):void{try{$work();}catch(Throwable){check(true,$label);return;}throw new RuntimeException($label);}
function trade(Ledger $l,string $a,string $m,string $id,string $side,string $amount,string $price,int $at):string{
 $cost=Numbers::decimal(bcmul($amount,$price,24));
 return $l->recordOrder(['account_id'=>$a,'market_id'=>$m,'exchange_order_id'=>$id,'side'=>$side,'status'=>'filled','quantity'=>$amount,'filled_quantity'=>$amount,'price'=>$price,'cost_amount'=>$cost,'occurred_at'=>Numbers::iso($at),
 'metadata'=>['m3'=>['fees'=>[],'fills'=>[['id'=>'f:'.$id,'order'=>$id,'symbol'=>'XRP/USD','side'=>$side,'amount'=>$amount,'price'=>$price,'cost'=>$cost,'fees'=>[],'timestamp'=>$at]]]]]);
}
function op(Ledger $l,string $a,string $m,string $kind,string $id,int $at,?string $basis=null):string{
 return $l->recordOperation(['account_id'=>$a,'market_id'=>$m,'kind'=>$kind,'currency'=>'XRP','exchange_operation_id'=>$id,'amount'=>'1','price_basis'=>$basis,'occurred_at'=>Numbers::iso($at),'metadata'=>['m3'=>['fees'=>[],'evidence'=>['txid'=>'tx-'.$id]]]]);
}
$root=sys_get_temp_dir().'/tm-accounting-scale-'.bin2hex(random_bytes(6));mkdir($root,0700,true);
try{
 $db=new Database($root.'/client.sqlite');$l=new Ledger($db);$a=$l->createAccount('binance','Scale',null,['USD'=>'2000']);$m=$l->registerMarket($a,'XRP/USD','XRP','USD');
 trade($l,$a,$m,'buy','BUY','1000','1',1000);
 for($i=0;$i<100;$i++){trade($l,$a,$m,'sell'.$i,'SELL','1','2',2000+$i);}
 $math=new Accounting($db);$math->rebuild($a);
 check($db->pdo()->query('SELECT COUNT(*) FROM profit_lot_evidence')->fetchColumn()===1,'100 partial sales share one immutable acquisition definition');
 check($db->pdo()->query('SELECT COUNT(*) FROM profit_receipts')->fetchColumn()===100,'each sale retains its distinct exact receipt');
 $raw=$db->pdo()->query("SELECT * FROM orders WHERE side='SELL' LIMIT 1")->fetch();$meta=Numbers::decode($raw['metadata_json']);$reference=reset($meta['m3']['profit_accounting']);$receipt=ReceiptStore::read($db->pdo(),$reference);
 check(isset($reference['receipt_ref']) && !isset($reference['inputs']),'hot order metadata contains a receipt reference, not its lot prefix');
 check(count($receipt['inputs']['lots'])===1 && $receipt['total_basis']==='1' && $receipt['realized_profit']==='1','complete historical receipt expands with its original quantities and profit');
 rejects(fn()=>ReceiptStore::read($db->pdo(),$reference+['realized_profit'=>'999']),'a receipt reference cannot override immutable financial fields');
 rejects(fn()=>$db->transaction(function()use($db,$reference):void{$db->pdo()->exec("UPDATE profit_lot_evidence SET payload=json_set(payload,'$.acquisition_cost','999')");ReceiptStore::read($db->pdo(),$reference);}),'corrupted acquisition evidence is rejected and rolled back');
 check($l->marketLots($m)[0]['quantity']==='900' && $l->marketLots($m)[0]['cost_amount']==='900','indexed market consumption preserves remaining basis');
 check(count(iterator_to_array(ReceiptStore::matches($db->pdo(),$a,['absent-lot'])))===0,'unrelated lot scope reads no receipt matches');
 $snapshot=$l->accountSnapshot($a);$copy=new Database(':memory:');$copyLedger=new Ledger($copy);$copyLedger->restoreAccountSnapshot($snapshot);(new Accounting($copy))->rebuild($a);
 check($copyLedger->marketLots($m)===$l->marketLots($m) && $copyLedger->expectedBalances($a)===$l->expectedBalances($a),'export, recovery and full replay preserve all quantities and exact costs');
 $old=$l->accountSnapshot($a);$before=(new AccountingReplay($db))->current($a);
 rejects(fn()=>$db->transaction(function()use($db,$a,$receipt):void{ReceiptStore::store($db->pdo(),$a,array_replace($receipt,['realized_profit'=>'777']));throw new RuntimeException('rollback');}),'receipt insertion can be rolled back');
 check($l->accountSnapshot($a)===$old && (new AccountingReplay($db))->current($a)===$before,'rolled-back evidence never changes projection or proof');
 $preview=new InventoryPreview($db,$a);$preview->copyFrom($db,$a);
 check($preview->database()->pdo()->query('SELECT COUNT(*) FROM orders')->fetchColumn()===101 && $preview->database()->pdo()->query('SELECT COUNT(*) FROM checkpoints')->fetchColumn()===0,'streamed preview copies inventory inputs without checkpoints');
 check((int)$preview->database()->pdo()->query('PRAGMA synchronous')->fetchColumn()===2,'disposable preview also keeps synchronous FULL');$preview->close();
 $batch=['complete'=>true,'started_at_ms'=>100,'at_ms'=>101,'orders'=>[],'trades'=>[],'operations'=>[]];$later=$batch;$later['started_at_ms']=200;$later['at_ms']=201;
 check(AccountingReplay::previewKey('worker-a',$batch,[])===AccountingReplay::previewKey('worker-b',$later,[]),'new worker and capture timestamps do not change inventory input identity');
 $later['trades'][]=['id'=>'changed'];check(AccountingReplay::previewKey('a',$batch,[])!==AccountingReplay::previewKey('b',$later,[]),'changed financial evidence still invalidates inventory previews');
 check(Profit::calculator()===Profit::calculator(),'immutable calculator is reused within the process');
 unset($math,$l,$db);$db=new Database($root.'/client.sqlite');$l=new Ledger($db);$math=new Accounting($db);
 check(!$math->rebuildIfChanged($a),'fresh worker reuses durable completed projection');
 $external=new PDO('sqlite:'.$db->path());$external->exec('PRAGMA foreign_keys=ON');$external->prepare('UPDATE orders SET price=? WHERE id=?')->execute(['3',$raw['id']]);
 check(!(new AccountingReplay($db))->rebuilt($a),'external SQL writer invalidates durable proof without an application revision');
 $external->prepare('UPDATE orders SET price=? WHERE id=?')->execute([$raw['price'],$raw['id']]);$math->rebuild($a);
 $cash=$l->createAccount('ndax','Coverage',null,['CAD'=>'10']);$l->reconcileAccount($cash,['CAD'=>'10']);$now=(int)floor(microtime(true)*1000);
 $context=['since_ms'=>0,'known_orders'=>[],'symbols'=>[]];$settings=['history_since_ms'=>0];
 $full=HistoryWatermark::context($db,$cash,$context,$settings,false,300000);
 check($full['history_proof']['full'] && $full['since_ms']===0,'first capture always requests full coverage');
 $db->transaction(fn()=>HistoryWatermark::remember($db,$cash,$full,['complete'=>true,'started_at_ms'=>$now]));
 $next=HistoryWatermark::context($db,$cash,$context,$settings,false,300000);
 check(!$next['history_proof']['full'] && $next['since_ms']===$now-300000 && $next['transfer_since_ms']===0,'verified trade overlap retains full funding coverage');
 check(HistoryWatermark::context($db,$cash,$context,$settings,true,300000)['since_ms']===0,'uncertain submission recovery never uses incremental coverage');
 check(HistoryWatermark::context($db,$cash,$context,['history_since_ms'=>1],false,300000)['since_ms']===0,'changed settings invalidate the watermark');
 $db->pdo()->prepare('UPDATE history_watermarks SET full_at_ms=? WHERE account_id=?')->execute([$now-604800001,$cash]);
 check(HistoryWatermark::context($db,$cash,$context,$settings,false,300000)['since_ms']===0,'periodic broad verification cannot be skipped indefinitely');
 (new Reconciler($db))->invalidate($cash);
 rejects(fn()=>$db->transaction(fn()=>HistoryWatermark::remember($db,$cash,$full,['complete'=>true,'started_at_ms'=>$now])),'unreconciled wallet cannot advance history coverage');
 $spool=new HistorySpool($root.'/pages');$rows=[['id'=>'1','timestamp'=>1,'amount'=>'0.000000000000000000000001']];$spool->page('scan',1,['fromId'=>'1'],$rows);unset($spool);$spool=new HistorySpool($root.'/pages');
 check(iterator_to_array($spool->rows('scan'),false)===$rows && $spool->load('scan')['cursor']===1,'bounded forward pages survive restart without decimal loss');
 rejects(fn()=>$spool->page('scan',2,[],[['id'=>'1','timestamp'=>1,'amount'=>'2']]),'conflicting staged identity is rejected');
 check($spool->load('scan')['cursor']===1,'failed staged batch rolls back its continuation cursor');$spool->discard('scan');check($spool->load('scan')===null,'completed staging can be discarded without financial writes');
 $remote=new class {
    public array $since=[];
    public function fetch_my_trades($symbol,$since,$limit,$params):\React\Promise\PromiseInterface{
        $this->since[]=$since;$out=[];
        foreach([1,2,3] as $id){if($id>=($since??0)){$out[]=['id'=>(string)$id,'timestamp'=>$id,'amount'=>'1'];}}
        return \React\Promise\resolve(array_slice($out,0,$limit));
    }
 };
 $reader=new \Trademinator\Client\M3\CcxtAccount('ndax',array_replace(Settings::validate([]),['history_limit'=>2,'history_max_pages'=>1]),['account_id'=>$a],$remote);
 $reader->historyDirectory($root.'/pagination');$method=new ReflectionMethod($reader,'history');
 rejects(fn()=>$method->invoke($reader,'fetch_my_trades','XRP/USD',0),'first bounded backfill remains incomplete');
 rejects(fn()=>$method->invoke($reader,'fetch_my_trades','XRP/USD',0),'next backfill resumes but does not claim premature completion');
 $history=iterator_to_array($method->invoke($reader,'fetch_my_trades','XRP/USD',0),false);
 check(array_column($history,'id')===['1','2','3'] && $remote->since===[0,2,3],'real history collector resumes forward pages and deduplicates timestamp overlap');
 $pool=[];for($i=4999;$i>=0;$i--){$pool['lot'.$i]=['currency'=>'XRP','quantity'=>'1','acquired_at'=>Numbers::iso($i+1)];}
 $active=new ActiveLots($pool);$ordered=true;
 for($i=0;$i<5000;$i++){$active->advance(Numbers::iso($i+1),[]);$prefix=$active->prefix('XRP','1');$ordered=$ordered && $prefix[0]['acquired_at']===Numbers::iso($i+1);$active->consumed('lot'.$i,'1');$pool['lot'.$i]['quantity']='0';}
 check($ordered && $active->visited<=10000,'5000 sequential debits visit at most twice the lot count, not events times all lots');
 check($active->shortfalls(['XRP'=>'1'])===['XRP'=>'1'],'depleted lots never fund another debit');
 $pool=['credit'=>['currency'=>'USD','quantity'=>'2','acquired_at'=>Numbers::iso(1),'execution'=>'trade']];$active=new ActiveLots($pool);$active->advance(Numbers::iso(1),[]);
 check($active->shortfalls(['USD'=>'1'])===['USD'=>'1'],'same-timestamp credit cannot fund its own execution');$active->complete('trade');check($active->shortfalls(['USD'=>'1'])===[],'completed execution releases same-timestamp credits');
 // Transfer basis changes propagate only through linked descendants.
 $aa=$l->createAccount('fixture','A');$bb=$l->createAccount('fixture','B');$cc=$l->createAccount('fixture','C');
 $ma=$l->registerMarket($aa,'XRP/USD','XRP','USD');$mb=$l->registerMarket($bb,'XRP/USD','XRP','USD');$mc=$l->registerMarket($cc,'XRP/USD','XRP','USD');
 $origin=op($l,$aa,$ma,'deposit','origin',1000,'10');$wa=op($l,$aa,$ma,'withdrawal','wa',2000);$dbb=op($l,$bb,$mb,'deposit','db',2100);
 $transfers=new Transfers($db,Settings::validate([]));$transfers->link($wa,$dbb,true);
 $wb=op($l,$bb,$mb,'withdrawal','wb',3000);$dc=op($l,$cc,$mc,'deposit','dc',3100);$transfers->link($wb,$dc,true);
 check($l->marketLots($mc)[0]['unit_cost']==='10','transfer chain preserves original acquisition price');
 $db->pdo()->prepare('UPDATE operations SET price_basis=? WHERE id=?')->execute(['20',$origin]);$math->rebuildIfChanged($aa);$transfers->upgradeLinked();
 check($l->marketLots($mc)[0]['unit_cost']==='20','changed source basis propagates to the affected transfer descendants');
 $db->pdo()->exec('CREATE TEMP TABLE counted(n INTEGER);INSERT INTO counted VALUES(0);CREATE TEMP TRIGGER count_financial_writes AFTER UPDATE ON operations BEGIN UPDATE counted SET n=n+1;END');
 $transfers->link($wa,$dbb,true,true);$transfers->link($wb,$dc,true,true);
 check($db->pdo()->query('SELECT n FROM counted')->fetchColumn()===0,'unchanged linked provenance performs no operation rewrites or full replay');
 $cw=op($l,$aa,$ma,'withdrawal','candidate-w',5000);$cd=op($l,$bb,$mb,'deposit','candidate-d',5100);$cd2=op($l,$cc,$mc,'deposit','candidate-d2',5200);
 $evidence=Numbers::json(['m3'=>['fees'=>[],'evidence'=>['txid'=>'same-transfer']]]);
 $update=$db->pdo()->prepare('UPDATE operations SET metadata_json=? WHERE id=?');foreach([$cw,$cd] as $id){$update->execute([$evidence,$id]);}
 $candidates=$transfers->candidates();$ours=array_values(array_filter($candidates,fn($c)=>$c['withdrawal']===$cw));
 check(count($ours)===1 && $ours[0]['confidence']==='high','indexed changed windows retain unique strong matches');
 $update->execute([$evidence,$cd2]);$ours=array_values(array_filter($transfers->candidates(),fn($c)=>$c['withdrawal']===$cw));
 check(count($ours)===2 && array_unique(array_column($ours,'confidence'))===['medium'],'new contender invalidates uniqueness across the complete candidate set');
 $update->execute([Numbers::json(['m3'=>['evidence'=>['income'=>['type'=>'staking']]]]),$cd2]);
 $ours=array_values(array_filter($transfers->candidates(),fn($c)=>$c['withdrawal']===$cw));
 check(count($ours)===1 && $ours[0]['confidence']==='high','excluding a changed counterpart removes stale candidate edges');
 $beforePairs=$db->pdo()->query('SELECT * FROM transfer_match_pairs ORDER BY withdrawal,deposit')->fetchAll();
 rejects(fn()=>$db->transaction(function()use($db,$cd,$transfers):void{$db->pdo()->prepare('DELETE FROM operations WHERE id=?')->execute([$cd]);$transfers->candidates();throw new RuntimeException('rollback');}),'candidate window updates participate in the financial transaction');
 check($db->pdo()->query('SELECT * FROM transfer_match_pairs ORDER BY withdrawal,deposit')->fetchAll()===$beforePairs,'rollback restores candidate edges and ambiguity evidence');
 check($db->pdo()->query('SELECT COUNT(*) FROM transfer_match_dirty')->fetchColumn()===0,'completed matching leaves no full-history work pending');
 check($db->integrityCheck()['ok'] && (int)$db->pdo()->query('PRAGMA synchronous')->fetchColumn()===2,'ledger integrity and FULL durability survive all paths');
 // Real v12 -> v13 migration, including an injected failure and exact export comparison.
 $export=$l->accountSnapshot($a);unset($transfers,$math,$l,$external,$db);$p=new PDO('sqlite:'.$root.'/client.sqlite');dropAccountingSchema13($p);
 $p->exec("CREATE TRIGGER fail13 BEFORE INSERT ON schema_migrations WHEN NEW.version=13 BEGIN SELECT RAISE(ABORT,'fault');END");unset($p);
 rejects(fn()=>new Database($root.'/client.sqlite'),'failed v13 migration is atomic');
 $p=new PDO('sqlite:'.$root.'/client.sqlite');check(Database::schemaVersion($p)===12,'failed migration retains valid schema 12');$p->exec('DROP TRIGGER fail13');unset($p);
 $db=new Database($root.'/client.sqlite');$l=new Ledger($db);check($l->accountSnapshot($a)===$export,'successful migration preserves the complete historical export');
 $count=ReceiptStore::compact($db,3);check($count===3,'legacy compaction respects its source-row batch limit');
 check($l->accountSnapshot($a)===$export,'bounded compaction preserves complete historical receipts');
 unset($spool,$copyLedger,$copy,$l,$db,$preview);
}finally{Backup::removeTree($root);}
echo json_encode(['suite'=>'accounting-scale','checks'=>$n,'status'=>'passed','network_requests'=>0]).PHP_EOL;
