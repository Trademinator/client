<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Normalize,Numbers};
use Trademinator\Client\M5\StrategyLedger;

$checks=0;
function strategyLedgerCheck(bool $ok,string $message):void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
function strategyLedgerRejects(callable $work,string $message,?string $detail=null):void
{
    try { $work(); }
    catch (Throwable $error) {
        if ($detail!==null && !str_contains($error->getMessage(),$detail)) { throw $error; }
        strategyLedgerCheck(true,$message);return;
    }
    strategyLedgerCheck(false,$message);
}
function strategyLedgerFill(string $id,string $order,string $side,int $at,string $quantity,string $price,
    ?string $cost=null,array $fees=[]):array
{
    return Normalize::trade(['id'=>$id,'order'=>$order,'symbol'=>'XRP/USD','side'=>$side,
        'timestamp'=>$at,'amount'=>$quantity,'price'=>$price,'cost'=>$cost??bcmul($quantity,$price,24),'fees'=>$fees]);
}
function strategyLedgerOrder(Ledger $ledger,string $account,string $marketId,string $id,array $fills,
    string $status='filled',?string $quantity=null,string $price='999',int $created=1000):void
{
    $filled='0';$cost='0';$byId=[];
    foreach ($fills as $fill) {
        $byId[$fill['id']]=$fill;$filled=Numbers::add($filled,$fill['amount']);$cost=Numbers::add($cost,$fill['cost']);
    }
    $evidence=['origin'=>'manual','submission'=>'confirmed','fills'=>$byId,'fees'=>[]];
    if ($status==='history_only') { $evidence['history_evidence']=['source'=>'bitso:fetch_order_trades']; }
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$marketId,'exchange_order_id'=>$id,
        'side'=>$fills[0]['side']??'BUY','order_type'=>$status==='history_only'?'UNKNOWN':'LIMIT','status'=>$status,
        'quantity'=>$status==='history_only'?null:($quantity??$filled),'filled_quantity'=>$filled,
        'price'=>$price,'average_price'=>$price,'cost_amount'=>$cost,'occurred_at'=>Numbers::iso($created),
        'updated_at'=>Numbers::iso(20000),'metadata'=>['m3'=>$evidence]]);
}
function strategyLedgerMetadata(Database $db,string $account,string $order):array
{
    $q=$db->pdo()->prepare('SELECT metadata_json FROM orders WHERE account_id=? AND exchange_order_id=?');
    $q->execute([$account,$order]);return Numbers::decode($q->fetchColumn());
}
function strategyLedgerSetMetadata(Database $db,string $account,string $order,array|string $metadata):void
{
    $db->pdo()->prepare('UPDATE orders SET metadata_json=? WHERE account_id=? AND exchange_order_id=?')
        ->execute([is_string($metadata)?$metadata:Numbers::json($metadata),$account,$order]);
}

$db=new Database(':memory:');$ledger=new Ledger($db);
$account=$ledger->createAccount('bitso','Strategy ledger fixture');
$target=$ledger->registerMarket($account,'XRP/USD','XRP','USD');
$sameQuote=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
$stopped=$ledger->registerMarket($account,'SOL/USD','SOL','USD');
$differentQuote=$ledger->registerMarket($account,'BTC/CAD','BTC','CAD');
$otherAccount=$ledger->createAccount('bitso','Other account');
$otherMarket=$ledger->registerMarket($otherAccount,'XRP/USD','XRP','USD');
$otherExchange=$ledger->createAccount('cryptocom','Other exchange');
$otherVenueMarket=$ledger->registerMarket($otherExchange,'XRP/USD','XRP','USD');
$state=$db->pdo()->prepare('UPDATE markets SET state=? WHERE id=?');
foreach ([$target,$differentQuote,$otherMarket,$otherVenueMarket] as $id) { $state->execute(['ACTIVE',$id]); }
$state->execute(['STOPPING',$sameQuote]);
$subscription='10000000-0000-4000-8000-000000000001';
$db->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')->execute([$subscription,$target]);
$market=['account_id'=>$account,'exchange'=>'bitso','symbol'=>'XRP/USD'];
$reader=new StrategyLedger($db);

$before=$ledger->accountSnapshot($account);
$initial=$reader->snapshot($market);
strategyLedgerCheck($initial['quote_markets']===2 && $initial['campaign']===null,
    'same-account quote allocation includes ACTIVE and STOPPING, excludes other accounts, quotes and STOPPED');
strategyLedgerCheck($initial['subscription_id']===$subscription,'strategy evidence exposes the exact registered target subscription');
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,array_replace($initial,['subscription_id'=>'different-subscription'])),
    'a tampered subscription cannot reuse the captured fingerprint');
strategyLedgerCheck(preg_match('/^[a-f0-9]{64}$/D',$initial['fingerprint'])===1
    && $reader->snapshot($market)===$initial,'empty actual-fill history has a stable scoped fingerprint');
$reader->assertCurrent($market,$initial);
strategyLedgerCheck($ledger->accountSnapshot($account)===$before,'strategy inspection never writes the financial ledger');
$db->transaction(function()use($db,$reader,$market,$initial):void {
    strategyLedgerCheck($reader->snapshot($market)===$initial && $db->inTransaction(),
        'strategy read preserves an owning financial transaction');
});
strategyLedgerRejects(fn()=>$reader->snapshot(array_replace($market,['exchange'=>'kraken'])),
    'wrong exchange cannot reuse the account campaign');
strategyLedgerRejects(fn()=>$reader->snapshot(array_replace($market,['account_id'=>'missing-account'])),
    'unknown account cannot produce strategy evidence');
strategyLedgerRejects(fn()=>$reader->snapshot(array_replace($market,['symbol'=>'DOGE/USD'])),
    'unregistered market cannot produce strategy evidence');
foreach (['STOPPING','STOPPED'] as $value) {
    $state->execute([$value,$target]);
    strategyLedgerRejects(fn()=>$reader->snapshot($market),'target '.$value.' cannot request new strategy orders');
}
$state->execute(['ACTIVE',$target]);

$revision=$db->revision($account);
$state->execute(['STOPPED',$sameQuote]);
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$initial),
    'quote-market removal invalidates evidence even without a financial revision');
strategyLedgerCheck($db->revision($account)===$revision,'fixture selection change does not rely on financial revision changes');
$state->execute(['ACTIVE',$stopped]);
strategyLedgerCheck($reader->snapshot($market)['quote_markets']===2,'replacement market retains the same count');
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$initial),
    'replacing a quote market invalidates evidence even at an unchanged count');
$state->execute(['STOPPING',$sameQuote]);$state->execute(['STOPPED',$stopped]);
$reader->assertCurrent($market,$initial);
$db->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')->execute(['changed-subscription',$target]);
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$initial),'changed market subscription invalidates strategy scope');
$db->pdo()->prepare('UPDATE markets SET subscription_id=? WHERE id=?')->execute([$subscription,$target]);
$db->pdo()->prepare('UPDATE markets SET checks_per_candle=4 WHERE id=?')->execute([$target]);
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$initial),'changed evaluation policy invalidates strategy scope');
$db->pdo()->prepare('UPDATE markets SET checks_per_candle=NULL WHERE id=?')->execute([$target]);
$state->execute(['STOPPED',$otherMarket]);
strategyLedgerCheck($reader->snapshot($market)===$initial,'unrelated account selection does not alter this strategy context');
$state->execute(['ACTIVE',$otherMarket]);
strategyLedgerRejects(fn()=>$reader->assertCurrent(['account_id'=>$otherAccount,'exchange'=>'bitso','symbol'=>'XRP/USD'],$initial),
    'strategy fingerprint cannot be replayed against another local account');
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,array_replace($initial,['quote_markets'=>1])),
    'changed allocation count cannot reuse an otherwise current fingerprint');
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,array_replace($initial,['campaign'=>['side'=>'buy','quantity'=>'1','value'=>'1']])),
    'invented campaign cannot reuse an otherwise current fingerprint');

// The earlier order has a late fill after the SELL. Order creation time and
// lifecycle status cannot replace actual fill chronology.
$oldBuy=[strategyLedgerFill('buy-early','older-order','BUY',1000,'1','8'),
    strategyLedgerFill('buy-late','older-order','BUY',5000,'2','7',fees:[['currency'=>'USD','cost'=>'0.2']])];
strategyLedgerOrder($ledger,$account,$target,'older-order',$oldBuy,'cancelled','6',created:1000);
strategyLedgerOrder($ledger,$account,$target,'middle-sell',
    [strategyLedgerFill('sell-middle','middle-sell','SELL',3000,'1','9')],created:2000);
$buy=$reader->snapshot($market);
strategyLedgerCheck($buy['campaign']===['side'=>'buy','quantity'=>'2','value'=>'14','last_price'=>'7'],
    'late cancelled partial fill starts the campaign by execution time and gross value');
strategyLedgerCheck($oldBuy[1]['fees'][0]['cost']==='0.2' && $buy['campaign']['value']==='14',
    'campaign gross value does not duplicate actual accounting fees');
strategyLedgerOrder($ledger,$account,$target,'same-time-buy',
    [strategyLedgerFill('buy-same-time','same-time-buy','BUY',5000,'0.5','6.5')],created:4000);
$buy=$reader->snapshot($market);
strategyLedgerCheck($buy['campaign']===['side'=>'buy','quantity'=>'2.5','value'=>'17.25','last_price'=>'6.5'],
    'same-time same-side fills aggregate without relying on order average or limit price');
$metadata=strategyLedgerMetadata($db,$account,'older-order');
$reordered=$metadata;$reordered['m3']['fills']=array_reverse($metadata['m3']['fills'],true);
strategyLedgerSetMetadata($db,$account,'older-order',$reordered);
strategyLedgerCheck($reader->snapshot($market)===$buy,'metadata map order cannot change chronological campaign evidence');
strategyLedgerSetMetadata($db,$account,'older-order',$metadata);

strategyLedgerOrder($ledger,$account,$target,'new-sell',
    [strategyLedgerFill('sell-new','new-sell','SELL',7000,'0.5','8')],created:7000);
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$buy),'new authoritative fill invalidates the prepared campaign');
strategyLedgerCheck($reader->snapshot($market)['campaign']===['side'=>'sell','quantity'=>'0.5','value'=>'4','last_price'=>'8'],
    'opposite-side fill resets campaign quantity and value');
strategyLedgerOrder($ledger,$account,$target,'history-summary',
    [strategyLedgerFill('sell-history','history-summary','SELL',7500,'1','10')],'history_only',created:7500);
strategyLedgerCheck($reader->snapshot($market)['campaign']===['side'=>'sell','quantity'=>'1.5','value'=>'14','last_price'=>'10'],
    'actual fills in a history-only order continue the campaign');
strategyLedgerOrder($ledger,$account,$target,'partial-buy',
    [strategyLedgerFill('buy-partial','partial-buy','BUY',8000,'0.5','11')],'partially_filled','2',created:8000);
$partial=$reader->snapshot($market);
strategyLedgerCheck($partial['campaign']===['side'=>'buy','quantity'=>'0.5','value'=>'5.5','last_price'=>'11'],
    'partially-filled order contributes executed quantity only');
strategyLedgerOrder($ledger,$account,$target,'unfilled-order',[],'open','2',created:9000);
strategyLedgerCheck($reader->snapshot($market)['campaign']===$partial['campaign'],'unfilled order does not manufacture a strategy campaign');
strategyLedgerRejects(fn()=>$reader->assertCurrent($market,$partial),'changed account revision invalidates provenance even without a new actual fill');

$original=strategyLedgerMetadata($db,$account,'partial-buy');
$cases=[
    'legacy filled order without M3 evidence'=>[],
    'invalid JSON metadata'=>'{',
    'non-object metadata'=>'"not evidence"',
];
foreach ($cases as $label=>$bad) {
    strategyLedgerRejects(function()use($db,$account,$bad,$reader,$market):void {
        // Expression indexes may reject malformed evidence before the reader can see it.
        strategyLedgerSetMetadata($db,$account,'partial-buy',$bad);
        $reader->snapshot($market);
    },$label.' is refused');
    strategyLedgerSetMetadata($db,$account,'partial-buy',$original);
}
foreach (['order'=>'wrong-order','symbol'=>'ETH/USD','side'=>'SELL','timestamp'=>8000.5,
    'amount'=>'0.4','cost'=>'5.4','price'=>'0'] as $field=>$value) {
    $bad=$original;$bad['m3']['fills']['buy-partial'][$field]=$value;
    strategyLedgerSetMetadata($db,$account,'partial-buy',$bad);
    strategyLedgerRejects(fn()=>$reader->snapshot($market),'conflicting or invalid fill '.$field.' cannot authorize a campaign');
    strategyLedgerSetMetadata($db,$account,'partial-buy',$original);
}
foreach (['amount'=>0.5,'price'=>11.0,'cost'=>5.5] as $field=>$value) {
    $bad=$original;$bad['m3']['fills']['buy-partial'][$field]=$value;
    // Preserve the .0 distinction so a float cannot become an integer during JSON serialization.
    strategyLedgerSetMetadata($db,$account,'partial-buy',json_encode($bad,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    strategyLedgerRejects(fn()=>$reader->snapshot($market),'persisted floating-point fill '.$field.' is not exact M3 evidence');
    strategyLedgerSetMetadata($db,$account,'partial-buy',$original);
}
$bad=$original;$bad['m3']['fills']=['wrong-key'=>$original['m3']['fills']['buy-partial']];
strategyLedgerSetMetadata($db,$account,'partial-buy',$bad);
strategyLedgerRejects(fn()=>$reader->snapshot($market),'fill map identity must match the exchange trade ID');
$bad=$original;$bad['m3']['fills']['buy-partial']['id']='buy-late';
$bad['m3']['fills']=['buy-late'=>$bad['m3']['fills']['buy-partial']];
strategyLedgerSetMetadata($db,$account,'partial-buy',$bad);
strategyLedgerRejects(fn()=>$reader->snapshot($market),'a trade identity cannot be counted under two orders');
strategyLedgerSetMetadata($db,$account,'partial-buy',$original);
$opposite=strategyLedgerMetadata($db,$account,'middle-sell');
$ambiguous=$opposite;$ambiguous['m3']['fills']['sell-middle']['timestamp']=5000;
strategyLedgerSetMetadata($db,$account,'middle-sell',$ambiguous);
strategyLedgerRejects(fn()=>$reader->snapshot($market),'same-time opposing fills fail closed instead of choosing ID order',
    'ambiguous chronological order');
strategyLedgerSetMetadata($db,$account,'middle-sell',$opposite);

foreach (['HardT0','HardT1','HardH0'] as $kind) {
    $db->pdo()->prepare('UPDATE exchange_accounts SET hard_t0_json=? WHERE id=?')
        ->execute([Numbers::json(['kind'=>$kind,'hardpoint_id'=>'123456789','cutoff_ms'=>5000]),$account]);
    strategyLedgerRejects(fn()=>$reader->snapshot($market),$kind.' cannot silently become an empty or truncated campaign',
        'verified hard-point ancestry');
}
$db->pdo()->prepare('UPDATE exchange_accounts SET hard_t0_json=NULL,baseline_completed_trades=1 WHERE id=?')->execute([$account]);
strategyLedgerRejects(fn()=>$reader->snapshot($market),'archived completed trades require original campaign evidence',
    'verified hard-point ancestry');
$db->pdo()->prepare('UPDATE exchange_accounts SET baseline_completed_trades=0 WHERE id=?')->execute([$account]);
$finalBefore=$ledger->accountSnapshot($account);
$reader->assertCurrent($market,$reader->snapshot($market));
strategyLedgerCheck($ledger->accountSnapshot($account)===$finalBefore,'validation and repeated guards preserve every source financial row');

echo json_encode(['suite'=>'m5-strategy-ledger','status'=>'passed','checks'=>$checks,
    'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
