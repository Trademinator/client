<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{Archive,CampaignPrice,Engine,Settings,Store,TwoOrderEngine};

function priceCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
$config=Settings::validate(['account'=>'dual-price','source_exchange'=>'binance','execution_exchange'=>'binance',
    'reporting_currency'=>'USD','balances'=>['USD'=>'100000','BTC'=>'0'],'policy'=>'main_only',
    'submission_delay_ms'=>0,'cancellation_delay_ms'=>0,'stale_ms'=>10000,
    'markets'=>['BTC/USD'=>['tick_size'=>'0.01','amount_step'=>'0.00001','minimum_amount'=>'0.00001',
        'minimum_cost'=>'1','maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.25','period_ms'=>1000,'evaluation_ms'=>1000]]]);
$symbol='BTC/USD';
foreach ([Engine::class,TwoOrderEngine::class] as $class) {
    $engine=new $class($config);
    $engine->state['campaigns'][$symbol]=['side'=>'buy','quantity'=>'1','value'=>'50042.4529'];
    $engine->state['fills'][]=['symbol'=>$symbol,'side'=>'buy','price'=>'49116.02'];
    $t=1000;
    foreach (['49117.79','49138.28','49180.92','49360.01','49116.02','49116.01'] as $price) {
        $engine->apply(['type'=>'book','symbol'=>$symbol,'time_ms'=>$t++,'asks'=>[[$price,'1']],'bids'=>[['49000','1']]]);
        $engine->apply(['type'=>'evaluate','symbol'=>$symbol,'time_ms'=>$t++,'action'=>'buy','q3bar'=>'0.01']);
        priceCheck(count($engine->state['orders'])===($price==='49116.01'?1:0),"$class BTC/USD BUY at $price");
    }
    priceCheck(bccomp($engine->state['campaigns'][$symbol]['last_price'],'49116.01',24)===0,'fill updates prior execution');
    $engine->state['campaigns'][$symbol]=['side'=>'sell','quantity'=>'2','value'=>'100000','last_price'=>'51000'];
    $engine->state['orders']['parent']=['price'=>'49999'];
    $permits=new ReflectionMethod($engine,'permitsLimit');
    foreach (['50001','51000','51000.01'] as $price) {
        priceCheck($permits->invoke($engine,$symbol,'sell',$price,'parent')===($price==='51000.01'),"SELL Backup checks campaign and Main at $price");
    }
}
foreach (['buy','sell'] as $side) {
    $campaign=['side'=>$side,'quantity'=>'2','value'=>'200','last_price'=>$side==='buy'?'101':'99'];
    priceCheck(!CampaignPrice::allows($campaign,$side,'100'),"$side rejects equality with average alone");
    priceCheck(CampaignPrice::allows($campaign,$side==='buy'?'sell':'buy','100'),"$side reset on reversal");
}
$dir=sys_get_temp_dir().'/campaign-'.bin2hex(random_bytes(8));
try {
    $store=new Store($dir);
    $db=new PDO('sqlite::memory:');
    Archive::install($db);
    $state=['_history'=>['removed'=>['fills'=>2]],'fills'=>[],
        'campaigns'=>[$symbol=>['side'=>'buy','quantity'=>'2','value'=>'199']]];
    foreach (['100','99'] as $i=>$price) {
        $json=json_encode(['symbol'=>$symbol,'side'=>'buy','price'=>$price],JSON_THROW_ON_ERROR);
        $db->prepare('INSERT INTO archived_state VALUES(?,?,?,?,?,?)')
            ->execute(['quiet','fills',$i,$i,hash('sha256',$json),'Z'.gzdeflate($json)]);
    }
    Archive::restoreLastPrices($db,'quiet',$state);
    priceCheck($state['campaigns'][$symbol]['last_price']==='99','latest verified archived execution restored');
    $store->create('source',$config);
    $append=new ReflectionMethod($store,'appendBatch');
    $i=0;
    foreach (['51000','49000','49500'] as $price) {
        $events=[['type'=>'book','asks'=>[[$price,'1']],'bids'=>[['48000','1']]],['type'=>'evaluate','action'=>'buy','q3bar'=>'0.01']];
        foreach ($events as $event) {
            ++$i;
            $append->invoke($store,'source',[$event+['id'=>"e$i",'symbol'=>$symbol,'time_ms'=>$i*1000]],true);
        }
    }
    priceCheck(count($store->run('source')['state']['fills'])===3,'legacy averaging accepted a rebound');
    priceCheck($store->replay('source','old')['matched'],'historical replay remains exact');
    $store->applyBatch('source',[
        ['id'=>'next','type'=>'book','time_ms'=>7000,'symbol'=>$symbol,'asks'=>[['49600','1']],'bids'=>[['48000','1']]],
        ['id'=>'decision','type'=>'evaluate','time_ms'=>7001,'symbol'=>$symbol,'action'=>'buy','q3bar'=>'0.01']]);
    priceCheck(count($store->run('source')['state']['orders'])===3,'upgraded simulation rejects the next rebound');
    priceCheck($store->replay('source','mixed')['matched'],'mixed replay preserves rule boundary');
} finally {
    unset($store);
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    rmdir($dir);
}
