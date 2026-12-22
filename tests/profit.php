<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,Numbers,Profit,Settings,Transfers};

$checks=0;
function check(bool $value,string $label):void { global $checks;if (!$value) { throw new RuntimeException($label); }$checks++;echo "PASS $label\n"; }
function equal(mixed $actual,mixed $expected,string $label):void { check($actual===$expected,$label.(is_array($actual)?'':' ('.json_encode($actual).')')); }
function rejects(callable $work,string $label):void { try { $work(); } catch (Throwable) { check(true,$label);return; }throw new RuntimeException($label); }
function fixture(string $quote='USD'):array {
    $db=new Database(':memory:');$ledger=new Ledger($db);$account=$ledger->createAccount('fixture','P5',null,[$quote=>'1000']);
    $market=$ledger->registerMarket($account,'XRP/'.$quote,'XRP',$quote);
    return ['db'=>$db,'ledger'=>$ledger,'account'=>$account,'market'=>$market,'math'=>new Accounting($db),'quote'=>$quote];
}
function trade(array $f,string $id,string $side,string $amount,string $price,int $at,array $fees=[]):string {
    $cost=Numbers::decimal(bcmul($amount,$price,24));
    return $f['ledger']->recordOrder(['account_id'=>$f['account'],'market_id'=>$f['market'],'exchange_order_id'=>$id,
        'side'=>$side,'order_type'=>'LIMIT','status'=>'filled','quantity'=>$amount,'filled_quantity'=>$amount,'price'=>$price,
        'cost_amount'=>$cost,'occurred_at'=>Numbers::iso($at),'metadata'=>['m3'=>['fees'=>$fees,'fills'=>[['id'=>'fill:'.$id,
            'order'=>$id,'symbol'=>'XRP/'.$f['quote'],'side'=>$side,
            'amount'=>$amount,'price'=>$price,'cost'=>$cost,'fees'=>$fees,'timestamp'=>$at]]]]]);
}
function movement(array $f,string $id,string $kind,string $amount,int $at,array $fees=[]):string {
    return $f['ledger']->recordOperation(['account_id'=>$f['account'],'market_id'=>$f['market'],'exchange_operation_id'=>$id,
        'kind'=>$kind,'currency'=>'XRP','amount'=>$amount,'occurred_at'=>Numbers::iso($at),
        'metadata'=>['m3'=>['fees'=>$fees,'evidence'=>[]]]]);
}
function destination(array $f,string $quote='USD'):array {
    $account=$f['ledger']->createAccount('fixture','Destination');$market=$f['ledger']->registerMarket($account,'XRP/'.$quote,'XRP',$quote);
    return array_replace($f,['account'=>$account,'market'=>$market,'quote'=>$quote]);
}
function capacity(array $f,string $price='0.34',string $fee='0.02',string $minimum='0',string $reserved='0'):array {
    return $f['math']->profitableSellDecision($f['account'],$f['market'],$price,$fee,'base',$minimum,$reserved);
}
function receipts(array $f,string $table,string $id):array {
    return \Trademinator\Client\M3\ReceiptStore::expand($f['db']->pdo(),Numbers::decode($f['math']->rows('SELECT metadata_json FROM '.$table.' WHERE id=?',[$id])[0]['metadata_json'])['m3']['profit_accounting']);
}
function transfer(array $source,array $target,string $amount,int $at,string $id,string $fee='0'):array {
    $w=movement($source,'w:'.$id,'withdrawal',$amount,$at,$fee==='0'?[]:[['currency'=>'XRP','cost'=>$fee]]);
    $d=movement($target,'d:'.$id,'deposit',$amount,$at+1);
    (new Transfers($source['db'],Settings::validate([])))->link($w,$d,true);
    return [$w,$d];
}
$t=1767225600000;
foreach ([0,6,24,40] as $scale) {
    bcscale($scale);
    $f=fixture();trade($f,'original','BUY','100','0.33',$t,[['currency'=>'XRP','cost'=>'1']]);
    $f['math']->rebuild($f['account']);$before=capacity($f);
    equal($before['sell_quantity'],'0',"scale $scale original exact break-even blocks");
    equal($before['algorithm'],'strict-lifo-v2','shared algorithm identity');
    equal($before['inputs']['lots'][0]['acquisition_cost'],'33','fill cost remains exact');
    equal($before['package'],Profit::identity()['package'],'installed Composer revision is retained');
    $g=destination($f);[$w,$d]=transfer($f,$g,'99',$t+1000,'all');
    $lot=$g['ledger']->marketLots($g['market'])[0];
    equal($lot['cost_amount'],'33','full transfer keeps all original money');
    equal($lot['acquisition_quantity'],'99','full transfer keeps original net quantity');
    equal(capacity($g)['sell_quantity'],'0','transferred exact break-even blocks');
    equal(capacity($g,'0.3434','0.01','0.02')['sell_quantity'],'0','transferred exact minimum margin blocks');
    equal(capacity($g,'0.35','0','0','33')['sell_quantity'],'66','Main reservation leaves the remaining LIFO prefix');
    equal(capacity($g,'0.35','0','0','100')['stop_reason'],'reservation_exceeds_inventory','excess reservation blocks');
    equal(capacity($g)['inputs']['lots'][0]['lifo_key'],$before['inputs']['lots'][0]['lifo_key'],'transfer preserves original equal-time order');
    $snapshot=$g['ledger']->accountSnapshot($g['account']);$g['math']->rebuild($g['account']);
    equal($g['ledger']->accountSnapshot($g['account']),$snapshot,'repeat rebuild leaves records and revision unchanged');
    // Simulate a pre-P5 link. A rounded price cannot become current exact evidence.
    $row=$g['math']->rows('SELECT * FROM operations WHERE id=?',[$d])[0];$meta=Numbers::decode($row['metadata_json']);
    unset($meta['m3']['transfer']['profit']);
    foreach ($meta['m3']['acquisition_lots'] as &$part) {
        foreach (['cost_amount','acquisition_quantity','acquisition_cost','lifo_key','basis_id','profit_transfer'] as $key) { unset($part[$key]); }
    }unset($part);
    $g['math']->execute('UPDATE operations SET metadata_json=? WHERE id=?',[Numbers::json($meta),$d]);
    equal(capacity($g)['stop_reason'],'unknown_cost','legacy rounded transfer fails closed pending reconstruction');
    (new Transfers($g['db'],Settings::validate([])))->autoLink();
    equal($g['ledger']->marketLots($g['market'])[0]['cost_amount'],'33','existing link upgrades from original fill evidence');
    equal(capacity($g)['sell_quantity'],'0','upgraded existing transfer keeps equality blocked');
    $meta=Numbers::decode($g['math']->rows('SELECT metadata_json FROM operations WHERE id=?',[$d])[0]['metadata_json']);
    equal(count($meta['m3']['basis_audit']),2,'transfer correction retains prior basis audit');
}
bcscale(24);
$f=fixture();trade($f,'ratio','BUY','100','0.33',$t,[['currency'=>'XRP','cost'=>'1']]);
$g=destination($f);transfer($f,$g,'33',$t+1000,'partial','1');$h=destination($f);transfer($g,$h,'11',$t+2000,'chain');
foreach ([$f,$g,$h] as $wallet) {
    $lot=$wallet['ledger']->marketLots($wallet['market'])[0];
    equal($lot['acquisition_quantity'],'99','partial transfer/fee/chain retains original denominator');
    equal($lot['acquisition_cost'],'33','partial transfer/fee/chain retains original numerator');
    equal(capacity($wallet)['sell_quantity'],'0','every surviving fragment blocks exact equality');
}
$sourceReceipt=array_values(receipts($f,'operations',$f['math']->rows("SELECT id FROM operations WHERE account_id=? AND kind='withdrawal'",[$f['account']])[0]['id']))[0];
equal($sourceReceipt['operation'],'consume','transfer fee is an inventory expense, not a sale');
check(!isset($sourceReceipt['realized_profit']),'transfer does not realize profit');

$f=fixture();trade($f,'buy','BUY','3','1',$t,[['currency'=>'XRP','cost'=>'0.03']]);
$s1=trade($f,'s1','SELL','2.22','1.35',$t+1,[['currency'=>'USD','cost'=>'0.02997']]);$f['math']->rebuild($f['account']);
equal($f['ledger']->marketLots($f['market'])[0]['cost_amount'],'0.757575757575757575757576','partial sale carries unallocated remainder');
$s2=trade($f,'s2','SELL','0.75','2.01',$t+2,[['currency'=>'USD','cost'=>'0.015075']]);$f['math']->rebuild($f['account']);
$r1=array_values(receipts($f,'orders',$s1))[0];$r2=array_values(receipts($f,'orders',$s2))[0];
equal(Numbers::add($r1['total_basis'],$r2['total_basis']),'3','final sale allocates original cost exactly');
equal(Numbers::add($r1['realized_profit'],$r2['realized_profit']),'1.459455','observed sales reproduce corrected P0/P3 profit');
equal($f['ledger']->marketLots($f['market']),[],'closed inventory leaves no quantity');
$before=$f['ledger']->accountSnapshot($f['account']);$f['math']->rebuild($f['account']);
equal($f['ledger']->accountSnapshot($f['account']),$before,'profit receipts are deterministic on repeated reconciliation');

$f=fixture();trade($f,'loss-buy','BUY','2','10',$t);$s=trade($f,'loss-sell','SELL','1','9',$t+1);$f['math']->rebuild($f['account']);
equal(array_values(receipts($f,'orders',$s))[0]['realized_profit'],'-1','observed losses remain valid history');
equal(capacity($f,'9','0')['sell_quantity'],'0','the same prospective loss is blocked');
$f=fixture();trade($f,'other-fee','BUY','2','10',$t,[['currency'=>'BNB','cost'=>'0.1']]);$f['math']->rebuild($f['account']);
equal(capacity($f,'30','0')['stop_reason'],'unknown_cost','unvalued third-asset acquisition fee is never zero');
check(!$f['ledger']->marketState($f['market'])['acquisition_cost_known'],'missing fee valuation prevents ready accounting');
$s=trade($f,'unknown-sale','SELL','1','30',$t+1);$f['math']->rebuild($f['account']);
equal(array_values(receipts($f,'orders',$s))[0]['realized_profit'],null,'observed sale retains unknown profit');

$unknownTarget=destination($f,'CAD');transfer($f,$unknownTarget,'1',$t+2,'unknown-cross-quote');
equal($unknownTarget['ledger']->marketLots($unknownTarget['market'])[0]['acquisition_cost'],null,'unknown cost crosses quotes without invented FX');
equal(capacity($unknownTarget,'30','0')['stop_reason'],'unknown_cost','unvalued transferred fee remains a capacity barrier');

$f=fixture();trade($f,'fx','BUY','3','2',$t);$g=destination($f,'CAD');$w=movement($f,'fx-w','withdrawal','3',$t+1);$d=movement($g,'fx-d','deposit','3',$t+2);
$meta=Numbers::decode($g['math']->rows('SELECT metadata_json FROM operations WHERE id=?',[$d])[0]['metadata_json']);
$meta['m3']['fx_rates']['USD']=['quote'=>'CAD','price'=>'1.5','source'=>'historical-fixture'];
$g['math']->execute('UPDATE operations SET metadata_json=? WHERE id=?',[Numbers::json($meta),$d]);
(new Transfers($f['db'],Settings::validate([])))->link($w,$d,true);
equal($g['ledger']->marketLots($g['market'])[0]['cost_amount'],'9','audited FX converts exact total cost');
equal(capacity($g,'3','0')['sell_quantity'],'0','converted equality blocks');


// Recreate an old compacted carry balance; keep the permanent archive byte-for-byte.
$root=sys_get_temp_dir().'/profit-upgrade-'.bin2hex(random_bytes(6));
\Trademinator\Client\M1\Backup::ensureDirectory($root);
try {
    $f=fixture();trade($f,'archive-buy','BUY','3','1',$t,[['currency'=>'XRP','cost'=>'0.03']]);
    trade($f,'archive-sell','SELL','2.22','1.35',$t+1,[['currency'=>'USD','cost'=>'0.02997']]);
    $f['math']->rebuild($f['account']);$wallet=$f['ledger']->expectedBalances($f['account']);
    $f['ledger']->reconcileAccount($f['account'],$wallet);$f['ledger']->createCheckpoint($f['market']);
    $points=new \Trademinator\Client\M3\HardPoints($f['db'],$root);$candidate=$points->capture($f['account']);
    check($candidate['eligible'],'archive fixture is eligible for H1');
    $trades=[];
    foreach ($f['math']->rows('SELECT metadata_json FROM orders WHERE account_id=?',[$f['account']]) as $row) {
        array_push($trades,...Numbers::decode($row['metadata_json'])['m3']['fills']);
    }
    $verified=$points->verifyPending($f['account'],['complete'=>true,'at_ms'=>$candidate['cutoff_ms']+1,'since_ms'=>0,'trades'=>$trades,'operations'=>[]]);
    equal($verified['verification'],'verified','archive fixture verified from original fills');
    $points->promote($f['account'],$candidate['token']);
    $archive=$root.'/hard-points/'.$f['account'].'/'.$candidate['id'].'/hard.json';$hash=hash_file('sha256',$archive);
    $baseline=Numbers::decode($f['math']->rows('SELECT hard_t0_json FROM exchange_accounts WHERE id=?',[$f['account']])[0]['hard_t0_json']);
    $baseline['profit']=Profit::identity();$baseline['profit']['algorithm']='strict-lifo-v1';
    $baseline['profit']['package']['version']='v1.0.0';
    $f['math']->execute('UPDATE exchange_accounts SET hard_t0_json=? WHERE id=?',[Numbers::json($baseline),$f['account']]);
    $lots=Numbers::decode($f['math']->rows('SELECT baseline_lots_json FROM markets WHERE id=?',[$f['market']])[0]['baseline_lots_json']);
    $lots[0]['cost_amount']='0.757575757575757575757575';unset($lots[0]['lifo_key'],$lots[0]['basis_id']);
    $f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json($lots),$f['market']]);
    rejects(fn()=>capacity($f,'2','0'),'unmigrated compacted baseline cannot authorize a new decision');
    rejects(fn()=>\Trademinator\Client\M3\ProfitUpgrade::apply($f['db'],null,Settings::validate([])),'missing archive directory fails closed');
    check(\Trademinator\Client\M3\ProfitUpgrade::apply($f['db'],$root,Settings::validate([])),'legacy carry balance is reconstructed from its archive');
    equal($f['ledger']->marketLots($f['market'])[0]['cost_amount'],'0.757575757575757575757576','archive upgrade restores final cost remainder');
    equal($f['ledger']->expectedBalances($f['account']),$wallet,'archive upgrade preserves wallet amounts');
    equal(hash_file('sha256',$archive),$hash,'archive bytes remain unchanged');
    $upgraded=Numbers::decode($f['math']->rows('SELECT hard_t0_json FROM exchange_accounts WHERE id=?',[$f['account']])[0]['hard_t0_json']);
    equal($upgraded['profit'],Profit::identity(),'active carry records v2 after reconstruction');
    check(!\Trademinator\Client\M3\ProfitUpgrade::apply($f['db'],$root,Settings::validate([])),'archive upgrade is applied only once');
    check($f['db']->integrityCheck()['ok'],'upgraded ledger passes integrity checks');
} finally { \Trademinator\Client\M1\Backup::removeTree($root); }


$root=sys_get_temp_dir().'/profit-t1-'.bin2hex(random_bytes(6));
\Trademinator\Client\M1\Backup::ensureDirectory($root);
try {
    $f=fixture();$points=new \Trademinator\Client\M1\HardPoints($f['db'],$root);$points->createT0($f['account'],true);
    $buy=$f['ledger']->recordOrder(['account_id'=>$f['account'],'market_id'=>$f['market'],'exchange_order_id'=>'legacy-buy',
        'side'=>'BUY','order_type'=>'LIMIT','status'=>'filled','quantity'=>'3','filled_quantity'=>'3','price'=>'1',
        'cost_amount'=>'3','fee_currency'=>'XRP','fee_amount'=>'0.03','occurred_at'=>Numbers::iso($t)]);
    $sell=$f['ledger']->recordOrder(['account_id'=>$f['account'],'market_id'=>$f['market'],'exchange_order_id'=>'legacy-sell',
        'side'=>'SELL','order_type'=>'LIMIT','status'=>'filled','quantity'=>'2.22','filled_quantity'=>'2.22','price'=>'1.35',
        'cost_amount'=>'2.997','occurred_at'=>Numbers::iso($t+1)]);
    $f['ledger']->allocate(['account_id'=>$f['account'],'market_id'=>$f['market'],'buy_order_id'=>$buy,'sell_order_id'=>$sell,
        'quantity'=>'2.22','allocation_key'=>'legacy-match']);
    $wallet=$f['ledger']->expectedBalances($f['account']);$f['ledger']->reconcileAccount($f['account'],$wallet);$f['ledger']->createCheckpoint($f['market']);
    $candidate=$points->proposeT1($f['account']);check($candidate['eligible'],'legacy M1 T1 fixture is eligible');
    $active=$points->promoteT1($f['account'],$candidate['token']);
    $archive=$active['path'].'/hard.json';$hash=hash_file('sha256',$archive);
    $lots=Numbers::decode($f['math']->rows('SELECT baseline_lots_json FROM markets WHERE id=?',[$f['market']])[0]['baseline_lots_json']);
    $lots[0]['cost_amount']='0.757575757575757575757575';
    $f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json($lots),$f['market']]);
    check(\Trademinator\Client\M3\ProfitUpgrade::apply($f['db'],$root,Settings::validate([])),'legacy M1 T1 archive also upgrades');
    equal($f['ledger']->marketLots($f['market'])[0]['cost_amount'],'0.757575757575757575757576','T1 original quantity and cost reconstruct exact carry');
    equal($f['ledger']->expectedBalances($f['account']),$wallet,'T1 migration preserves wallet');
    equal(hash_file('sha256',$archive),$hash,'T1 archive remains immutable');
} finally { \Trademinator\Client\M1\Backup::removeTree($root); }

$identity=Profit::identity();Profit::assertIdentity($identity);$bad=$identity;$bad['package']['reference']=str_repeat('0',40);
rejects(fn()=>Profit::assertIdentity($bad),'different package revision rejected');
rejects(fn()=>Profit::assertIdentity(null),'unstamped historical captures cannot be replayed as current');
$bad=$identity;$bad['algorithm']='m4-paper-v1';rejects(fn()=>Profit::assertIdentity($bad),'mixed algorithms rejected');

// Exercise the persisted inventory and actual reconciliation paths, not a local comparator.
foreach ([0,7,24,100] as $scale) {
    bcscale($scale);$f=fixture();
    $baseline=[];
    foreach (['9'=>'999','10'=>'888'] as $key=>$cost) {
        $baseline[]=['id'=>'numeric-'.$key,'quantity'=>'1','unit_cost'=>$cost,'cost_amount'=>$cost,
            'acquisition_quantity'=>'1','acquisition_cost'=>$cost,'lifo_key'=>(string)$key,
            'basis_id'=>'purchase-'.$key,'acquired_at'=>Numbers::iso($t)];
    }
    $f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json($baseline),$f['market']]);
    $f['math']->execute('UPDATE exchange_accounts SET opening_balances_json=? WHERE id=?',
        [Numbers::json(['USD'=>'1000','XRP'=>'2']),$f['account']]);
    equal(array_column($f['ledger']->marketLots($f['market']),'lifo_key'),['9','10'],'ledger exposes oldest-first numeric inventory');
    equal(capacity($f,'950','0')['sell_quantity'],'1','numeric tenth purchase authorizes only its profitable unit');
    $sale=trade($f,'numeric-sale','SELL','1','950',$t+1);$f['math']->rebuild($f['account']);
    $receipt=array_values(receipts($f,'orders',$sale))[0];
    equal($receipt['matches'][0]['lot_id'],'baseline:numeric-10','ledger consumption uses the tenth purchase');
    equal($receipt['total_basis'],'888','observed basis follows numeric order');
    equal($receipt['realized_profit'],'62','numeric regression realizes the expected gain');
    equal(array_column($f['ledger']->marketLots($f['market']),'lifo_key'),['9'],'expensive ninth purchase remains');
    $snapshot=$f['ledger']->accountSnapshot($f['account']);$f['math']->rebuild($f['account']);
    equal($f['ledger']->accountSnapshot($f['account']),$snapshot,'v2 numeric reconciliation is idempotent');
    $f=fixture();$baseline[1]['lifo_key']='text:10';
    trade($f,'ambiguous-sale','SELL','1','950',$t+1);
    $f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json($baseline),$f['market']]);
    rejects(fn()=>capacity($f,'950','0'),'mixed equal-time keys cannot authorize a decision');
    $before=$f['math']->rows('SELECT * FROM orders WHERE account_id=?',[$f['account']]);
    rejects(fn()=>$f['math']->rebuild($f['account']),'mixed equal-time keys cannot rebuild receipts');
    equal($f['math']->rows('SELECT * FROM orders WHERE account_id=?',[$f['account']]),$before,'failed rebuild rolls back receipt edits');
}
bcscale(24);
$f=fixture();
$numeric=['id'=>'numeric','quantity'=>'1','unit_cost'=>'888','cost_amount'=>'888',
    'acquisition_quantity'=>'1','acquisition_cost'=>'888','lifo_key'=>'10','basis_id'=>'numeric','acquired_at'=>Numbers::iso($t)];
$text=array_replace($numeric,['id'=>'text','lifo_key'=>'order:9','basis_id'=>'text']);
$f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json([$numeric]),$f['market']]);
$other=$f['ledger']->registerMarket($f['account'],'ETH/USD','ETH','USD');
$f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json([$text]),$other]);
$f['math']->rebuild($f['account']);
equal(capacity($f,'950','0')['sell_quantity'],'1','unrelated currency text keys do not conflict with numeric XRP keys');
$crossQuote=$f['ledger']->registerMarket($f['account'],'XRP/CAD','XRP','CAD');
$text['id']='cross-quote';$text['basis_id']='cross-quote';
$f['math']->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?',[Numbers::json([$text]),$crossQuote]);
rejects(fn()=>capacity($f,'950','0'),'same-base cross-quote inventory rejects ambiguous ordering');
rejects(fn()=>$f['math']->rebuild($f['account']),'rebuild validates the whole same-base pool across markets');
$f=fixture();trade($f,'bounds' ,'BUY','1','1',$t);$f['math']->rebuild($f['account']);
rejects(fn()=>capacity($f,str_repeat('9',65),'0'),'adapter rejects oversized decimal input');
$bad=Profit::identity();$bad['algorithm']='strict-lifo-v1';
rejects(fn()=>Profit::assertIdentity($bad),'v1 capture cannot be relabelled as v2');

echo json_encode(['suite'=>'profit-v2','checks'=>$checks,'status'=>'passed','exchange_writes'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
