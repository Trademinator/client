<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Reconciler,Supplement,Numbers,WeeklyAudit};
use Trademinator\Client\M6\Registry;

function ok(bool $value,string $msg):void {
    if (!$value) { throw new RuntimeException($msg); }
    echo "PASS $msg\n";
}
function blocked(callable $action,string $msg):void {
    try { $action(); } catch (Throwable $e) { ok(true,$msg);return; }
    ok(false,$msg);
}
$db=new Database(':memory:');
$l=new Ledger($db);
$id=$l->createAccount('bitso','Import');
$csv=<<<'CSV'
"from_currency","to_currency","from_amount","to_amount","price","price_currency","timestamp","datetime"
"xrp","usd","900.16000000","300.12345675","2.999299","xrp","1660000000","08/08/2022 18:06:40"
CSV;
$csv.="\n";
$s=new Supplement($db);
$policy=['valuation_quote'=>'USD','currency_markets'=>[],'history_since_ms'=>0];
$r=new Reconciler($db);
$ms=1660000000000;
$op=static fn($kind,$c,$n,$t)=>['id'=>$kind.':test','kind'=>$kind,'currency'=>$c,'amount'=>$n,'timestamp'=>$t,
    'fees'=>[],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null];
$b=['at_ms'=>$ms+500000,'since_ms'=>0,'complete'=>true,'trades'=>[],'orders'=>[],
    'operations'=>[$op('deposit','XRP','900.16',$ms-32000),$op('withdrawal','USD','180',$ms+317000)],
    'prices'=>['deposit:test'=>['price'=>'0.3','source'=>'fixture']],
    'balances'=>['USD'=>['free'=>'120.12345675','total'=>'120.12345675','used'=>'0']]];
ok(Registry::validate('reviews.import',['account'=>$id,'csv'=>$csv,'confirm'=>true],'web')==='critical','critical web permission');
blocked(fn()=>Registry::validate('reviews.import',[],'cli'),'no CLI bypass');
$l->registerMarket($id,'USD/MXN','USD','MXN');
blocked(fn()=>$r->validateInventory($id,$b,$policy),'missing conversion fails inventory');
$rev=$db->revision($id);
ok(!$s->upload($id,$csv,0,false)['known'] && $db->revision($id)===$rev,'preview is read only');
blocked(fn()=>$s->upload($id,$csv,$ms+1,true),'history floor');
blocked(fn()=>$s->upload($id,$csv."bad\n",0,true),'malformed file atomic');
blocked(fn()=>$s->upload($id,str_replace('900.16000000','9e2',$csv),0,true),'reject exponential amounts');
ok(!$s->upload($id,$csv,0,true)['known'],'stage original conversion');
$rev=$db->revision($id);
ok($s->upload($id,$csv,0,true)['known'] && $db->revision($id)===$rev,'repeat import is a no-op');
blocked(fn()=>$s->upload($id,str_replace('300.12345675','300.12345676',$csv),0,true),'reject contradictory CSV');
$r->validateInventory($id,$b,$policy);
ok($r->apply($id,$b,$policy)['reconciled'],'exact Bitso net 120.12345675 USD');
$snap=$l->accountSnapshot($id);
ok(count($snap['orders'])===1 && Supplement::documented($snap['account'],$snap['orders'][0]),'document backs one history-only execution');
ok((new WeeklyAudit($snap,0,$b['at_ms']))->compare($b+['history_complete'=>true])['reconciled'],'weekly audit validates CSV separately');
$copy=new Database(':memory:');
(new Ledger($copy))->restoreAccountSnapshot($snap);
ok((new Supplement($copy))->upload($id,$csv,0,false)['known'],'snapshot preserves document');
$rev=$db->revision($id);
ok($r->apply($id,$b,$policy)['reconciled'] && $db->revision($id)===$rev,'stable repeated reconciliation');
$wrong=$b;
$wrong['balances']['USD']['total']=$wrong['balances']['USD']['free']='120.12345676';
ok(!$r->apply($id,$wrong,$policy)['reconciled'],'one satoshi mismatch stays blocked');
foreach ([['400','120'],['500.16','180.12345675']] as $i=>[$amount,$cost]) {
    $f=['id'=>'t'.$i,'order'=>'o'.$i,'side'=>'SELL','symbol'=>'XRP/USD','amount'=>$amount,'cost'=>$cost,
        'timestamp'=>$ms+100+$i,'fees'=>[],'price'=>Numbers::decimal(bcdiv($cost,$amount,24))];
    $b['trades'][]=$f;
    $b['orders'][]=array_replace($f,['id'=>$f['order'],'type'=>'MARKET','status'=>'filled','filled'=>$amount,'client_order_id'=>null]);
    if (!$i) { blocked(fn()=>$r->apply($id,$b,$policy),'partial API overlap rolls back'); }
}
$r->validateInventory($id,$b,$policy);
ok($r->apply($id,$b,$policy)['reconciled'] && count($l->accountSnapshot($id)['orders'])===2,'late split fills replace CSV exactly once');
ok($r->apply($id,$b,$policy)['reconciled'],'API replay stays idempotent');
$generic="timestamp,from_currency,from_amount,to_currency,to_amount,conversion_id\n1660000000100,XRP,900.16,USD,300.12345675,x1\n";
ok(str_contains($s->upload($id,$generic,0,true)['summary'][0],'(API)'),'existing API recognized');
ok($r->apply($id,$b,$policy)['reconciled'] && count($l->accountSnapshot($id)['orders'])===2,'richer CSV preserves genuine fills');
$other=$l->createAccount('kraken','Other');
blocked(fn()=>$s->upload($other,$csv,0,true),'native adapter is venue scoped');
ok(!$s->upload($other,$generic,0,true)['known'],'generic adapter accepts another exchange');
$docs=[hash('sha256',$csv)=>$csv,hash('sha256',$generic)=>$generic];
$events=Supplement::events($docs,'bitso');
ok($events===Supplement::events(array_reverse($docs,true),'bitso') && reset($events)['at']===$ms+100
    && reset($events)['unit']==='XRP','richest fields independent of upload order');

$venue=$l->createAccount('binance','Generic',null,['USD'=>'100']);
$config=\Trademinator\Client\M3\Settings::validate(['accounts'=>[['account_id'=>$venue,'api_key_env'=>'TEST_KEY',
    'secret_env'=>'TEST_SECRET','history_since_ms'=>0]]]);
$fake=new class {
    public function close():void {}
    public function wsCapabilities():array { return []; }
    public function resetRest():void {}
    public function snapshot(array $context):object { return \React\Promise\reject(new RuntimeException('offline fixture')); }
};
$runtime=new \Trademinator\Client\M3\Runtime($db,$config,fn()=>$fake);
$buy="timestamp,from_currency,from_amount,to_currency,to_amount,exchange\n1660000000,USD,100,ATOM,9.9,binance\n";
$args=['account'=>$venue,'csv'=>$buy];
blocked(fn()=>$runtime->reviews('reviews.import',$args),'runtime requires confirmation');
ok(!$runtime->reviews('reviews.preview',$args)['known'],'runtime preview');
ok(!$runtime->reviews('reviews.import',$args+['confirm'=>true])['known'],'runtime accepts upload');
$lease=\Trademinator\Client\M3\FinancialLease::acquire($db);
$queued=['account'=>$venue,'csv'=>str_replace('1660000000','1660000002',$buy),'confirm'=>true];
ok($runtime->reviews('reviews.import',$queued)['queued'],'another exchange holds the financial lock');
blocked(fn()=>$runtime->reviews('reviews.import',$queued),'duplicate pending request rejected');
$runtime->tick();
ok(!$s->upload($venue,$queued['csv'],0,false)['known'],'busy lock prevents mutation');
$lease->close();
$runtime->tick();
ok($s->upload($venue,$queued['csv'],0,false)['known'],'first available lease applies queued document');
ok($runtime->reviews('reviews.account',['account'=>$venue])['csv_status']==='csv_saved','save status visible');
$runtime->close();
$s->upload($venue,$queued['csv'],0,true,true);
$buyBatch=['at_ms'=>$ms+5000,'since_ms'=>0,'complete'=>true,'trades'=>[],'orders'=>[],'operations'=>[],
    'prices'=>[],'balances'=>['ATOM'=>['free'=>'9.9','total'=>'9.9','used'=>'0']]];
ok($r->apply($venue,$buyBatch,$policy)['reconciled'],'second exchange buys using quote cash');
$f=['id'=>'t','order'=>'o','side'=>'BUY','symbol'=>'ATOM/USD','amount'=>'10','cost'=>'100',
    'timestamp'=>$ms+88,'fees'=>[['currency'=>'ATOM','cost'=>'0.1']],'price'=>'10'];
$buyBatch['trades'][]=$f;
$buyBatch['orders'][]=array_replace($f,['id'=>'o','type'=>'MARKET','status'=>'filled','filled'=>'10','client_order_id'=>null]);
ok($r->apply($venue,$buyBatch,$policy)['reconciled'] && count($l->accountSnapshot($venue)['orders'])===1,
    'richer API gross amount and explicit fee replace net CSV');
$buyBatch['orders']=$buyBatch['trades']=[];
ok($r->apply($venue,$buyBatch,$policy)['reconciled'] && count($l->accountSnapshot($venue)['orders'])===1,
    'incremental window cannot resurrect a superseded CSV');

$exports=[
    'ndax'=>"PAIR,SIDE,TYPE,AMOUNT,VALUE,PRICE,FEE,FEE_NOTIONAL_VALUE,TX_ID,ORDER_ID,DATE\nBTC / CAD,SELL,MARKET,0.001,60.41,60408.73,0.12,0.12,11,22,2024-10-09T01:59:10.330Z",
    'kraken'=>"txid,ordertxid,pair,time,type,cost,fee,vol,margin\nA,B,ETH/BTC,2016-11-04 13:36:19.6787,sell,0.06,0.001,2,0\nC,B,ETH/BTC,2016-11-04 13:36:19.7082,sell,0.04,0.001,1,0",
    'bitso'=>"type,major,minor,amount,rate,value,fee,total,timestamp,datetime\nsell,btc,usd,1,30000,30000,10,29990,1722255792,07/29/2024 06:23:12",
    'cryptocom'=>"Timestamp (UTC),Transaction Description,Currency,Amount,To Currency,To Amount,Transaction Kind\n2023-01-20 10:00:00,Convert,ETH,-1,USD,1500,crypto_exchange",
    'binance'=>"Date(UTC),Pair,Side,Price,Executed,Amount,Fee\n2023-01-20 10:00:00,ETHUSDT,BUY,1500,1ETH,1500USDT,0.01ETH",
    'coinbase'=>"trade id,product,side,created at,size,price,fee,price/fee/total unit\n11,ETH-USD,BUY,2023-01-20T10:00:00Z,1,1500,5,USD",
    'poloniex'=>"Date,Market,Side,Amount,Total,Fee Currency,Fee Total\n2023-01-20 10:00:00,ETH/USDT,SELL,1,1500,USDT,5"
];
$net=['ndax'=>'60.28873','kraken'=>'0.098','bitso'=>'29990','cryptocom'=>'1500','binance'=>'0.99','coinbase'=>'1','poloniex'=>'1495'];
foreach ($exports as $name=>$file) {
    $rows=Supplement::parse($file,$name);
    ok(count($rows)===1 && reset($rows)['in']===$net[$name],$name.' native net credit');
}
$ledgerCsv="ASSET,ASSET_CLASS,AMOUNT,BALANCE,TYPE,TX_ID,DATE\n"
    ."CAD,FIAT,-0.12,0,TRADE / FEE,10,2024-10-09T01:59:10.347Z\n"
    ."BTC,CRYPTO,-0.001,0,TRADE,11,2024-10-09T01:59:10.346Z\n"
    ."CAD,FIAT,60.40873,0,TRADE,12,2024-10-09T01:59:10.346Z";
$nd=[$ledgerCsv,$exports['ndax']];
$map=array_combine(array_map(fn($x)=>hash('sha256',$x),$nd),$nd);
$merged=Supplement::events($map,'ndax');
ok(count($merged)===1 && reset($merged)['execution']['cost']==='60.40873','NDAX exact ledger plus rounded trade display');
$kr="txid,refid,time,type,asset,amount,fee,balance,feecurrency\n"
    ."L1,R,2016-11-04 13:36:19,trade,ETH,-3,0,0,\n"
    ."L2,R,2016-11-04 13:36:19,trade,BTC,0.1,0.002,0,BTC";
$krDocs=[$kr,$exports['kraken']];
ok(count(Supplement::events(array_combine(array_map(fn($x)=>hash('sha256',$x),$krDocs),$krDocs),'kraken'))===1,'Kraken paired ledger and split trade export');
blocked(fn()=>Supplement::parse(explode("\nL2",$kr)[0],'kraken'),'unpaired debit rejected');
// Existing API evidence can have a different settlement time but the same stable fill ID.
$shifted="timestamp,from_currency,from_amount,to_currency,to_amount,conversion_id\n1660000036,USD,100,ATOM,9.9,t\n";
ok(str_contains($s->upload($venue,$shifted,0,false)['summary'][0],'(API)'),'fill identity overrides clock differences');
$empty=$l->createAccount('ndax','Withdraw');
$receipt=$s->upload($empty,$exports['ndax'],0,true);
$s->upload($empty,$exports['ndax'],0,true,true);
$docs=Numbers::decode($l->accountSnapshot($empty)['account']['supplementary_json']);
ok(!Supplement::events($docs,'ndax') && isset($docs['-'.$receipt['digest']]),'withdrawal retains source for audit');
blocked(fn()=>$s->upload($empty,$exports['ndax'],0,true,true),'withdrawal cannot be replayed');
