<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
require_once __DIR__.'/fixtures/ccxt-offline-transport.php';

use React\Promise\PromiseInterface;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,KrakenReadClient,KrakenMovements,Reconciler,Settings,SyncDiagnostics,Transfers};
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
    use CcxtOfflineTransport;
    public array $calls=[],$tradePages=[],$ledgerPages=[],$fixtureOrders=[],$fixtureOpen=[],$fixtureDeposits=[],$fixtureWithdrawals=[];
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
        // Exercise CCXT's actual JSON decoding boundary so numeric types are tested.
        return resolve($this->parse_json(json_encode(['error'=>[],'result'=>$result],JSON_THROW_ON_ERROR)));
    }
    public function fetch_balance($params=[]):PromiseInterface { return resolve($this->fixtureWallet); }
    public function fetch_deposits(?string $code=null,?int $since=null,?int $limit=null,$params=[]):PromiseInterface { return resolve($this->fixtureDeposits); }
    public function fetch_withdrawals(?string $code=null,?int $since=null,?int $limit=null,$params=[]):PromiseInterface { return resolve($this->fixtureWithdrawals); }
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
check($decoded['result']['count']===0,'CCXT retains the numeric Kraken count as an exact integer');
$batch=snapshot($client,20,3500000,0);
check($batch['complete']&&$batch['kraken_trade_ledger_verified']===true&&$batch['kraken_transfer_history_verified']===true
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
check(count(array_filter($calls,fn($c)=>$c[0]==='Ledgers'&&($c[1]['type']??null)==='all'))===2,
    'Kraken requests full ledger including rewards and transfers, not only trades');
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
function movement(string $ref,string $asset,string $amount,string $fee,int $at,string $type,string $subtype=''):array {
    return array_replace(rawLedger($ref,$asset,$amount,$fee,$at),['type'=>$type,'subtype'=>$subtype]);
}
function funding(string $id,string $currency,string $amount,string $fee,int $at):array {
    return ['id'=>$id,'currency'=>$currency,'amount'=>$amount,'timestamp'=>$at,'status'=>'ok',
        'fee'=>['currency'=>$currency,'cost'=>$fee],'txid'=>'fixture-funding-hash'];
}
$reward=new KrakenFixture();
$reward->ledgerPages['']['ledger'] += [
    'L-REWARD-1'=>movement('R1','XXRP','0.11','0.01',5000,'staking'),
    'L-REWARD-2'=>movement('R2','USDC','0.5','0',6000,'earn','reward'),
    'L-DEPOSIT'=>movement('D1','ZUSD','2','0',1000,'deposit'),
    'L-WITHDRAW'=>movement('W1','ZUSD','-1','0.1',7000,'withdrawal'),
];
$reward->fixtureDeposits=[funding('D1','USD','2','0',1000000)];
$reward->fixtureWithdrawals=[funding('W1','USD','1','0.1',7000000)];
$reward->fixtureWallet=['total'=>['USD'=>'97.86','XRP'=>'2.08','USDC'=>'0.5'],
    'free'=>['USD'=>'97.86','XRP'=>'2.08','USDC'=>'0.5'],'used'=>['USD'=>'0','XRP'=>'0','USDC'=>'0']];
$incomeBatch=snapshot($reward);
check($incomeBatch['kraken_ledger_entry_count']===10 && $incomeBatch['kraken_income_credit_count']===2
    && $incomeBatch['kraken_funding_ledger_verified']===true && $incomeBatch['kraken_transfer_history_verified']===true
    && $incomeBatch['kraken_ledger_review_count']===0 && count($incomeBatch['operations'])===4,
    'full ledger audits both funding directions and imports two independent staking reward credits');
$ops=array_column($incomeBatch['operations'],null,'id');
$rid='deposit:kraken-income:L-REWARD-1';$uid='deposit:kraken-income:L-REWARD-2';
check($ops[$rid]['income']['kind']==='staking_reward' && $ops[$rid]['fees']===[['currency'=>'XRP','cost'=>'0.01']]
    && $ops[$rid]['timestamp']===5000000 && $ops[$rid]['txid']===null
    && $ops['deposit:D1']['txid']==='fixture-funding-hash',
    'reward retains receipt time, gross quantity, actual fee, immutable income provenance; funding IDs unchanged');
$incomeDb=new Database(':memory:');$incomeLedger=new Ledger($incomeDb);
$incomeAccount=$incomeLedger->createAccount('kraken','income-fixture',null,['USD'=>'100']);
$incomeAcct=new Accounting($incomeDb);
$incomePolicy=settings()['accounts'][0];$incomePolicy['account_id']=$incomeAccount;
$incomeRecon=new Reconciler($incomeDb);
$incomeBatch['prices'][$rid]=['price'=>'0.5','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>5000000,'estimated'=>true];
$incomeRecon->validateInventory($incomeAccount,$incomeBatch,$incomePolicy);
check($incomeRecon->apply($incomeAccount,$incomeBatch,$incomePolicy)['reconciled'],
    'ordinary funding and staking reward gross credit minus actual fee reconcile through M3');
$xrpMarket=$incomeAcct->rows("SELECT id FROM markets WHERE account_id=? AND symbol='XRP/USD'",[$incomeAccount])[0]['id'];
$incomeLots=array_values(array_filter($incomeLedger->marketLots($xrpMarket,false),fn($lot)=>($lot['origin']['kind']??null)==='staking_reward'));
check(count($incomeLots)===1 && $incomeLots[0]['unit_cost']==='0.5' && bccomp($incomeLots[0]['quantity'],'0.1',24)===0
    && $incomeLots[0]['origin']['income']['basis_policy']==='market_value_at_receipt',
    'income lot uses receipt-time value, net reward quantity and explicit provenance');
$storedIncome=array_column($incomeAcct->rows('SELECT * FROM operations WHERE account_id=?',[$incomeAccount]),null,'exchange_operation_id');
check($storedIncome[$uid]['price_basis']===null,'missing historical price remains unknown, never zero or current spot price');
$wrong=$incomeBatch;$wrong['prices'][$uid]=['price'=>'1','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>6000001,'estimated'=>true];
refuses(fn()=>$incomeRecon->apply($incomeAccount,$wrong,$incomePolicy),'wrong-date reward valuation is rejected','Invalid historical income valuation evidence.');
refuses(fn()=>$incomeDb->transaction(function() use($incomeBatch,$incomeDb,$incomeAcct,$incomeRecon,$incomePolicy,$incomeAccount,$uid) {
$pendingBatch=$incomeBatch;
$pendingBatch['prices'][$uid]=['price'=>'1','source'=>'server:kraken','quote'=>'USD','at_ms'=>6000000,'estimated'=>true,'requires_confirmation'=>true];
$incomeRecon->apply($incomeAccount,$pendingBatch,$incomePolicy);
$rev=$incomeDb->revision($incomeAccount);
$incomeRecon->apply($incomeAccount,$pendingBatch,$incomePolicy);
check($incomeDb->revision($incomeAccount)===$rev,'identical pending estimate preserves the revision');
$pendingBatch['prices'][$uid]['price']='2';
$incomeRecon->apply($incomeAccount,$pendingBatch,$incomePolicy);
check($incomeDb->revision($incomeAccount)>$rev && $incomeAcct->rows('SELECT price_basis FROM operations WHERE account_id=? AND exchange_operation_id=?',[$incomeAccount,$uid])[0]['price_basis']===null,'changed pending estimate advances the revision without confirmation');
$pendingBatch['prices'][$uid]=['price'=>'3','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>6000000,'estimated'=>true];
$incomeRecon->apply($incomeAccount,$pendingBatch,$incomePolicy);
$row=$incomeAcct->rows('SELECT * FROM operations WHERE account_id=? AND exchange_operation_id=?',[$incomeAccount,$uid])[0];
check($row['price_basis']===null && json_decode($row['metadata_json'],true)['m3']['basis']['price']==='3','exchange upgrade leaves outstanding confirmation intact');
throw new RuntimeException('restore missing price fixture');
}),'pending price scenario isolated','restore missing price fixture');
$incomeBatch['prices'][$uid]=['price'=>'1','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>6000000,'estimated'=>true];
$incomeBatch['prices'][$rid]['price']='99';
check($incomeRecon->apply($incomeAccount,$incomeBatch,$incomePolicy)['reconciled'],
    'late historical price fills previously unknown basis without breaking reconciliation');
$storedAfter=array_column($incomeAcct->rows('SELECT * FROM operations WHERE account_id=?',[$incomeAccount]),null,'exchange_operation_id');
check(count($storedAfter)===4 && $storedAfter[$uid]['price_basis']==='1' && $storedAfter[$rid]['price_basis']==='0.5',
    'replay is idempotent; existing income basis is never silently replaced');
$sourceAccount=$incomeLedger->createAccount('bitso','transfer-fixture',null,['XRP'=>'1']);
$sourceMarket=$incomeAcct->market($sourceAccount,'XRP/USD');
$withdrawal=$incomeLedger->recordOperation(['account_id'=>$sourceAccount,'market_id'=>$sourceMarket['id'],
    'kind'=>'withdrawal','currency'=>'XRP','amount'=>'0.1','exchange_operation_id'=>'withdrawal:fixture',
    'occurred_at'=>gmdate('Y-m-d\TH:i:s',5000).'Z','metadata'=>['m3'=>['origin'=>'exchange']]]);
refuses(fn()=>(new Transfers($incomeDb,settings()))->link($withdrawal,$storedAfter[$rid]['id'],true),
    'even an explicitly requested cross-exchange link cannot replace income provenance','Income acquisitions cannot be linked as external transfers.');
$ambiguous=new KrakenFixture();
$ambiguous->ledgerPages['']['ledger'] += [
    'L-BARE'=>movement('FORK1','BCH','1','0',5000,'transfer'),
    'L-FUTURES'=>movement('FUT1','ETHW','1','0',6000,'transfer','spotfromfutures'),
    'L-ALLOC'=>movement('ALLOC1','XETH.S','1','0',7000,'earn','allocation'),
    'L-REVERSAL'=>movement('ST1','XXRP','-0.1','0',8000,'staking'),
    'L-PAIR-A'=>movement('PAIR','XXRP','1','0',9000,'staking'),
    'L-PAIR-B'=>movement('PAIR','XXRP','-1','0',9000,'transfer'),
];
$unknown=snapshot($ambiguous);
check($unknown['kraken_income_credit_count']===0 && $unknown['kraken_ledger_review_count']===6
    && $unknown['kraken_transfer_history_verified']===false,
    'ambiguous fork, futures return, allocation, reversal and paired credit remain unresolved');
$reviews=$unknown['kraken_ledger_reviews'];
check(count($reviews)===6 && count(array_filter($reviews,fn($r)=>$r['reference_group_size']===2))===2
    && !isset($reviews[0]['amount'],$reviews[0]['id'],$reviews[0]['timestamp']),
    'review projection exposes dates, direction and grouped references but not quantities or raw IDs');
check(count(array_filter($reviews,fn($r)=>$r['reason']==='futures_wallet_basis_required'))===1,
    'futures-wallet credit explicitly requires original cost provenance');
$ambiguousDb=new Database(':memory:');$ambiguousLedger=new Ledger($ambiguousDb);
$ambiguousAccount=$ambiguousLedger->createAccount('kraken','unresolved-fixture',null,['USD'=>'100']);
$ambiguousPolicy=$incomePolicy;$ambiguousPolicy['account_id']=$ambiguousAccount;
refuses(fn()=>(new Reconciler($ambiguousDb))->apply($ambiguousAccount,$unknown,$ambiguousPolicy),
    'unclassified Kraken movements block M3 before partial financial replay',
    'Kraken ledger movement requires origin or funding evidence; reconciliation blocked.');
check((new Accounting($ambiguousDb))->rows('SELECT * FROM operations')===[],
    'unresolved movement review cannot invent or partially commit acquisition inventory');
$badFunding=new KrakenFixture();
$badFunding->ledgerPages['']['ledger']['L-DEP']=movement('D2','ZUSD','2','0',1000,'deposit');
$badFunding->fixtureDeposits=[funding('D2','USD','3','0',1000000)];
$badFundingBatch=snapshot($badFunding);
check($badFundingBatch['kraken_funding_ledger_verified']===false && $badFundingBatch['kraken_ledger_review_count']===1
    && $badFundingBatch['kraken_ledger_reviews'][0]['reason']==='funding_financial_mismatch',
    'funding status amount must agree with the authoritative wallet posting');
$badFunding->fixtureDeposits=[];
$missingFunding=snapshot($badFunding);
check($missingFunding['kraken_funding_ledger_verified']===false
    && $missingFunding['kraken_ledger_reviews'][0]['reason']==='funding_status_missing',
    'missing funding status evidence is not treated as complete history');
foreach ([$missing,$bad,$fee,$extra,$partial,$margin,$repeat,$budget,$legacy,$empty,$full,$reward,$ambiguous,$badFunding] as $c) {$c->close();}

// Synthetic rows in reverse order across pages. All quantities differ from
// published examples and spot precision is never used as a tolerance.
function forkFixture(): KrakenFixture {
    $c=new KrakenFixture();
    $markets=[];
    foreach (['XXBT'=>'BTC','BCH'=>'BCH','BSV'=>'BSV','XETH'=>'ETH','ETHW'=>'ETHW','USDC'=>'USDC'] as $asset=>$code) {
        $markets[]=['id'=>$asset.'ZUSD','symbol'=>$code.'/USD','base'=>$code,'quote'=>'USD','baseId'=>$asset,
            'quoteId'=>'ZUSD','spot'=>true,'type'=>'spot','precision'=>['amount'=>'0.000001','price'=>'0.00001'],
            'limits'=>[],'info'=>['altname'=>$asset.'USD','wsname'=>$code.'/USD']];
    }
    $c->set_markets($markets);
    $c->tradePages=[''=>['trades'=>[],'count'=>'0']];
    $c->fixtureOrders=[];
    $c->ledgerPages=[
        ''=>['ledger'=>[
            'L-BSV'=>array_replace(movement('ref-bsv','BSV','3.14','0',1542584500,'transfer'),['balance'=>'3.14000000']),
            'L-BCH'=>array_replace(movement('ref-bch','BCH','3.14','0',1501594500,'transfer'),['balance'=>'3.14']),
        ],'cursor'=>['next'=>'older'],'count'=>null],
        'older'=>['ledger'=>[
            'L-BTC'=>array_replace(movement('ref-btc','XXBT','3.15','0.01',1480000000,'deposit'),['balance'=>'3.14']),
        ],'count'=>null],
    ];
    $c->fixtureDeposits=[funding('ref-btc','BTC','3.15','0.01',1480000000000)];
    forkWallet($c,['BTC'=>'3.14','BCH'=>'3.14','BSV'=>'3.14']);
    return $c;
}
function forkWallet(KrakenFixture $c,array $totals):void {
    $c->fixtureWallet=['total'=>$totals,'free'=>$totals,'used'=>array_fill_keys(array_keys($totals),'0')];
}
$forkClient=forkFixture();
$forkBatch=snapshot($forkClient,20,1600000000000,0);
$forkOps=array_column($forkBatch['operations'],null,'currency');
check($forkBatch['kraken_fork_credit_count']===2 && $forkBatch['kraken_staking_credit_count']===0
    && $forkBatch['kraken_income_credit_count']===2 && $forkBatch['kraken_transfer_history_verified']
    && $forkBatch['kraken_posting_check']==='matched_from_zero' && $forkBatch['kraken_posting_discrepancy_count']===0,
    'BCH and BSV require a full scan from zero even when incremental trade overlap starts later');
check($forkOps['BCH']['income']['kind']==='hard_fork' && $forkOps['BCH']['income']['fork']['parent']==='BTC'
    && $forkOps['BCH']['income']['fork']['snapshot_ms']===1501593374000
    && $forkOps['BSV']['income']['fork']['parent']==='BCH' && $forkOps['BSV']['income']['fork']['snapshot_ms']===1542304320000
    && $forkOps['BSV']['income']['fork']['parent_quantity']==='3.14' && $forkOps['BSV']['timestamp']===1542584500000,
    'parent snapshot includes actual fees, BSV derives from verified BCH and valuation uses receipt time');
check(!preg_match('/ref-bch|L-BCH|3\.14|reference_hash|parent_quantity/',json_encode($forkBatch['kraken_fork_checks'])),
    'public fork checks exclude balances, amounts, internal IDs and proofs');
$forkDb=new Database(':memory:');
$forkLedger=new Ledger($forkDb);$forkAccount=$forkLedger->createAccount('kraken','fork-fixture');
$forkPolicy=array_replace(settings()['accounts'][0],['account_id'=>$forkAccount]);
$forkRecon=new Reconciler($forkDb);$forkAccounting=new Accounting($forkDb);
$priorReviews=new \Trademinator\Client\M3\MovementReviews($forkDb);
$bounded=snapshot($forkClient,20,1,1);
check($bounded['kraken_posting_check']==='nonzero_history_boundary'
    && $bounded['kraken_posting_discrepancy_count']===null && $bounded['kraken_fork_credit_count']===0
    && $bounded['kraken_ledger_review_count']===2,'a configured or hard history boundary cannot establish fork ownership');
$priorReviews->observeLedgerMovements($forkAccount,$bounded);
check($priorReviews->pending($forkAccount)['count']===2,'existing rejected transfers are captured before reclassification');
$bchId=$forkOps['BCH']['id'];$bsvId=$forkOps['BSV']['id'];
$forkBatch['prices'][$bchId]=['price'=>'410','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>1501594500000,'estimated'=>true];
$forkRecon->validateInventory($forkAccount,$forkBatch,$forkPolicy);
check($forkRecon->apply($forkAccount,$forkBatch,$forkPolicy)['reconciled']
    && $priorReviews->pending($forkAccount)['count']===0
    && count($forkAccounting->rows("SELECT id FROM movement_reviews WHERE status='superseded'"))===2,
    'verified fork credits reconcile and supersede only the exact earlier automated rejections');
$forkSnapshot=$forkLedger->accountSnapshot($forkAccount,true);
check((new \Trademinator\Client\M3\ReviewArchive($forkDb))->compact($forkAccount)['movement_reviews']===2,
    'verified superseded fork reviews can leave the active working set');
$forkRecon->validateInventory($forkAccount,$forkBatch,$forkPolicy);
check($forkRecon->apply($forkAccount,$forkBatch,$forkPolicy)['reconciled']
    && $priorReviews->pending($forkAccount)['count']===0
    && $forkLedger->accountSnapshot($forkAccount,true)['movement_reviews']===$forkSnapshot['movement_reviews'],
    'replayed native fork evidence checks archived reviews without reopening or losing them');
$marketsByBase=array_column($forkAccounting->rows('SELECT * FROM markets'),null,'base_currency');
$bchLot=$forkLedger->marketLots($marketsByBase['BCH']['id'],false)[0];
$bsvLot=$forkLedger->marketLots($marketsByBase['BSV']['id'],false)[0];
check($bchLot['origin']['kind']==='hard_fork' && $bchLot['unit_cost']==='410'
    && $bsvLot['origin']['kind']==='hard_fork' && $bsvLot['unit_cost']===null,
    'fork lots retain receipt-time value or unknown basis without changing parent quantities');
$wrongDate=$forkBatch;
$wrongDate['prices'][$bsvId]=['price'=>'7','source'=>'ccxt:kraken','quote'=>'USD','at_ms'=>1542304320000,'estimated'=>true];
refuses(fn()=>$forkRecon->apply($forkAccount,$wrongDate,$forkPolicy),'snapshot price cannot replace the later receipt price',
    'Invalid historical income valuation evidence.');
$forkBatch['prices'][$bsvId]=array_replace($wrongDate['prices'][$bsvId],['at_ms'=>1542584500000]);
$forkBatch['prices'][$bchId]['price']='999';
check($forkRecon->apply($forkAccount,$forkBatch,$forkPolicy)['reconciled']
    && count($forkAccounting->rows('SELECT id FROM operations'))===3
    && $forkLedger->marketLots($marketsByBase['BSV']['id'],false)[0]['unit_cost']==='7'
    && $forkLedger->marketLots($marketsByBase['BCH']['id'],false)[0]['unit_cost']==='410',
    'replay is idempotent, adds missing receipt prices and preserves existing basis');
$changed=$forkBatch;
unset($changed['kraken_fork_fingerprints']);
refuses(fn()=>$forkRecon->apply($forkAccount,$changed,$forkPolicy),'a fork operation requires verified capture evidence',
    'Invalid Kraken income evidence.');
$changed=$forkOps['BCH'];$changed['income']['fork']['parent_quantity']='3.15';
refuses(fn()=>KrakenMovements::validateIncome($changed),'contradictory fork evidence cannot be accepted',
    'Invalid Kraken income evidence.');
$changed=$forkOps['BSV'];$changed['fees']=[['currency'=>'BSV','cost'=>'0.01']];
refuses(fn()=>KrakenMovements::validateIncome($changed),'fee-bearing fork proof cannot be accepted');
$replacement=forkFixture();
$replacement->ledgerPages['']['ledger']['L-OTHER']=$replacement->ledgerPages['']['ledger']['L-BCH'];
unset($replacement->ledgerPages['']['ledger']['L-BCH']);
$changed=snapshot($replacement);
refuses(fn()=>$forkRecon->apply($forkAccount,$changed,$forkPolicy),'replacement ledger identity cannot duplicate a distribution',
    'Conflicting acquisition income provenance.');
check(count($forkAccounting->rows('SELECT id FROM operations'))===3,'conflicting replay leaves financial records intact');
$replacement->close();
$forkClient->close();

$tied=forkFixture();
$tied->ledgerPages['older']['ledger']['L-BTC']['amount']='1.15';
$tied->fixtureDeposits[0]['amount']='1.15';
$tied->fixtureDeposits[]=funding('second','BTC','2','0',1480000000000);
$tied->ledgerPages['older']['ledger']['L-SECOND']=array_replace(
    movement('second','XXBT','2','0',1480000000,'deposit'),['balance'=>'2']);
check(snapshot($tied)['kraken_fork_credit_count']===2,
    'tied parent postings before cutoff are checked in balance order across the full ledger');
$tied->ledgerPages['older']['ledger']['L-SECOND']['balance']='3.14';
check(snapshot($tied)['kraken_fork_credit_count']===0,'ambiguous closing balance among tied postings blocks both forks');
$tied->close();

$manualDb=new Database(':memory:');
$manualAccount=(new Ledger($manualDb))->createAccount('kraken','operator-review');
$manualReviews=new \Trademinator\Client\M3\MovementReviews($manualDb);
$manualReviews->observeLedgerMovements($manualAccount,$bounded);
$manualDb->pdo()->exec("UPDATE movement_reviews SET status='explained' WHERE currency='BSV'");
refuses(fn()=>$manualReviews->observeLedgerMovements($manualAccount,$forkBatch),
    'conflicting prior human review prevents automatic supersession','Conflicting acquisition income provenance.');
check($manualDb->pdo()->query("SELECT status FROM movement_reviews WHERE currency='BSV'")->fetchColumn()==='explained'
    && $manualReviews->pending($manualAccount)['count']===1,'operator decision and independent pending review remain intact');

foreach ([
    'duplicate candidate'=>static function($c) {
        $c->ledgerPages['']['ledger']['L-2']=movement('extra','BCH','1','0',1501594501,'transfer');
        forkWallet($c,['BTC'=>'3.14','BCH'=>'4.14','BSV'=>'3.14']);
    },
    'shared reference'=>static function($c) { $c->ledgerPages['']['ledger']['L-BCH']['refid']='ref-bsv'; },
    'absent reference'=>static function($c) { $c->ledgerPages['']['ledger']['L-BCH']['refid']=''; },
    'wrong UTC credit window'=>static function($c) { $c->ledgerPages['']['ledger']['L-BCH']['time']=1501632000; },
    'cutoff activity'=>static function($c) { $c->ledgerPages['older']['ledger']['L-BTC']['time']=1501593374; },
    'conflicting parent balance'=>static function($c) { $c->ledgerPages['older']['ledger']['L-BTC']['balance']='3.15'; },
    'missing receipt balance'=>static function($c) { unset($c->ledgerPages['']['ledger']['L-BCH']['balance']); },
    'wallet discrepancy'=>static function($c) { forkWallet($c,['BTC'=>'3.14','BCH'=>'3.14','BSV'=>'3.14','USD'=>'0.01']); },
    'missing funding status'=>static function($c) { $c->fixtureDeposits=[]; },
    'wallet suffix'=>static function($c) { $c->ledgerPages['']['ledger']['L-BCH']['asset']='BCH.S'; },
    'futures subtype'=>static function($c) { $c->ledgerPages['']['ledger']['L-BCH']['subtype']='spotfromfutures'; },
    'fee-bearing receipt'=>static function($c) {
        $c->ledgerPages['']['ledger']['L-BCH']['fee']='0.01';
        forkWallet($c,['BTC'=>'3.14','BCH'=>'3.13','BSV'=>'3.14']);
    },
    'one unit at scale 24'=>static function($c) {
        $x='3.140000000000000000000001';
        $c->ledgerPages['']['ledger']['L-BCH']['amount']=$x;
        $c->ledgerPages['']['ledger']['L-BCH']['balance']=$x;
        forkWallet($c,['BTC'=>'3.14','BCH'=>$x,'BSV'=>'3.14']);
    },
] as $why=>$mutate) {
    $c=forkFixture();$mutate($c);$reviewBatch=snapshot($c);$c->close();
    check($reviewBatch['kraken_fork_credit_count']===0 && $reviewBatch['kraken_ledger_review_count']>=2
        && !$reviewBatch['kraken_transfer_history_verified'],'fork and dependent child stay under review for '.$why);
}
$events=forkFixture();
$events->fixtureDeposits[]=funding('eth-deposit','ETH','0.123456789','0',1600000000000);
$events->ledgerPages['']['ledger']+=[
    'L-ETH'=>array_replace(movement('eth-deposit','XETH','0.123456789','0',1600000000,'deposit'),['balance'=>'0.123456789']),
    'L-ETHW'=>array_replace(movement('ethw-in','ETHW','0.12345678','0',1663372900,'transfer','spotfromfutures'),['balance'=>'0.12345678']),
    'L-BSV-OUT'=>array_replace(movement('bsv-out','BSV','-3.14','0',1575763200,'transfer'),['balance'=>'0']),
    'L-BTC-IN'=>movement('btc-in','XXBT','0.02','0',1575763210,'transfer'),
    'L-ETHW-OUT'=>array_replace(movement('ethw-out','ETHW','-0.12345678','0',1772668800,'transfer'),['balance'=>'0']),
    'L-USDC-IN'=>movement('usdc-in','USDC','4','0',1773014400,'transfer'),
    'L-REWARD'=>movement('staking','USDC','0.2','0',1773100800,'staking'),
];
forkWallet($events,['BTC'=>'3.16','BCH'=>'3.14','ETH'=>'0.123456789','USDC'=>'4.2']);
$eventsBatch=snapshot($events);
$candidates=\Trademinator\Client\M3\MovementProposals::discover('fixture','kraken',$eventsBatch);
check(count($candidates)===3 && count(array_merge(...array_values(array_column($candidates,'postings'))))===5,
    'real CCXT decoding preserves three review proposals with five distinct legs');
check($eventsBatch['kraken_posting_discrepancy_count']===0 && $eventsBatch['kraken_ledger_review_count']===5
    && $eventsBatch['kraken_fork_credit_count']===2 && $eventsBatch['kraken_staking_credit_count']===1
    && !$eventsBatch['kraken_transfer_history_verified'] && count($eventsBatch['operations'])===5,
    'wallet matches with two forks, independent staking, five unresolved postings and no inferred conversions');
$ethCheck=$eventsBatch['kraken_fork_checks']['ETHW'];
check($ethCheck['quantity_comparison']==='credit_smaller' && $ethCheck['matches_truncation_at_posted_scale']
    && $ethCheck['from_futures'] && !$ethCheck['recognized'],'possible ETHW truncation is diagnostics only');
$eventsDb=new Database(':memory:');$eventsLedger=new Ledger($eventsDb);
$eventsId=$eventsLedger->createAccount('kraken','events');
refuses(fn()=>(new Reconciler($eventsDb))->apply($eventsId,$eventsBatch,array_replace($forkPolicy,['account_id'=>$eventsId])),
    'unresolved transfers block even verified fork inventory');
check((new Accounting($eventsDb))->rows('SELECT * FROM operations')===[],'unresolved movements leave zero partial credits');
$events->ledgerPages['']['ledger']['L-ETHW']['amount']='0.123456789';
$events->ledgerPages['']['ledger']['L-ETHW']['balance']='0.123456789';
$events->ledgerPages['']['ledger']['L-ETHW']['subtype']='';
$events->ledgerPages['']['ledger']['L-ETHW-OUT']['amount']='-0.123456789';
$exactEth=snapshot($events);
check($exactEth['kraken_fork_checks']['ETHW']['quantity_comparison']==='exact'
    && !$exactEth['kraken_fork_checks']['ETHW']['recognized'] && $exactEth['kraken_ledger_review_count']===5,
    'even an exact plain ETHW quantity cannot authorize an additional fork');
$events->close();

echo json_encode(['suite'=>'m3-kraken-history','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
