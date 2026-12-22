<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,BalanceResidual,Numbers,Reconciler};
use Trademinator\Client\M4\{MarketRules,LiveFeed,BinanceOrderBook,BinancePro,NdaxRest,NdaxPro};
use Trademinator\Client\M5\{BalanceSnapshot,Rules};
use Trademinator\Client\M6\Performance;
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){throw new RuntimeException($label);}++$n;echo 'PASS '.$label.PHP_EOL;}
function refuses(callable $f,string $label):void{try{$f();}catch(Throwable){check(true,$label);return;}throw new RuntimeException($label);}
$a=['BTC'=>['total'=>'1.50','free'=>'1','used'=>'0.50'],'USD'=>['total'=>'2','free'=>'2','used'=>'0']];
$b=['USD'=>['free'=>'2.00','used'=>'0.000','total'=>'2'],'BTC'=>['used'=>'0.5','total'=>'1.5','free'=>'1.0']];
check(BalanceSnapshot::same($a,$b),'currency order, field order and decimal formatting do not abort execution');
$b['BTC']['free']='0.9';$b['BTC']['used']='0.6';check(!BalanceSnapshot::same($a,$b),'reservation change with unchanged total still aborts');
$b=$a;$b['BTC']['total']='1.500000000000000000000001';$b['BTC']['free']='1.000000000000000000000001';check(!BalanceSnapshot::same($a,$b),'one unit at ledger precision remains a genuine balance change');
$b=$a;unset($b['USD']);check(!BalanceSnapshot::same($a,$b),'missing currency is not silently treated as zero');
$b=$a;unset($b['BTC']['used']);refuses(fn()=>BalanceSnapshot::same($a,$b),'missing wallet fields fail closed');
$b=$a;$b['BTC']['free']='1.1';refuses(fn()=>BalanceSnapshot::same($a,$b),'inconsistent free and used balances fail closed');
$market=['symbol'=>'BTC/USD','spot'=>true,'active'=>true,'precision'=>['price'=>'0.01','amount'=>'0.001'],
 'limits'=>['amount'=>['min'=>'0.01'],'cost'=>['min'=>'1']],'maker'=>'0.001','taker'=>'0.002','feeSide'=>'quote','percentage'=>true];
$paper=MarketRules::from($market,\ccxt\TICK_SIZE);$live=Rules::from($market,\ccxt\TICK_SIZE,$market);
foreach(['tick_size','amount_step','minimum_amount','minimum_cost','minimum_model','market_status','fee_asset'] as $field){check($paper[$field]===$live[$field],'paper/live share '.$field);}
foreach(['amount','cost'] as $field){$bad=$market;unset($bad['limits'][$field]['min']);refuses(fn()=>MarketRules::from($bad,\ccxt\TICK_SIZE),'missing '.$field.' limit is unknown, not zero');}
$zero=$market;$zero['limits']['amount']['min']='0';$zero['limits']['cost']['min']='0';$rules=MarketRules::from($zero,\ccxt\TICK_SIZE);
check($rules['minimum_cost']==='0' && $rules['minimum_amount']==='0.001' && $rules['minimum_cost_status']==='explicit_zero','explicit zero minima remain supported');
$unknown=$market;$unknown['active']=null;refuses(fn()=>MarketRules::from($unknown,\ccxt\TICK_SIZE),'unknown market activity cannot authorize paper orders');
$book=['symbol'=>'BTC/USD','bids'=>[['99','1']],'asks'=>[['100','1']]];
check(MarketRules::from($unknown,\ccxt\TICK_SIZE,[],'bitso',$book)['market_status']==='provisional_order_book','Bitso retains its evidence-backed availability exception');
$unknown['active']=false;refuses(fn()=>MarketRules::from($unknown,\ccxt\TICK_SIZE,[],'bitso',$book),'book evidence never overrides explicitly inactive market');
$crypto=$market;$crypto['limits']['cost']['min']=null;$crypto['limits']['amount']['min']=null;
check(MarketRules::from($crypto,\ccxt\TICK_SIZE,[],'cryptocom',$book)['minimum_cost']==='1','paper shares the existing Crypto.com USD exception');
MarketRules::assertCompatible($paper,$paper);check(true,'recorded matching paper rules remain usable');
$loose=$paper;$loose['minimum_cost']='0';refuses(fn()=>MarketRules::assertCompatible($loose,$paper),'legacy loose rules pause new activity without rewriting replay');
check($loose['minimum_cost']==='0','compatibility inspection leaves historical settings unchanged');
foreach([new BinancePro(),new NdaxRest(),new NdaxPro()] as $client){check($client->number==='strval','custom public clients default to exact numeric strings');}
$book=new BinanceOrderBook([],5);$p1='1.000000000000000000000001';$p2='1.000000000000000000000002';
$book->reset(['bids'=>[[$p1,'1'],[$p2,'2']],'asks'=>[['2','3']]]);
check(count($book['bids'])===2 && $book['bids'][0][0]===$p2,'adjacent 24-place prices retain distinct correctly ordered bid levels');
$book['bids']->storeArray([$p2,'0.000']);check(count($book['bids'])===1 && $book['bids'][0][0]===$p1,'string decimal zero deletes the exact matching book level');
$copy=$book->copy();$copy['bids']->storeArray([$p2,'3']);check($copy['bids'][0][0]===$p2 && count($book['bids'])===1,'copied decimal sides retain direction and independent storage');
$ndax=new NdaxPro();$payload='[[2,1,1700000000000,0,0,1,1.000000000000000000000002,8,0.000000000000000000000001,0]]';
$rows=$ndax->parse_json($payload);$ndax->handle_book_deltas($book,$rows);
check($book['bids'][0][0]===$p2 && $book['bids'][0][1]==='0.000000000000000000000001' && is_int($book['timestamp']),'NDAX unquoted JSON decimals and deltas stay exact while timestamps stay integers');
$ndax->markets_by_id=['8'=>[['id'=>'8','symbol'=>'BTC/CAD','spot'=>true]]];
$ndax->orderbooks=['BTC/CAD'=>new BinanceOrderBook([],5)];
$receiver=new class extends \ccxt\pro\Client {
    public $book=null;
    public function __construct(){}
    public function resolve($result,$message_hash){$this->book=$result;return $result;}
};
$ndax->handle_message($receiver,['m'=>3,'i'=>2,'n'=>'Level2UpdateEvent','o'=>$payload]);
check($receiver->book['bids'][0][0]===$p2 && $receiver->book['bids'][0][1]==='0.000000000000000000000001','NDAX nested WebSocket dispatcher preserves exact price and size');
check(Performance::feeShare('2','1000')===0.2,'fee ratio measures the same executed notional independently of profit');
check(Performance::feeShare('-1','1000')===-0.1,'net rebates produce an honestly negative trading-cost ratio');
check(Performance::feeShare('1','0')===null && Performance::feeShare(null,'100')===null && Performance::feeShare('1','100',false)===null,'zero turnover, missing valuation and incomplete history do not fabricate fee ratios');
$db=new Database(':memory:');$l=new Ledger($db);$a=$l->createAccount('fixture','Rounding review',null,['USD'=>'100']);$r=new Reconciler($db);
$actual='99.999999999999999999999999';$batch=['at_ms'=>1700000000000,'since_ms'=>0,'complete'=>true,'orders'=>[],'trades'=>[],'operations'=>[],'prices'=>[],
 'balances'=>['USD'=>['total'=>$actual,'free'=>$actual,'used'=>'0']]];$settings=['account_id'=>$a,'valuation_quote'=>'USD','currency_markets'=>[],'history_since_ms'=>0];
$result=$r->apply($a,$batch,$settings);$residual=$result['discrepancies']['USD'];
check(!$result['reconciled'] && $residual['delta']==='-0.000000000000000000000001' && !$residual['automatic_correction'],'one-unit dust stays unreconciled and is never automatically forgiven');
check($residual['rounding_status']==='unproven' && $residual['review']['snapshot_complete'],'review distinguishes a complete capture from proof of rounding');
check((int)$db->pdo()->query('SELECT count(*) FROM operations')->fetchColumn()===0,'observing dust never manufactures a deposit or withdrawal');
refuses(fn()=>$r->adjustment($a,'USD',$actual,null,'Reviewed','token',['reference'=>'','residual'=>$residual]),'rounding approval requires external evidence');
$review=['reference'=>'Exchange statement case 123','residual'=>$residual,'approved_by'=>'operator','automatic'=>false];
$stale=$review;$stale['residual']['expected']='101';refuses(fn()=>$r->adjustment($a,'USD',$actual,null,'Reviewed','token',$stale),'stale residual cannot authorize a correction');
$applied=$r->adjustment($a,'USD',$actual,null,'Statement confirms the exact rounding debit','token',$review);
check($applied['reconciliation_required'] && !$l->accountState($a)['reconciled'],'approved correction still requires a fresh reconciliation');
check($r->apply($a,$batch,$settings)['reconciled'],'fresh exchange evidence reconciles exactly after the reviewed posting');
$row=$db->pdo()->query('SELECT * FROM operations')->fetch();$meta=Numbers::decode($row['metadata_json'])['m3'];
check($meta['origin']==='rounding_adjustment' && $meta['rounding_adjustment']['reference']==='Exchange statement case 123' && $meta['rounding_adjustment']['residual']===$residual,'correction retains original residual and approval evidence');
refuses(fn()=>$r->adjustment($a,'USD',$actual,null,'Duplicate','token',$review),'retry cannot duplicate an already balanced correction');
$copy=new Database(':memory:');(new Ledger($copy))->restoreAccountSnapshot($l->accountSnapshot($a));(new Accounting($copy))->rebuild($a);
check((new Ledger($copy))->expectedBalances($a)===$l->expectedBalances($a),'recovery and replay preserve the exact rounding posting');
$many=$batch;$many['trades']=[];for($i=0;$i<50;$i++){$many['trades'][]=['id'=>(string)$i,'order'=>'o','timestamp'=>$i,'fees'=>[['currency'=>'USD','cost'=>'0.01']]];}
$info=BalanceResidual::describe('USD','1','0.99',$many);check(count($info['review']['fee_examples'])===20 && $info['review']['fee_records']===50,'diagnostic fee evidence is bounded without hiding the full count');
// Approved rounding corrections are expenses, not fabricated external capital flows.
$reportDir=sys_get_temp_dir().'/rounding-report-'.bin2hex(random_bytes(6));mkdir($reportDir,0700,true);
$db->pdo()->prepare('UPDATE operations SET occurred_at=? WHERE id=?')->execute([Numbers::iso(1700000000000),$applied['operation_id']]);
$report=Performance::report($db->pdo(),$reportDir,['mode'=>'live','account'=>$a,'from'=>'2023-11-14','to'=>'2023-11-14','timezone'=>'UTC'],false);
check(bccomp($report['period']['summary']['contributions'],'0',24)===0 && bccomp($report['period']['summary']['roundingExpenses'],'0.000000000000000000000001',24)===0,
    'rounding debit is reported as an expense without changing external contributions');
check($report['period']['transactions'][0]['kind']==='rounding correction','rounding posting has an explicit report label');
// A credited inventory unit still needs a reviewed cost; rollback retains no synthetic record.
$b=$l->createAccount('fixture','Incoming rounding');$marketId=$l->registerMarket($b,'BTC/USD','BTC','USD');
$incoming=BalanceResidual::describe('BTC','0','0.000000000000000000000001',$batch);
$approval=['reference'=>'Exchange credit statement','residual'=>$incoming,'approved_by'=>'operator','automatic'=>false];
refuses(fn()=>$r->adjustment($b,'BTC',$incoming['actual'],null,'Credit review','token',$approval),'incoming inventory correction cannot invent acquisition cost');
$before=$l->accountSnapshot($b);
try{$db->transaction(function()use($r,$b,$incoming,$approval){$r->adjustment($b,'BTC',$incoming['actual'],'1000','Credit review','token',$approval);throw new RuntimeException('rollback');});}catch(RuntimeException $e){if($e->getMessage()!=='rollback'){throw $e;}}
check($l->accountSnapshot($b)===$before,'rollback removes both the rounding posting and derived inventory changes');
$r->adjustment($b,'BTC',$incoming['actual'],'1000','Credit review','token',$approval);
$lot=$l->marketLots($marketId)[0];
check($lot['unit_cost']==='1000' && $lot['origin']['basis']['source']==='user','approved incoming cost remains explicitly user-reviewed in acquisition evidence');
echo $n.' execution consistency checks passed'.PHP_EOL;
