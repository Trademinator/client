<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,Fees,FinancialSemantics,FinancialCorrection,Normalize,Numbers,Prices,Reconciler,Lots};
use Trademinator\Client\M4\{Store,Settings,Report};
use function React\Async\await;
use function React\Promise\resolve;
$n=0;
function check(bool $value,string $message):void{global $n;if(!$value){throw new RuntimeException($message);}++$n;echo 'PASS '.$message.PHP_EOL;}
function rejects(callable $f,string $message):void{try{$f();}catch(Throwable){check(true,$message);return;}throw new RuntimeException($message);}
final class PriceFixture{
    public string $id='fixture';public array $markets=['BTC/USD'=>[]];public array $has=['fetchOHLCV'=>true];public array $timeframes=['1d'=>'1d'];
    public function load_markets():object{return resolve($this->markets);}
    public function fetch_ohlcv($symbol,$period,$start,$limit):object{return resolve([[$start,'100','250','50','200','1']]);}
}
$client=new PriceFixture();$prices=new Prices($client,['public_price_exchanges'=>[],'coingecko_ids'=>[]],1000);
$p=await($prices->estimate('BTC','USD',300000));
check($p['price']==='100' && $p['requires_confirmation'] && $p['price_time_ms']===0,'daily estimate uses opening price and requires confirmation');
$client->timeframes=['1m'=>'1m'];$prices=new Prices($client,['public_price_exchanges'=>[],'coingecko_ids'=>[]],1000);
$p=await($prices->estimate('USD','BTC',300000));
check($p['price']==='0.01' && !$p['requires_confirmation'],'inverse minute estimate uses reciprocal opening price');
$client->markets=['BTC/USDT'=>[],'USDT/USD'=>[]];$client->timeframes=['1d'=>'1d'];$prices=new Prices($client,['public_price_exchanges'=>[],'coingecko_ids'=>[]],1000);
$p=await($prices->estimate('BTC','USD',300000));
check($p['price']==='10000' && count($p['legs'])===2 && $p['requires_confirmation'],'bridged prices retain both legs and coarse-price review');
check(Normalize::fees(['fees'=>[['currency'=>'USD','cost'=>'-0.10']]])===[['currency'=>'USD','cost'=>'-0.1']],'signed decimal fees preserve maker credit');
check(Fees::decimal(-1)==='-1' && Fees::decimal(-0.00000001)==='-0.00000001','integer and scientific float rebates normalize at the fee boundary');
rejects(fn()=>Numbers::decimal('-1'),'ordinary financial amounts remain unsigned');
rejects(fn()=>Normalize::operation(['id'=>'a','status'=>'ok','currency'=>'BTC','amount'=>'1','timestamp'=>1000,'fees'=>[['currency'=>'BTC','cost'=>'-0.1']]],'deposit'),'funding credit without incoming movement evidence fails explicitly');
$events=[];foreach(['2','10','1a'] as $id){$events[]=['at'=>'2026-01-01','priority'=>1,'sequence'=>[$id],'key'=>$id];}
foreach([[$events[0],$events[1],$events[2]],[$events[1],$events[2],$events[0]],[$events[2],$events[0],$events[1]]] as $permutation){usort($permutation,FinancialSemantics::event(...));check(array_column($permutation,'key')===['10','1a','2'],'mixed exchange IDs have a deterministic total order');}
function fixtureTrade(string $id,string $side,string $amount,string $price,int $time,array $fees):array{return ['id'=>$id,'order'=>'order-'.$id,'symbol'=>'BTC/USD','side'=>$side,'timestamp'=>$time,'amount'=>$amount,'price'=>$price,'cost'=>Numbers::decimal(bcmul($amount,$price,24)),'fees'=>$fees];}
function fixtureBatch(array $trades,array $totals):array{$balances=[];foreach($totals as $c=>$q){$balances[$c]=['total'=>$q,'free'=>$q,'used'=>'0'];}return ['at_ms'=>10000,'since_ms'=>0,'complete'=>true,'trades'=>$trades,'orders'=>array_map(fn($t)=>['id'=>$t['order'],'symbol'=>$t['symbol'],'side'=>$t['side'],'type'=>'LIMIT','status'=>'filled','amount'=>$t['amount'],'filled'=>$t['amount'],'price'=>$t['price'],'cost'=>$t['cost'],'timestamp'=>$t['timestamp'],'client_order_id'=>null],$trades),'operations'=>[],'balances'=>$balances,'prices'=>[]];}
function fixtureSettings(string $id):array{return ['account_id'=>$id,'valuation_quote'=>'USD','history_since_ms'=>0,'currency_markets'=>[],'public_price_exchanges'=>[],'coingecko_ids'=>[]];}
foreach([
    ['BUY','BTC','-0.1',['BTC'=>'1.1','USD'=>'900'],'1.1','100'],
    ['BUY','USD','-1',['BTC'=>'1','USD'=>'901'],'1','99'],
] as [$side,$currency,$fee,$wallet,$quantity,$cost]){
    $db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Rebates',null,['USD'=>'1000']);
    $batch=fixtureBatch([fixtureTrade('buy',$side,'1','100',1000,[['currency'=>$currency,'cost'=>$fee]])],$wallet);
    check((new Reconciler($db))->apply($id,$batch,fixtureSettings($id))['reconciled'],'BUY rebate wallet reconciles in '.$currency);
    $market=$db->pdo()->query("SELECT id FROM markets WHERE symbol='BTC/USD'")->fetchColumn();$lot=$ledger->marketLots($market)[0];
    check($lot['quantity']===$quantity && $lot['cost_amount']===$cost,'BUY rebate adjusts acquired quantity or quote cost exactly');
}
foreach([['BTC','-0.1',['BTC'=>'1.1','USD'=>'950'],'0.9'],['USD','-1',['BTC'=>'1','USD'=>'951'],'1']] as [$currency,$fee,$wallet,$matched]){
    $db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Sale rebates',null,['USD'=>'1000']);
    $trades=[fixtureTrade('buy','BUY','2','100',1000,[]),fixtureTrade('sell','SELL','1','150',2000,[['currency'=>$currency,'cost'=>$fee]])];
    check((new Reconciler($db))->apply($id,fixtureBatch($trades,$wallet),fixtureSettings($id))['reconciled'],'SELL rebate wallet reconciles in '.$currency);
    check($db->pdo()->query('SELECT quantity FROM buys_vs_sells')->fetchColumn()===$matched,'SELL rebate consumes the exact net base debit');
}
// Preserve both network/deposit fee cost and the unchanged acquisition prices of moved lots.
$db=new Database(':memory:');$ledger=new Ledger($db);$math=new Accounting($db);$a=$ledger->createAccount('fixture','Transfer source',null,['USD'=>'1000']);$b=$ledger->createAccount('fixture','Transfer receiver');
$withdrawal=['id'=>'withdrawal:fee','kind'=>'withdrawal','currency'=>'BTC','amount'=>'2','fees'=>[['currency'=>'BTC','cost'=>'0.2']],'timestamp'=>3000,'txid'=>'tx','address'=>null,'tag'=>null,'network'=>'BTC'];
$deposit=array_replace($withdrawal,['id'=>'deposit:fee','kind'=>'deposit','fees'=>[['currency'=>'BTC','cost'=>'0.1']],'timestamp'=>4000]);
$batch=fixtureBatch([fixtureTrade('older','BUY','2','100',1000,[]),fixtureTrade('newer','BUY','2','200',2000,[])],['BTC'=>'1.8','USD'=>'400']);$batch['operations']=[$withdrawal];
(new Reconciler($db))->apply($a,$batch,fixtureSettings($a));
$batch=fixtureBatch([],['BTC'=>'1.9']);$batch['operations']=[$deposit];$batch['prices'][$deposit['id']]=['price'=>'999','source'=>'fixture'];
(new Reconciler($db))->apply($b,$batch,fixtureSettings($b));
$w=$math->rows('SELECT * FROM operations WHERE account_id=?',[$a])[0];$d=$math->rows('SELECT * FROM operations WHERE account_id=?',[$b])[0];
$transfers=new \Trademinator\Client\M3\Transfers($db,\Trademinator\Client\M3\Settings::validate([]));$transfers->link($w['id'],$d['id'],true);
$w=$math->rows('SELECT * FROM operations WHERE id=?',[$w['id']])[0];$fees=Numbers::decode($w['metadata_json'])['m3']['transfer']['fee_consumptions'];$feeCost='0';foreach($fees as $fee){$feeCost=Numbers::add($feeCost,$fee['cost']);}
$target=$math->rows('SELECT id FROM markets WHERE account_id=?',[$b])[0]['id'];$lot=$ledger->marketLots($target)[0];
check($feeCost==='40' && $lot['cost_amount']==='380' && $lot['unit_cost']==='200','moved lot basis plus fee consumption conserves all 420 of withdrawn basis');
check($transfers->link($w['id'],$d['id'],true)['idempotent'],'linked transfer fee evidence remains idempotent');
$method=new ReflectionMethod(Accounting::class,'acquisitionBasis');
$conversion=['kind'=>'deposit','id'=>'conversion','currency'=>'BTC','amount'=>'4','fees'=>[['currency'=>'BTC','cost'=>'1']],'timestamp'=>2000,'exchange_event'=>['kind'=>'conversion','id'=>'conv','debit'=>['currency'=>'USD','amount'=>'100','timestamp'=>1000]]];
$basis=$method->invoke(null,['prices'=>[]],$conversion,['quote_currency'=>'USD']);
$row=['id'=>'conversion','amount'=>'4','price_basis'=>$basis['price'],'occurred_at'=>Numbers::iso(2000),'metadata_json'=>Numbers::json(['m3'=>['fees'=>$conversion['fees'],'basis'=>$basis,'evidence'=>$conversion]])];
$lots=Lots::acquisition($row,['base_currency'=>'BTC','quote_currency'=>'USD']);
check($basis['net_quantity']==='3' && $lots[0]['quantity']==='3' && $lots[0]['cost_amount']==='100','conversion divides by net quantity and preserves exact total basis despite unit rounding');
// Third-asset credits are inventory, with unknown cost until explicitly reviewed.
$db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Other rebates',null,['USD'=>'1000']);
(new Reconciler($db))->apply($id,fixtureBatch([fixtureTrade('buy','BUY','1','100',1000,[['currency'=>'BNB','cost'=>'-0.1']])],['BTC'=>'1','BNB'=>'0.1','USD'=>'900']),fixtureSettings($id));
$market=$db->pdo()->query("SELECT id FROM markets WHERE base_currency='BNB'")->fetchColumn();$lot=$ledger->marketLots($market)[0];
check($lot['quantity']==='0.1' && $lot['cost_amount']===null,'third-asset rebate creates evidence-linked inventory with unknown basis');
$dir=sys_get_temp_dir().'/financial-correctness-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$correction=new FinancialCorrection($db,$dir);$audit=$correction->audit();$plan=$audit['plan'];$plan['reason']='Reviewed fixture credit';$plan['rebates']=[['order_id'=>$lot['source_id'],'trade_id'=>'buy','currency'=>'BNB','quote'=>'USD','price'=>'200','reason'=>'Timestamp price evidence']];
$before=$ledger->accountSnapshot($id);$prepared=$correction->prepare($plan);
check($ledger->accountSnapshot($id)===$before,'historical correction preview leaves live state unchanged');
$report=$correction->apply($plan);$lot=$ledger->marketLots($market)[0];
check($lot['cost_amount']==='20' && $report['fresh_reconciliation_required'] && !$ledger->accountState($id)['reconciled'],'reviewed rebate basis applies atomically and requires fresh reconciliation');
rejects(fn()=>$correction->apply($plan),'stale correction plan is rejected');
// A legacy price is explicitly retained or replaced; never silently overwritten.
$db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Historical');$market=$ledger->registerMarket($id,'BTC/USD','BTC','USD');
$op=$ledger->recordOperation(['account_id'=>$id,'market_id'=>$market,'exchange_operation_id'=>'old','kind'=>'deposit','currency'=>'BTC','amount'=>'1','price_basis'=>'200','occurred_at'=>Numbers::iso(1000),'metadata'=>['m3'=>['basis'=>['price'=>'200','quote'=>'USD','source'=>'ccxt:fixture','at_ms'=>1000,'estimated'=>true]]]]);
$correction=new FinancialCorrection($db,$dir);$audit=$correction->audit();$plan=$audit['plan'];$plan['reason']='Remove closing-price lookahead';
rejects(fn()=>$correction->prepare($plan),'unreviewed old estimate blocks migration');
$plan['operations'][$op]=['action'=>'replace','reason'=>'Verified candle open','basis'=>['price'=>'100','quote'=>'USD','source'=>'ccxt:fixture','at_ms'=>1000]];
$correction->apply($plan);check($ledger->marketLots($market)[0]['cost_amount']==='100','reviewed historical opening-price correction updates lot basis');
$meta=Numbers::decode($db->pdo()->query('SELECT metadata_json FROM operations')->fetchColumn());check($meta['m3']['financial_reviews'][0]['before']['price_basis']==='200','original price survives in immutable review evidence');
// A corrected archived acquisition changes historical sales and the current carry, not the archive.
$archiveDir=$dir.'/archived';mkdir($archiveDir,0700,true);$db=new Database($archiveDir.'/client.sqlite');$ledger=new Ledger($db);$math=new Accounting($db);
$id=$ledger->createAccount('fixture','Archived price');$math->execute('UPDATE exchange_accounts SET created_at=? WHERE id=?',[Numbers::iso(0),$id]);
$batch=fixtureBatch([fixtureTrade('sale','SELL','1','300',3000,[])],['BTC'=>'9','USD'=>'300']);
$deposit=['id'=>'deposit:archived','kind'=>'deposit','currency'=>'BTC','amount'=>'10','fees'=>[],'timestamp'=>1000,'txid'=>null,'address'=>null,'tag'=>null,'network'=>null];
$batch['operations']=[$deposit];$batch['prices'][$deposit['id']]=['price'=>'200','quote'=>'USD','source'=>'user','at_ms'=>1000,'estimated'=>false];
check((new Reconciler($db))->apply($id,$batch,fixtureSettings($id))['reconciled'],'archived correction fixture reconciles');
$archivedOperation=$db->pdo()->query('SELECT id FROM operations')->fetchColumn();
$points=new \Trademinator\Client\M3\HardPoints($db,$archiveDir);$candidate=$points->capture($id);
check($candidate['eligible'],'reviewed acquisition permits historical checkpoint');$batch['at_ms']=$candidate['cutoff_ms']+1;
check($points->verifyPending($id,$batch)['verification']==='verified','historical checkpoint receives fresh verification');$points->promote($id,$candidate['token']);
$archive=$archiveDir.'/hard-points/'.$id.'/'.$candidate['id'].'/hard.json';$digest=hash_file('sha256',$archive);
$correction=new FinancialCorrection($db,$archiveDir);$audit=$correction->audit();$plan=$audit['plan'];$plan['reason']='Reviewed archived candle correction';$op=$archivedOperation;check($audit['price_reviews']===[],'previously user-confirmed prices are not automatically reopened');
$plan['operations'][$op]=['action'=>'replace','reason'=>'Opening-price evidence','basis'=>['price'=>'100','quote'=>'USD','source'=>'ccxt:fixture','at_ms'=>1000]];
$prepared=$correction->prepare($plan);$correction->apply($plan);
$market=$db->pdo()->query("SELECT id FROM markets WHERE symbol='BTC/USD'")->fetchColumn();
check($ledger->marketLots($market)[0]['cost_amount']==='900','archived correction updates current carried basis');
check(hash_file('sha256',$archive)===$digest,'published hard point remains byte-for-byte unchanged');
$expanded=(new \Trademinator\Client\M3\History($db,$archiveDir))->expand();
check((new Ledger($expanded))->marketLots($market)[0]['cost_amount']==='900','archive expansion preserves the corrected price on restart');
$archiveDb=new PDO('sqlite:'.$archiveDir.'/hard-points/'.$id.'/'.$candidate['id'].'/archive.sqlite');
$row=$archiveDb->query('SELECT * FROM operations')->fetch(PDO::FETCH_ASSOC);
$row=\Trademinator\Client\M3\HistoricalCorrections::row([$db->pdo()],'operations',$row);
check($row['price_basis']==='100','archive-aware movement reads overlay the reviewed basis');
$point=Numbers::decode($db->pdo()->query('SELECT hard_t0_json FROM exchange_accounts')->fetchColumn());
$point['cost_corrections'][]=['operations'=>[$row['id']=>$row['metadata_json']]];
$math->execute('UPDATE exchange_accounts SET hard_t0_json=? WHERE id=?',[Numbers::json($point),$id]);
$raw=$archiveDb->query('SELECT * FROM operations')->fetch(PDO::FETCH_ASSOC);
check(\Trademinator\Client\M3\HistoricalCorrections::row([$db->pdo()],'operations',$raw)['price_basis']==='100','later metadata-only correction does not hide an earlier reviewed price');

$sale=$archiveDb->query('SELECT * FROM orders')->fetch(PDO::FETCH_ASSOC);
$sale=\Trademinator\Client\M3\HistoricalCorrections::row([$db->pdo()],'orders',$sale);
$receipts=Numbers::decode($sale['metadata_json'])['m3']['profit_accounting'];$receipt=\Trademinator\Client\M3\ReceiptStore::read($db->pdo(),reset($receipts));
check($receipt['total_basis']==='100' && $receipt['realized_profit']==='200','historical sale reads expose corrected basis and profit');
$before=$ledger->accountSnapshot($id);$audit=$correction->audit();$plan=$audit['plan'];$plan['reason']='Rollback probe';
try{$db->transaction(function()use($correction,$plan){$correction->apply($plan);throw new RuntimeException('rollback');});}catch(RuntimeException $e){if($e->getMessage()!=='rollback'){throw $e;}}
check($ledger->accountSnapshot($id)===$before,'rollback restores all correction projections and version evidence');
$config=Settings::validate(['account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD','balances'=>['USD'=>'1000','XRP'=>'0'],'markets'=>['XRP/USD'=>['tick_size'=>'0.01','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1','period_ms'=>1000,'evaluation_ms'=>1000]]]);
$store=new Store($dir.'/paper');$store->create('legacy',$config,true);$store->apply('legacy',['id'=>'c1','type'=>'candle','time_ms'=>1000,'symbol'=>'XRP/USD','ohlcv'=>[0,'2','2.1','1.9','2','100']]);
$old=$store->run('legacy');check(!Report::build($old)['comparable_to_live'],'legacy paper results are explicitly noncomparable');
check($store->replay('legacy','legacy-replay')['matched'],'legacy replay remains byte-for-byte faithful');
$result=$store->compareCurrent('legacy','current-comparison');check($result['report']['comparable_to_live'] && $store->run('legacy')===$old,'current-engine comparison is a separate run preserving the original');
echo $n.' financial correctness checks passed'.PHP_EOL;
