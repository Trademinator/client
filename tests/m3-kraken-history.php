<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use React\Promise\PromiseInterface;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,KrakenReadClient,Reconciler,Settings,SyncDiagnostics};
use Trademinator\Client\M5\CcxtSnapshot;
use function React\Promise\resolve;
use function React\Async\await;

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;
    if (!$ok) { throw new RuntimeException($message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
function refuses(callable $fn,string $message,?string $expected=null):void {
    try { $fn(); } catch (Throwable $e) { check($expected===null||$e->getMessage()===$expected,$message.' ('.get_class($e).')');return; }
    check(false,$message);
}

function rawTrade(string $order,string $side,string $qty,string $price,string $cost,string $fee,int $at):array {
    return ['ordertxid'=>$order,'postxid'=>'fixture-position','pair'=>'XRPUSD','time'=>$at,'type'=>$side,
        'ordertype'=>'limit','price'=>$price,'cost'=>$cost,'fee'=>$fee,'vol'=>$qty,'margin'=>'0','misc'=>'','maker'=>false];
}
function rawLedger(string $trade,string $asset,string $amount,string $fee,int $at):array {
    return ['refid'=>$trade,'time'=>$at,'type'=>'trade','aclass'=>'currency','asset'=>$asset,'amount'=>$amount,'fee'=>$fee,'balance'=>'100'];
}
function rawOrder(string $side,string $amount,string $filled,string $price,string $status,array $trades,int $at):array {
    return ['opentm'=>$at,'closetm'=>$at+1,'status'=>$status,'vol'=>$amount,'vol_exec'=>$filled,'price'=>$price,
        'cost'=>'0','fee'=>'0','descr'=>['pair'=>'XRPUSD','type'=>$side,'ordertype'=>'limit','price'=>$price,
            'price2'=>'0','leverage'=>'none','order'=>$side.' '.$amount.' XRPUSD @ limit '.$price],
        'oflags'=>'fciq','trades'=>$trades,'stopprice'=>'0','limitprice'=>'0'];
}

final class KrakenFixture extends KrakenReadClient
{
    public array $calls=[],$tradePages=[],$ledgerPages=[],$fixtureOrders=[],$fixtureOpen=[];
    public array $fixtureWallet=['total'=>['USD'=>'96.96','XRP'=>'1.98'],'free'=>['USD'=>'96.96','XRP'=>'1.98'],'used'=>['USD'=>'0','XRP'=>'0']];
    public function __construct() {
        parent::__construct(['apiKey'=>'fixture-only','secret'=>base64_encode('fixture-only-secret'),'number'=>'strval','enableRateLimit'=>false]);
        $this->set_markets([['id'=>'XRPUSD','symbol'=>'XRP/USD','base'=>'XRP','quote'=>'USD','baseId'=>'XXRP','quoteId'=>'ZUSD',
            'spot'=>true,'type'=>'spot','precision'=>['amount'=>'0.000001','price'=>'0.00001'],'limits'=>[],
            'info'=>['altname'=>'XRPUSD','wsname'=>'XRP/USD']]]);
        $this->has['fetchTicker']=false;
        $this->tradePages=[
            ''=>['trades'=>['T3'=>rawTrade('O2','sell','1','3','3','0.03',4000),
                'T2'=>rawTrade('O1','buy','2','2','4','0.04',3000)],'cursor'=>['next'=>'trade-next'],'count'=>0],
            'trade-next'=>['trades'=>['T1'=>rawTrade('O1','buy','1','2','2','0.02',2000)],'count'=>0],
        ];
        $this->ledgerPages=[
            ''=>['ledger'=>['L6'=>rawLedger('T3','ZUSD','3','0',4000),
                'L5'=>rawLedger('T3','XXRP','-1','0.01',4000),
                'L4'=>rawLedger('T2','ZUSD','-4','0.04',3000)],'cursor'=>['next'=>'ledger-next'],'count'=>null],
            'ledger-next'=>['ledger'=>['L3'=>rawLedger('T2','XXRP','2','0',3000),
                'L2'=>rawLedger('T1','ZUSD','-2','0',2000),
                'L1'=>rawLedger('T1','XXRP','1','0.01',2000)],'count'=>null],
        ];
        $this->fixtureOrders=['O1'=>rawOrder('buy','3','3','2','closed',['T1','T2'],2000),
            'O2'=>rawOrder('sell','2','1','3','canceled',['T3'],4000)];
    }
    public function fetch($url,$method='GET',$headers=null,$body=null) {
        $path=basename(parse_url($url,PHP_URL_PATH));
        $params=[];
        if (is_string($body)) {
            if (str_starts_with($body,'{')) { $params=json_decode($body,true,32,JSON_THROW_ON_ERROR); }
            else { parse_str($body,$params); }
        }
        if ($method!=='POST'||!isset($headers['API-Key'],$headers['API-Sign'],$params['nonce'])) {
            throw new RuntimeException('Fixture expected signed read-only Kraken POST.');
        }
        unset($params['nonce']);
        $this->calls[]=[$path,$params];
        $result=match($path) {
            'TradesHistory'=>$this->tradePages[$params['cursor']??'']??throw new RuntimeException('Unexpected trade cursor.'),
            'Ledgers'=>$this->ledgerPages[$params['cursor']??'']??throw new RuntimeException('Unexpected ledger cursor.'),
            'OpenOrders'=>['open'=>$this->fixtureOpen],
            'QueryOrders'=>array_intersect_key($this->fixtureOrders,array_flip(explode(',',(string)($params['txid']??'')))),
            default=>throw new RuntimeException('Unexpected Kraken fixture request.'),
        };
        // Match CCXT's actual decoding boundary, including quoteJsonNumbers
        // under strval. Returning the fixture array directly hid numeric types.
        return resolve($this->parse_json(json_encode(['error'=>[],'result'=>$result],JSON_THROW_ON_ERROR)));
    }
    public function fetch_balance($params=[]):PromiseInterface { return resolve($this->fixtureWallet); }
    public function fetch_deposits(?string $code=null,?int $since=null,?int $limit=null,$params=[]):PromiseInterface { return resolve([]); }
    public function fetch_withdrawals(?string $code=null,?int $since=null,?int $limit=null,$params=[]):PromiseInterface { return resolve([]); }
}

function settings(int $pages=20):array {
    return Settings::validate(['history_max_pages'=>$pages,'accounts'=>[['account_id'=>'fixture','exchange'=>'kraken',
        'api_key_env'=>'UNUSED','secret_env'=>'UNUSED','history_since_ms'=>0]]]);
}
function snapshot(KrakenFixture $client,int $pages=20,int $since=0,int $original=0):array {
    $settings=settings($pages);
    $reader=new CcxtAccount('kraken',$settings,$settings['accounts'][0],$client);
    return await($reader->snapshot(['symbols'=>['XRP/USD'],'since_ms'=>$since,'transfer_since_ms'=>$original,'known_orders'=>[]]));
}
$client=new KrakenFixture();
$decoded=$client->parse_json('{"error":[],"result":{"trades":{},"count":0}}');
check($decoded['result']['count']==='0','real CCXT strval JSON decoder quotes numeric Kraken count');
$batch=snapshot($client,20,3500000,0);
check($batch['complete']&&$batch['kraken_trade_ledger_verified']===true&&$batch['kraken_transfer_history_verified']===false
    &&count($batch['trades'])===3&&count($batch['orders'])===2,
    'Kraken account-wide capture traverses all cursor pages from configured boundary');
$byId=array_column($batch['trades'],null,'id');
check($byId['T1']['fees']===[['currency'=>'XRP','cost'=>'0.01']],'BUY uses actual base fee, not quote estimate');
check($byId['T2']['fees']===[['currency'=>'USD','cost'=>'0.04']],'BUY uses actual quote fee');
check($byId['T3']['fees']===[['currency'=>'XRP','cost'=>'0.01']],'SELL uses actual base fee, not quote estimate');
check(!isset($byId['T1']['quoted_fee'])&&$batch['orders'][0]['cost']===null,
    'estimated fee and derived order cost are excluded from persisted evidence');
$calls=$client->calls;
check(count(array_filter($calls,fn($c)=>$c[0]==='TradesHistory'))===2
    &&count(array_filter($calls,fn($c)=>$c[0]==='Ledgers'))===2,'one account scan, not one scan per market');
check(count(array_filter($calls,fn($c)=>$c[0]==='OpenOrders'))===2,'complete open-order list reconfirmed');
check(!array_filter($calls,fn($c)=>isset($c[1]['pair'],$c[1]['asset'])||isset($c[1]['ofs'])),'account history has no market filter or offset cursor');
check(isset($calls[0][1]['with_cursor'])&&($calls[0][1]['consolidate_taker']??null)!==true
    &&(string)$calls[1][1]['cursor']==='trade-next','CCXT transmits opaque cursor and disables taker consolidation');
$db=new Database(':memory:');$ledger=new Ledger($db);
$account=$ledger->createAccount('kraken','fixture',null,['USD'=>'100']);
$accounting=new Accounting($db);$market=$accounting->market($account,'XRP/USD');
$policy=settings()['accounts'][0];$policy['account_id']=$account;
$reconciler=new Reconciler($db);
$reconciler->validateInventory($account,$batch,$policy);
check($reconciler->apply($account,$batch,$policy)['reconciled']&&$ledger->accountState($account)['reconciled'],
    'actual base and quote fees replay through existing M3 accounting and reconcile wallet');
$counts=[count($accounting->rows('SELECT id FROM orders')),count($ledger->marketLots($market['id']))];
check($reconciler->apply($account,$batch,$policy)['reconciled']
    &&$counts===[count($accounting->rows('SELECT id FROM orders')),count($ledger->marketLots($market['id']))],
    'repeating corrected Kraken history is idempotent');
$stored=$accounting->rows('SELECT id,metadata_json FROM orders ORDER BY id');
$conflict=$batch;
foreach ($conflict['trades'] as &$trade) { if ($trade['id']==='T1') { $trade['fees']=[['currency'=>'USD','cost'=>'0.02']]; } } unset($trade);
refuses(fn()=>$reconciler->apply($account,$conflict,$policy),'different previously recorded fee requires explicit review','Conflicting exchange trade identity.');
check($stored===$accounting->rows('SELECT id,metadata_json FROM orders ORDER BY id'),'conflicting fee cannot rewrite existing financial records');
$client->close();

$missing=new KrakenFixture();unset($missing->ledgerPages['ledger-next']['ledger']['L1']);
refuses(fn()=>snapshot($missing),'missing base or quote entry blocks accounting','Kraken trade requires matching base and quote ledger evidence.');
$bad=new KrakenFixture();$bad->ledgerPages['ledger-next']['ledger']['L1']['amount']='1.01';
refuses(fn()=>snapshot($bad),'inconsistent gross ledger amount blocks accounting','Kraken ledger movement differs from trade evidence.');
$fee=new KrakenFixture();$fee->ledgerPages['ledger-next']['ledger']['L1']['fee']='0';
refuses(fn()=>snapshot($fee),'nonzero estimate with no actual pair fee requires review','Kraken fee credit or missing fee evidence requires review.');
$extra=new KrakenFixture();$extra->ledgerPages['ledger-next']['ledger']['L0']=rawLedger('unknown','ZUSD','1','0',2000);
refuses(fn()=>snapshot($extra),'unmatched trade-ledger movement blocks accounting','Kraken ledger contains unmatched trade evidence.');
$partial=new KrakenFixture();$partial->fixtureOrders['O2']['trades'][]='T-missing';
refuses(fn()=>snapshot($partial),'partial order requires exact authoritative execution IDs','Kraken order fills are incomplete; reconciliation required.');
$margin=new KrakenFixture();$margin->tradePages['']['trades']['T3']['margin']='1';
refuses(fn()=>snapshot($margin),'margin evidence is not silently treated as spot','Kraken history contains unsupported trade evidence.');
$repeat=new KrakenFixture();$repeat->tradePages['trade-next']=$repeat->tradePages[''];
refuses(fn()=>snapshot($repeat),'repeated cursor page cannot become complete history','Kraken history pagination repeated an identity.');
$budget=new KrakenFixture();
refuses(fn()=>snapshot($budget,1),'bounded page exhaustion fails closed','History page budget exhausted; history is incomplete.');
$legacy=new KrakenFixture();unset($legacy->tradePages['']['cursor']);$legacy->tradePages['']['count']=3;
refuses(fn()=>snapshot($legacy),'legacy truncated response without next cursor is rejected','Kraken history pagination is incomplete.');
$empty=new KrakenFixture();
$empty->tradePages=[''=>['trades'=>[],'count'=>'0']];
$empty->ledgerPages=[''=>['ledger'=>[],'count'=>null]];
$empty->fixtureOrders=[];
$emptyBatch=snapshot($empty);
check($emptyBatch['complete'] && $emptyBatch['trades']===[] && $emptyBatch['kraken_trade_ledger_verified'],
    'empty final trade page with quoted zero and ledger null remains valid');
$full=new KrakenFixture();
$rows=[];
for ($i=0;$i<KrakenReadClient::TRADE_LIMIT;$i++) {
    $rows['T-FULL-'.$i]=rawTrade('O-FULL','buy','1','2','2','0',2000);
}
$full->tradePages=[''=>['trades'=>$rows,'count'=>'0']];
$terminal=await($full->kraken_history_page('trades',0,3000000));
check(count($terminal['rows'])===KrakenReadClient::TRADE_LIMIT && $terminal['next']===null,
    'full terminal cursor page with quoted zero accepted without another request');
$full->tradePages['']['count']='101';
refuses(fn()=>await($full->kraken_history_page('trades',0,3000000)),
    'quoted legacy count above returned rows still blocks incomplete history','Kraken history pagination is incomplete.');
foreach (['0.0','-1','1e2','9223372036854775808',true] as $invalid) {
    $badCount=new KrakenFixture();
    $badCount->tradePages=[''=>['trades'=>[],'count'=>$invalid]];
    refuses(fn()=>await($badCount->kraken_history_page('trades',0,3000000)),
        'malformed or out-of-range count cannot authorize completion','Invalid Kraken history count.');
    $badCount->close();
}
foreach ([$missing,$bad,$fee,$extra,$partial,$margin,$repeat,$budget,$legacy,$empty,$full] as $c) {$c->close();}
echo json_encode(['suite'=>'m3-kraken-history','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
