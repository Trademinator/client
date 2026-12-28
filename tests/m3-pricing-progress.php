<?php

declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,Numbers,Prices,Runtime,Settings};
use React\Promise\Deferred;
use function React\Promise\resolve;
use function React\Async\await;

$checks=0;
function check(bool $ok,string $message): void { global $checks; if (!$ok) { throw new RuntimeException($message); } ++$checks; echo 'PASS '.$message.PHP_EOL; }
class PriceRest
{
    public string $id='fixture';
    public mixed $marketsLoading=null;
    public bool $reloadingMarkets=false;
    public array $has=['fetchLedger'=>true,'fetchOHLCV'=>true];
    public array $timeframes=['1m'=>'1m'];
    public array $markets=['BTC/USD'=>['symbol'=>'BTC/USD','spot'=>false],'BTC/MXN'=>['symbol'=>'BTC/MXN','spot'=>false],'MXN/USD'=>['symbol'=>'MXN/USD','spot'=>false]];
    public array $calls=[];
    public int $loads=0;
    public int $closes=0;
    public ?Deferred $pending=null;
    public bool $missing=false;
    public bool $future=false;
    public bool $badWithdrawal=false;
    public int $time=1700000000100;
    public function load_markets(): object { ++$this->loads; return resolve($this->markets); }
    public function fetch_balance(): object { return resolve(['total'=>['BTC'=>'2'],'free'=>['BTC'=>'2'],'used'=>['BTC'=>'0']]); }
    public function fetch_my_trades(...$args): object { return resolve([]); }
    public function fetch_open_orders(...$args): object { return resolve([]); }
    public function fetch_ledger(...$args): object
    {
        $rows=[];
        foreach (['PRIVATE_DEPOSIT_ONE','PRIVATE_DEPOSIT_TWO'] as $i=>$id) {
            $rows[]=['id'=>$id,'type'=>'transaction','direction'=>'in','status'=>'ok','currency'=>'BTC','amount'=>'1','timestamp'=>$this->time+$i*100,'info'=>['address'=>'PRIVATE_ADDRESS']];
        }
        if ($this->badWithdrawal) { $rows[]=['id'=>'PRIVATE_WITHDRAWAL','type'=>'transaction','direction'=>'out','status'=>'ok','currency'=>'BTC','amount'=>'3','timestamp'=>$this->time+1000]; }
        return resolve($rows);
    }
    public function fetch_ohlcv(string $symbol,string $period,int $since,int $limit): object
    {
        $this->calls[]=['symbol'=>$symbol,'period'=>$period,'since'=>$since];
        if ($this->pending!==null) { return $this->pending->promise(); }
        return resolve($this->missing?[]:[[$since+($this->future?60000:0),'10','10','10','10','1']]);
    }
    public function close(): void { ++$this->closes; }
}
$account=['public_price_exchanges'=>[],'coingecko_ids'=>[]];
$rest=new PriceRest(); $prices=new Prices($rest,$account,1000);
$a=await($prices->estimate('BTC','USD',$rest->time)); $b=await($prices->estimate('BTC','USD',$rest->time+100));
check($a['price']==='10' && $b['price']==='10' && count($rest->calls)===1 && $rest->loads===1, 'nearby historical deposits share one exact candle lookup and market load');
check($a['at_ms']===$rest->time && $b['at_ms']===$rest->time+100, 'cached candle reuse preserves each deposit timestamp in its basis evidence');
$c=await($prices->estimate('USD','BTC',$rest->time));
check($c['price']==='0.1' && count($rest->calls)===1, 'inverse historical valuation reuses the same observed candle');
await($prices->estimate('BTC','USD',$rest->time+60000));
check(count($rest->calls)===2, 'a different candle interval fetches distinct historical evidence');
$prices->close(); check($rest->closes===0, 'closing price work leaves the shared exchange transport open');

$rest=new PriceRest(); $rest->markets=['BTC/USD'=>['symbol'=>'BTC/USD'],'USDT/USD'=>['symbol'=>'USDT/USD']]; $rest->missing=true;
$prices=new Prices($rest,$account,1000);
check(await($prices->estimate('BTC','USD',$rest->time))===null, 'missing historical data remains unknown');
await($prices->estimate('BTC','USD',$rest->time));
check(count($rest->calls)===1, 'one snapshot caches unavailable candles and does not fetch a useless second bridge leg');
$prices->close(); $rest->missing=false; $prices=new Prices($rest,$account,1000);
check(await($prices->estimate('BTC','USD',$rest->time))!==null, 'a later snapshot retries previously unavailable pricing evidence'); $prices->close();
$rest=new PriceRest(); $rest->markets=['BTC/USD'=>['symbol'=>'BTC/USD']]; $rest->future=true; $prices=new Prices($rest,$account,1000);
check(await($prices->estimate('BTC','USD',$rest->time))===null, 'future candles cannot replace missing historical candles'); $prices->close();

// A provider with a CAD/USD candle but no MXN market cannot price CAD/MXN.
$rest=new PriceRest();
$rest->markets=['USD/CAD'=>[],'CAD/BTC'=>[],'CAD/USDT'=>[]];
$prices=new Prices($rest,$account,1000);
check(await($prices->estimate('CAD','MXN',$rest->time))===null && !$rest->calls,
    'No OHLCV requests for disconnected historical FX routes');
$prices->close();
$rest->markets['MXN/USD']=[];
$prices=new Prices($rest,$account,1000);
$rate=await($prices->estimate('CAD','MXN',$rest->time));
check($rate['price']==='0.01' && $rate['via']==='USD' && $rate['at_ms']===$rest->time
    && array_column($rest->calls,'symbol')===['USD/CAD','MXN/USD'],
    'Fresh catalog restores an inverse route with both original candle checks');
$prices->close();

class PriceFallback extends PriceRest
{
    public static int $instances=0;
    public static ?self $last=null;
    public function __construct(array $options) { ++self::$instances; self::$last=$this; }
}
class_alias(PriceFallback::class,'ccxt\\async\\m3fixtureprices');
$rest=new PriceRest(); $rest->has['fetchOHLCV']=false;
$prices=new Prices($rest,['public_price_exchanges'=>['m3fixtureprices'],'coingecko_ids'=>[]],1000);
await($prices->estimate('BTC','USD',$rest->time)); await($prices->estimate('BTC','USD',$rest->time+60000));
check(PriceFallback::$instances===1 && PriceFallback::$last->loads===1, 'fallback exchange clients and market catalogs are reused across deposits');
$prices->close(); check(PriceFallback::$last->closes===1 && $rest->closes===0, 'price cleanup closes owned fallback clients exactly once');

$cancelled=false; $rest=new PriceRest(); $rest->markets=['BTC/USD'=>['symbol'=>'BTC/USD']];
$rest->pending=new Deferred(function () use (&$cancelled): void { $cancelled=true; }); $prices=new Prices($rest,$account,100);
$start=microtime(true); $result=await($prices->estimate('BTC','USD',$rest->time));
check($result===null && $cancelled && microtime(true)-$start<2, 'a stalled public request times out and cancels without inventing a basis');
check($prices->progress()['requests_started']===$prices->progress()['requests_finished'], 'timeout completes the visible request counters'); $prices->close();

function runtimeFixture(PriceRest $rest, array &$events): array
{
    $db=new Database(':memory:'); $ledger=new Ledger($db); $id=$ledger->createAccount('fixture','Price progress');
    $ledger->registerMarket($id,'BTC/USD','BTC','USD'); $ledger->registerMarket($id,'BTC/MXN','BTC','MXN');
    $settings=Settings::validate(['timeout_ms'=>60000,'accounts'=>[['account_id'=>$id,'history_since_ms'=>0,'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]]);
    $adapter=new CcxtAccount('fixture',$settings,$settings['accounts'][0],$rest);
    $runtime=new Runtime($db,$settings,fn()=>$adapter,function($level,$event,$context,$message) use (&$events): void {$events[]=compact('event','context','message');});
    return [$db,$ledger,$runtime,$id];
}
$rest=new PriceRest(); $rest->badWithdrawal=true; $events=[]; [$db,$ledger,$runtime,$id]=runtimeFixture($rest,$events);
$before=$ledger->accountSnapshot($id); $runtime->tick(); $state=$runtime->status()['accounts'][$id];
check($state['state']==='RECOVERING' && $state['last_error']['stage']==='inventory_validation' && $state['last_error']['reason']==='inventory_shortfall', 'runtime reports the inventory failure before starting deposit pricing');
check($rest->calls===[] && $state['last_error']['inventory_shortfall']==='1', 'an unfunded history makes zero public candle requests and reports its shortage');
check($before===$ledger->accountSnapshot($id) && !$state['rest_ok'], 'failed preview changes no live financial rows or readiness');
check($state['inventory_preview']['status']==='failed' && $state['inventory_preview']['stage']==='rebuild'
    && str_ends_with($state['inventory_preview']['path'],'.sqlite') && $state['inventory_preview']['finished_at_ms']!==null,
    'exchange status exposes the latest inventory preview path and failure stage');
check(!str_contains(json_encode([$state,$events]),'PRIVATE_'), 'runtime outflow events and status redact raw operation identifiers and exchange details'); $runtime->close();

$rest=new PriceRest(); $rest->pending=new Deferred(); $events=[]; [$db,$ledger,$runtime,$id]=runtimeFixture($rest,$events); $now=(int)floor(microtime(true)*1000);
$runtime->tick($now); $state=$runtime->status()['accounts'][$id];
check($state['sync']['stage']==='deposit_pricing' && $state['sync']['pricing']['deposits_total']===2 && $state['sync']['pricing']['deposits_finished']===0, 'status shows the total deposits and completed pricing work');
check($state['inventory_preview']['status']==='passed' && !$state['rest_ok'], 'passing inventory preview does not imply successful REST reconciliation');
check($state['sync']['request']['operation']==='fetch_ohlcv' && $state['sync']['request']['symbol']==='BTC/USD' && $state['sync']['request']['provider']==='fixture' && $state['sync']['request']['in_flight'], 'status names the current historical provider symbol and request');
check($state['sync']['requests_started']===2 && $state['sync']['requests_finished']===1 && !$state['rest_ok'], 'pending pricing request is counted separately and does not imply reconciliation');
$runtime->tick($now+30001); $progress=array_values(array_filter($events,static fn($e)=>$e['event']==='exchange_sync_progress'));
check(count($progress)===1 && str_contains($progress[0]['message'],'fetch_ohlcv BTC/USD'), 'normal info events identify long-running pricing requests');
check(!str_contains(json_encode([$state,$events]),'PRIVATE_'), 'pricing progress includes neither raw deposit IDs nor private response data');
$since=intdiv($rest->time,60000)*60000; $rest->pending->resolve([[$since,'10','10','10','10','1']]);
$state=$runtime->status()['accounts'][$id];
check($state['rest_ok'] && !$state['sync']['in_progress'] && count($rest->calls)===1, 'cached pricing completes both deposits and reconciles the snapshot');
check(count((new Accounting($db))->rows('SELECT id FROM operations'))===2 && $ledger->expectedBalances($id)===['BTC'=>'2'], 'pricing creates no extra financial operations');
check(array_column($rest->calls,'symbol')===['BTC/USD'], 'a single account never requests FX for transfers between its own markets'); $runtime->close();

$rest=new PriceRest(); $rest->pending=new Deferred(); $events=[]; [$db,$ledger,$runtime,$id]=runtimeFixture($rest,$events);
$runtime->tick(); $runtime->close();
check(!$runtime->status()['accounts'][$id]['sync']['in_progress'] && $rest->closes===1, 'shutdown clears pending price work and closes exchange transport once');
check((new Accounting($db))->rows('SELECT id FROM operations')===[], 'shutdown during pricing cannot ingest a late snapshot');
$directory=sys_get_temp_dir().'/candles-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
try {
    $venue=new class extends PriceRest {
        public string $mode='exact';
        public function fetch_ohlcv(string $symbol,string $period,int $since,int $limit): object {
            $this->calls[]=$since;
            return match($this->mode) {
                'later'=>resolve([[$since+60000,'7'],[$since+120000,'8']]),
                'empty'=>resolve([]),
                'error'=>throw new RuntimeException('offline'),
                default=>resolve([[$since,'10.123456789012345678901234']]),
            };
        }
    };
    $venue->markets=['BTC/USD'=>['id'=>'XBTUSD']];
    $read=static function(int $time) use ($venue,$directory):?array {
        $cache=\Trademinator\Client\M3\HistoricalCandles::open($directory);
        $reader=new Prices($venue,['public_price_exchanges'=>[]],1000,candles:$cache);
        try { return await($reader->estimate('BTC','USD',$time)); }
        finally { $reader->close(); }
    };
    $t=$venue->time;
    $first=$read($t);
    check($first['price']==='10.123456789012345678901234' && $first===$read($t)
        && count($venue->calls)===1 && $venue->loads===2,'reopening SQLite preserves full decimal evidence and market loads');
    $venue->has['fetchOHLCV']=false;
    check($read($t)===null,'cache cannot bypass current OHLCV capabilities');
    $venue->has['fetchOHLCV']=true;
    $venue->id='other';
    $read($t);
    $venue->markets['BTC/USD']['id']='BTCUSD';
    $read($t);
    check(count($venue->calls)===3,'provider and market ID isolate historical evidence');
    $db=new PDO('sqlite:'.$directory.'/historical-candles.sqlite');
    $db->exec("UPDATE candles SET bars='[[1699999980000,9]]'");
    check($read($t)['price']===$first['price'] && count($venue->calls)===4,'modified historical evidence is refetched');
    $db->exec('UPDATE candles SET expires=0');
    $read($t);
    check(count($venue->calls)===5,'expired historical evidence is refetched');
    $venue->mode='later';
    check($read($t+60000)===null && $read($t+60000)===null && count($venue->calls)===6,
        'a later page still yields no matching candle on cold and warm reads');
    foreach (['empty','error'] as $mode) {
        $venue->mode=$mode;
        $before=count($venue->calls);
        $read($t+120000); $read($t+120000);
        check(count($venue->calls)===$before+2,$mode.' responses are never persisted');
    }
    $venue->mode='exact';
    $now=time()*1000;
    $before=count($venue->calls);
    $read($now); $read($now);
    check(count($venue->calls)===$before+2,'forming candles are always fetched');
    $cache=\Trademinator\Client\M3\HistoricalCandles::open($directory);
    $kraken=new \ccxt\async\kraken();
    $kraken->markets=['BTC/USD'=>['id'=>'XBTUSD','type'=>'spot']];
    $day=86400000;$floor=intdiv(time()*1000,$day)*$day-720*$day;
    $scope=$cache->scope($kraken,'BTC/USD','1d',$floor-3*$day,$day);
    $cache->outside($scope,$floor-3*$day,$day,[[$floor,'1'],[$floor+$day,'2']]);
    $scope2=$cache->scope($kraken,'BTC/USD','1d',$floor-$day,$day);
    check(\Trademinator\Client\M3\HistoricalCandles::open($directory)->outside($scope2,$floor-$day,$day),'verified coverage survives restart for an older Kraken request');
    $kraken->markets['BTC/USD']['id']='changed';
    check(!$cache->outside($cache->scope($kraken,'BTC/USD','1d',$floor-$day,$day),$floor-$day,$day),'coverage isolated by market');
    $db->exec("UPDATE observations SET mac='tampered'");
    check(!$cache->outside($scope2,$floor-$day,$day),'tampered coverage rejected');
    \Trademinator\Client\M3\HistoricalCandles::invalidate($directory);
    check(!$db->query('SELECT COUNT(*) FROM candles')->fetchColumn() && !$db->query('SELECT COUNT(*) FROM observations')->fetchColumn(),'correction clears both disposable caches');
    unset($cache,$db);
    file_put_contents($directory.'/historical-candles.sqlite','invalid');
    check($read($t)['price']===$first['price'] && count($venue->calls)===$before+3,'damaged cache falls back to normal price collection');
} finally {
    foreach (array_diff(scandir($directory),['.','..']) as $file) { unlink($directory.'/'.$file); }
    rmdir($directory);
}
$rest=new PriceRest();$t=$rest->time;
$fills=new \Trademinator\Client\M3\ExecutionRates(new Database(':memory:'),'fixture',[
    ['id'=>'1','symbol'=>'ETH/CAD','timestamp'=>$t,'amount'=>'0.5','cost'=>'1200'],
    ['id'=>'2','symbol'=>'ETH/CAD','timestamp'=>$t,'amount'=>'1.5','cost'=>'3899'],
    ['id'=>'3','symbol'=>'ETH/CAD','timestamp'=>$t+1,'amount'=>'1','cost'=>'9000'],
    ['id'=>'4','symbol'=>'ETH/USD','timestamp'=>$t,'amount'=>'1','cost'=>'1800'],
    ['id'=>'5','symbol'=>'USD/MXN','timestamp'=>$t,'amount'=>'1','cost'=>'20'],
]);
check($fills->rate('ETH','CAD',$t)['price']==='2549.5' && $fills->rate('ETH','CAD',$t-1)===null,'gross execution VWAP excludes future fills');
check(bccomp($fills->rate('CAD','ETH',$t)['price'],bcdiv('2','5099',24),24)===0 && !$fills->rate('ETH','CAD',$t+60002),'bounded inverse execution');
$fake=new class {
    public array $queue=[],$calls=[];
    public function historicalPrices($id,$points) {
        $this->calls[]=$points;
        foreach ($points as &$p) {
            $end=intdiv($p['at_ms'],60000)*60000+($p['symbol']==='BAD/CAD'?60000:0);
            $p['observation']=($p['symbol']==='ETH/MXN' || ($p['exchange']==='fixture' && $p['symbol']==='BTC/CAD'))?null:['period'=>'1m','price'=>'12.34','start_ms'=>$end-60000,'end_ms'=>$end];
        }
        $this->queue[]=['request_id'=>$id,'status'=>200,'error'=>null,'data'=>['points'=>$points]];
    }
    public function poll() { $rows=$this->queue;$this->queue=[];return $rows; }
    public function cancelAll() {}
};
$maps=new \Trademinator\Client\M3\CoinGeckoMappings(['enabled'=>false]);
$server=new \Trademinator\Client\M3\ValuationServer(['url'=>'https://test','token'=>'fixture'],$fake);
(new ReflectionProperty($maps,'valuation'))->setValue($maps,$server);
$prices=new Prices($rest,['public_price_exchanges'=>[]],1000,$maps,executions:$fills);
$pending=(\React\Async\async(fn()=>$prices->prime([['ETH','CAD',$t],['BTC','USD',$t],['SOL','CAD',$t],['BAD','CAD',$t],['ETH','MXN',$t]])))();
$server->tick();await($pending);
check(count($fake->calls)===1 && array_column($fake->calls[0],'symbol')===['SOL/CAD','BAD/CAD','ETH/MXN'] && array_keys($fake->calls[0][0])===['exchange','symbol','at_ms'],'execution and exchange precede minimal batched server requests');
check(await($prices->estimate('ETH','CAD',$t))['source']==='execution:fixture' && await($prices->estimate('BTC','USD',$t))['source']==='ccxt:fixture','execution and exchange provenance');
$observed=await($prices->estimate('SOL','CAD',$t));
check($observed['price']==='12.34' && $observed['requires_confirmation'] && $observed['source']==='server:fixture','completed close remains subject to review');
check(await($prices->estimate('BAD','CAD',$t))===null,'future server close rejected');
check(await($prices->estimate('ETH','MXN',$t))['price']==='36000','execution bridge follows same venue miss');
$prices->close();
$prices=new Prices($rest,['public_price_exchanges'=>['kraken']],1000,$maps);
$pending=(\React\Async\async(fn()=>$prices->prime([['BTC','CAD',$t]])))();
$server->tick();$server->tick();await($pending);
check(await($prices->estimate('BTC','CAD',$t))['source']==='server:kraken' && count($fake->calls)===3,'alternate server venue only after local options miss');
$prices->close();$server->close();
echo json_encode(['suite'=>'m3-pricing-progress','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
