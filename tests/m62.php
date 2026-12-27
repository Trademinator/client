<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{BalanceMonitor,Conversions,FinancialLease,FinancialPreparationBusy,Reconciler,ReviewDesk,Supplement,Numbers,WeeklyAudit};
use Trademinator\Client\M6\Registry;

function check(bool $ok,string $message):void {
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
function denied(callable $request,string $reason):void {
    try { $request(); } catch (Throwable $e) {
        if ($e->getMessage()!==$reason && !$e instanceof $reason) { throw $e; }
        check(true,$reason);return;
    }
    throw new RuntimeException("Expected $reason");
}
$db=new Database(':memory:');
$l=new Ledger($db);
$id=$l->createAccount('bitso','Monitor');
$a=FinancialLease::acquire($db,[$id]);
$b=FinancialLease::acquire($db,['second']);
denied(fn()=>FinancialLease::acquire($db),FinancialPreparationBusy::class);
denied(fn()=>FinancialLease::acquire($db,['second','first']),FinancialPreparationBusy::class);
FinancialLease::acquire($db,['first'])->close();
denied(fn()=>$a->assertHeld($db,'second'),'Financial preparation ownership is missing or expired.');
$a->close(); $b->close();
FinancialLease::acquire($db)->close();
$market=$l->registerMarket($id,'XRP/USD','XRP','USD');
$unaffected=$l->registerMarket($id,'BTC/CAD','BTC','CAD');
$policy=['valuation_quote'=>'USD','currency_markets'=>[],'history_since_ms'=>0];
$at=(int)floor(microtime(true)*1000)-310000;
$balance=fn($amount)=>['total'=>$amount,'free'=>$amount,'used'=>'0'];
$initial=['XRP'=>$balance('100')];
$final=['USD'=>$balance('30')];
$monitor=new BalanceMonitor(null);
$r=new Reconciler($db,$monitor);
$batch=['balances'=>$initial,'at_ms'=>$at-60000,'since_ms'=>0,'complete'=>true,'trades'=>[],'orders'=>[],
    'operations'=>[['id'=>'prior','kind'=>'deposit','currency'=>'XRP','amount'=>'100','timestamp'=>$at-120000,
        'fees'=>[],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null]],
    'prices'=>['prior'=>['price'=>'0.3','source'=>'fixture']]];
check($r->apply($id,$batch,$policy)['reconciled'],'initial exact wallet');
$monitor->settled($id,$batch);
$proof=fn($price)=>['observed_at_ms'=>$at,'timestamp'=>$at,'last'=>$price];
$batch['balances']=$final;
$batch['quotes']=['XRP/CAD'=>$proof('0.39'),'USD/CAD'=>$proof('1.3')];
for ($i=0;$i<=5;++$i) {
    $t=$at+$i*60000;
    $monitor->sample($id,$t,$final);
    $batch['started_at_ms']=$t+1;
    $batch['at_ms']=$t+10;
    $result=$r->apply($id,$batch,$policy);
    check($result['reconciled']===($i===5),"grace minute $i");
}
$snapshot=$l->accountSnapshot($id);
check(count($snapshot['orders'])===1 && Supplement::documented($snapshot['account'],$snapshot['orders'][0]),'one documented inference');
check(!$l->marketState($market)['acquisition_cost_known'] && $l->marketState($unaffected)['acquisition_cost_known'],'independent inventory remains eligible');
check((new WeeklyAudit($snapshot,0,$batch['at_ms']))->compare($batch+['history_complete'=>true])['reconciled'],'weekly review');
$desk=new ReviewDesk($db);
$ticket=$desk->view($id,['state'=>'READY'],0)['conversions'][0]['confirm_cost'];
check(Registry::validate('reviews.action',['account'=>$id,'action'=>'confirm_cost','confirm'=>true,'ticket'=>$ticket],'web')==='critical','critical authority');
denied(fn()=>$desk->request($id,'confirm_cost',str_repeat('0',64),''),'review_stale');
$desk->request($id,'confirm_cost',$ticket,'');
denied(fn()=>$desk->request($id,'confirm_cost',$ticket,''),'review_stale');
check(!$l->accountState($id)['reconciled'] && $r->apply($id,$batch,$policy)['reconciled']
    && $l->marketState($market)['acquisition_cost_known'],'cost releases only after fresh reconciliation');
$csv="from_currency,to_currency,from_amount,to_amount,timestamp\nXRP,USD,100,30,".($at-25000)."\n";
(new Supplement($db))->upload($id,$csv,0,true);
check($r->apply($id,$batch,$policy)['reconciled'] && count($l->accountSnapshot($id)['orders'])===1,'later CSV replaces inference');
$copy=new Database(':memory:');
(new Ledger($copy))->restoreAccountSnapshot($snapshot);
check(Conversions::held($copy,$id,'USD'),'restart preserves hold');
foreach ([1,2] as $i) {
    $f=['id'=>'t'.$i,'order'=>'o'.$i,'side'=>'SELL','symbol'=>'XRP/USD','amount'=>'50','cost'=>'15',
        'timestamp'=>$at-11000*$i,'fees'=>[],'price'=>'0.3'];
    $batch['trades'][]=$f;
    $batch['orders'][]=array_replace($f,['id'=>$f['order'],'type'=>'MARKET','status'=>'filled','filled'=>'50','client_order_id'=>null]);
    if ($i===1) { denied(fn()=>(new Reconciler($copy))->apply($id,$batch,$policy),'csv_conflict'); }
}
check((new Reconciler($copy))->apply($id,$batch,$policy)['reconciled']
    && count((new Ledger($copy))->accountSnapshot($id)['orders'])===2 && !Conversions::held($copy,$id,'USD'),'late split API replaces inference');
check($r->apply($id,$batch,$policy)['reconciled'] && count($l->accountSnapshot($id)['orders'])===2,
    'CSV and subsequent API split across different seconds replace one inference');
$batch['trades']=$batch['orders']=[];
foreach (['gap','implausible','offline','ambiguous','stale','activity'] as $case) {
    $m=new BalanceMonitor(null);
    $test=$batch;
    if ($case!=='offline') { $m->settled($id,['at_ms'=>$at-60000,'balances'=>$initial]); }
    if ($case==='implausible') { $test['quotes']=['XRP/USD'=>$proof('10')]; }
    if ($case==='stale') { $test['quotes']=[]; }
    if ($case==='activity') { $test['operations'][]=['timestamp'=>$at]; }
    if ($case==='ambiguous') { $test['balances']['BTC']=$balance('0.1'); }
    for ($i=0;$i<=6;++$i) {
        if ($i===2 && $case==='gap') { continue; }
        $t=$at+$i*60000;
        $m->sample($id,$t,$test['balances']);
        $test['started_at_ms']=$t+1;
        $test['at_ms']=$t+10;
        if ($m->candidate($id,$test,['XRP'=>'100'],$t+20)!==null) { throw new RuntimeException($case); }
    }
    check(true,"no inference for $case");
}
$dir=sys_get_temp_dir().'/m62-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
try {
    $file=$dir.'/ledger.sqlite';
    $left=new Database($file); $right=new Database($file);
    $owner=FinancialLease::acquire($left,['one']);
    $peer=FinancialLease::acquire($right,['two']);
    denied(fn()=>FinancialLease::acquire($right,['one']),FinancialPreparationBusy::class);
    denied(fn()=>FinancialLease::acquire($left),FinancialPreparationBusy::class);
    $peer->close(); $owner->close();
    $both=FinancialLease::acquire($left,['two','one']);
    denied(fn()=>FinancialLease::acquire($right,['one','two']),FinancialPreparationBusy::class);
    $both->close();
    unset($right,$left);
    $history=new BalanceMonitor($dir);
    for ($i=0;$i<18;$i++) { $history->sample($id,$at+$i*60000,$initial); }
    $restart=new BalanceMonitor($dir);
    $restart->sample($id,$at+18*60000,$final);
    $points=Numbers::decode(file_get_contents($dir.'/balance-'.hash('sha256',$id).'.json'));
    check(count($points)===16 && end($points)['gap'] && $points[14]['session']!==$points[15]['session'],
        'bounded private balance history records restart gap');
} finally {
    foreach (glob($dir.'/*') as $path) { unlink($path); }
    rmdir($dir);
}
