<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Config;
use Trademinator\Client\M6\ChartStore;

$root=sys_get_temp_dir().'/tm-charts-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) { throw new RuntimeException('Temporary directory unavailable'); }
$checks=0;
$check=static function(bool $valid,string $label)use(&$checks):void {
    if (!$valid) { throw new RuntimeException($label); }
    echo 'PASS '.$label.PHP_EOL;
    ++$checks;
};
try {
    $config=new Config(['data_dir'=>$root,'web_ui'=>['chart_cache_mb'=>4]]);
    $a=['id'=>'demo','mode'=>'paper','exchange'=>'kraken','markets'=>[['symbol'=>'ETH/USD']]];
    $scope=['account'=>'demo','mode'=>'paper','symbol'=>'ETH/USD','count'=>4];
    $market=['is_active'=>true,'subscription_id'=>'fixture','exchange'=>'kraken','symbol'=>'ETH/USD',
        'chart_period'=>'1d','has_winner'=>true];
    $args=ChartStore::resolve($scope,['catalog'=>[$market]],[$a]);
    $check($args['period']==='1d'&&$args['subscription']==='fixture','Candle period comes from the subscribed market');
    foreach (['bitso'=>'ATOM/USD','kraken'=>'XRP/USDC','binance'=>'BTC/USDT','ndax'=>'BTC/CAD',
        'cryptocom'=>'CRO/BTC','poloniex'=>'ETH/BTC','future_exchange'=>'NEW/QUOTE'] as $venue=>$symbol) {
        $sub=['exchange'=>$venue,'symbol'=>$symbol]+$market;
        $catalog=[['subscription_id'=>'wrong']+$sub,$sub];
        $scopeDb=new PDO('sqlite::memory:');
        $scopeDb->exec('CREATE TABLE exchange_accounts(id TEXT,exchange TEXT);CREATE TABLE markets(account_id TEXT,symbol TEXT,subscription_id TEXT)');
        $scopeDb->prepare('INSERT INTO exchange_accounts VALUES(?,?)')->execute(['demo',$venue]);
        $insert=$scopeDb->prepare('INSERT INTO markets VALUES(?,?,?)');
        for ($i=0;$i<60;$i++) { $insert->execute(['demo',"OTHER$i/USD",'wrong']); }
        $insert->execute(['demo',$symbol,'fixture']);
        $run=['source_exchange'=>$venue,'markets'=>[['symbol'=>$symbol,'subscription'=>'fixture']]]+$a;
        foreach (['live','paper'] as $mode) {
            $query=compact('mode','symbol')+['part'=>'preview']+$scope;
            $scopeFor=static fn($q)=>$mode==='live'?ChartStore::liveScope($scopeDb,$q):[$run];
            $resolved=ChartStore::resolve($query,compact('catalog'),$scopeFor($query));
            $check($resolved['exchange']===$venue && $resolved['subscription']==='fixture'
                && $resolved['part']==='preview',"$venue $mode binds exact subscription beyond the status limit");
            try {
                $wrong=['account'=>'absent']+$query;
                ChartStore::resolve($wrong,compact('catalog'),$scopeFor($wrong));
                throw new RuntimeException('accepted wrong account');
            } catch (RuntimeException $e) { $check($e->getMessage()==='forbidden',"$venue $mode rejects wrong account"); }
        }
    }
    $market['is_active']=false;
    try {
        ChartStore::resolve($scope,['catalog'=>[$market]],[$a]);
        throw new RuntimeException('Accepted an inactive subscription');
    } catch (RuntimeException $e) {
        $check($e->getMessage()==='forbidden','Inactive subscriptions cannot request charts');
    }
    $calls=[];
    $day=86400000;
    $current=intdiv((int)(microtime(true)*1000),$day)*$day;
    $bar=static fn($ms,$close='100.123456789123456789')=>[$ms,'100','110','90',$close,'12.42'];
    $exchange=static function($exchange,$symbol,$period,$from,$count)use(&$calls,$current,$bar,$day) {
        $calls[]=['exchange',$from,$count];
        return [$bar($current-$day),$bar($current-3*$day),$bar($current),$bar($current-2*$day,'120'),$bar($current+1)];
    };
    $server=static function($id,$query)use(&$calls,$bar,$day,$current) {
        $calls[]=['server',$query['before']??0,$query['count']];
        return ['period'=>'1d','owner'=>true,'algorithm'=>'sensitive','indicators'=>[['name'=>'owner-only']],
            'candles'=>[$bar($current-2*$day,'102'),$bar($current-$day,'104')]];
    };
    $waiting=ChartStore::read($config,['period'=>null],false,$exchange,$server);
    $check($waiting['waiting'] && !$calls && !$waiting['candles'],'Never select an arbitrary period before the first winner');
    $page=ChartStore::read($config,$args,false,$exchange,$server);
    $check($calls===[['exchange',$current-3*$day,4],['server',$current-$day,1]],'Only the missing price interval is requested from Trademinator');
    $check(array_column($page['candles'],0)===[$current-3*$day,$current-2*$day,$current-$day,$current]
        && bccomp($page['candles'][1][4],'102',24)===0 && bccomp($page['candles'][2][4],'100.123456789123456789',24)===0,
        'Merge is sorted and preserves precise exchange decimals over fallback duplicates');
    $check(!$page['stale'] && !$page['incomplete'] && !isset($page['algorithm']) && !isset($page['indicators']),
        'Successful fallback keeps private metadata out of regular chart responses');
    $calls=[];
    $again=ChartStore::read($config,$args,false,$exchange,$server);
    $check(!$calls && $again['source']==='Cache' && $again['candles']===$page['candles'],'Fresh cache hit has no transport');
    $preview=ChartStore::read($config,['part'=>'preview']+$args,true,$exchange,$server);
    $check(!$calls && $preview['stale'] && $preview['candles']===$page['candles']
        && !isset($preview['algorithm']),'Cache preview is provisional and never calls a transport');
    foreach (['exchange'=>'other','symbol'=>'OTHER/USD','period'=>'1h'] as $field=>$value) {
        $miss=ChartStore::read($config,['part'=>'preview',$field=>$value]+$args,false,$exchange,$server);
        $check(!$calls && !$miss['candles'],"Cache isolation by $field");
    }
    $prices=ChartStore::read($config,['part'=>'candles']+$args,true,$exchange,$server);
    $check(!$calls && $prices['candles']===$page['candles'] && !isset($prices['algorithm']),'Prices do not wait for owner data');
    try {
        ChartStore::read($config,['part'=>'indicators']+$args,false,$exchange,$server);
        throw new RuntimeException('accepted non-owner');
    } catch (RuntimeException $e) { $check(!$calls && $e->getMessage()==='forbidden','Reject non-owner indicators before transport'); }
    $meta=ChartStore::read($config,['part'=>'indicators']+$args,true,$exchange,$server);
    $check($calls===[['server',0,4]] && $meta['algorithm']==='sensitive' && !isset($meta['candles']),
        'Owner overlay uses only the server and returns no prices');
    $calls=[];
    $owner=ChartStore::read($config,$args,true,$exchange,$server);
    $check($calls===[['server',0,4]] && $owner['algorithm']==='sensitive','Owner reads receive separately authorized metadata');
    $calls=[];
    $again=ChartStore::read($config,['skip_metadata'=>true]+$args,true,$exchange,$server);
    $file=$root.'/chart-cache.sqlite';
    $check(!$calls && !isset($again['algorithm']) && !str_contains(file_get_contents($file),'sensitive'),
        'Throttled owner reads avoid additional requests and never persist private metadata');
    $db=new PDO('sqlite:'.$file);
    $db->exec('BEGIN IMMEDIATE');$calls=[];
    try {$idle=ChartStore::read($config,['skip_metadata'=>true]+$args,true,$exchange,$server);}
    finally {$db->exec('ROLLBACK');}
    $check(!$calls && count($idle['candles'])===count($again['candles']),'Fresh chart cache reads need no writer transaction');
    $db->exec("UPDATE bars SET observed=observed-720001 WHERE ms=$current");
    $page=ChartStore::read($config,$args,false,$exchange,$server);
    $check($calls===[['exchange',$current,1]] && !$page['stale'],'Refresh the incomplete candle alone at the proportional deadline');
    $db->exec("UPDATE bars SET observed=observed-720001 WHERE ms=$current");
    $fail=static fn()=>throw new RuntimeException('transport offline');
    $stale=ChartStore::read($config,['has_winner'=>false]+$args,false,$fail,$fail);
    $check($stale['stale'] && $stale['last_winner'] && $stale['observed_at_ms']<$page['observed_at_ms']
        && count($stale['candles'])===4,'Outage retains the prior candles, observation time and last winning period warning');
    $db->exec("UPDATE bars SET observed=ms+1000 WHERE ms=".($current-$day));
    $calls=[];
    ChartStore::read($config,$args,false,$exchange,$server);
    $check($calls===[['exchange',$current-$day,2]],'Last partial observation is never treated as an authoritative closed candle');
    $db=null;
    // Empty UTC windows on a daily market: preserve native times without
    // promoting a shifted or sparse series into the aligned candle cache.
    $daily=['exchange'=>'bitso','symbol'=>'ATOM/USD','part'=>'candles']+$args;
    $shifted=[$bar($current-2*$day+21600000),$bar($current-$day+21600000)];
    $native=ChartStore::read($config,$daily,false,static fn()=>$shifted,$fail);
    $check($native['historical_only'] && $native['stale'] && array_column($native['candles'],0)===array_column($shifted,0),
        'Daily exchange bars outside UTC slots keep their real timestamps');
    $check(!ChartStore::read($config,['part'=>'preview']+$daily,false,$fail,$fail)['candles'],
        'Offset bars never populate aligned cache slots');
    $older=[$bar($current-17*$day),$bar($current-9*$day)];
    $sparse=ChartStore::read($config,$daily,false,$fail,static fn()=>['period'=>'1d','exchange'=>'bitso',
        'symbol'=>'ATOM/USD','candles'=>$older,'algorithm'=>'secret']);
    $check($sparse['historical_only'] && $sparse['stale'] && count($sparse['candles'])===2 && !isset($sparse['algorithm']),
        'Sparse server history remains visible and contains no owner data');
    $mismatch=ChartStore::read($config,$daily,false,$fail,static fn()=>['period'=>'1d','symbol'=>'OTHER/USD','candles'=>$older]);
    $check(!$mismatch['candles'] && $mismatch['empty_reason']['server']==='scope changed','Never display mismatched fallback');
    $denied=ChartStore::read($config,$daily,false,static fn()=>[],static fn()=>throw new \Trademinator\Client\M4\ServerRequestFailed(403));
    $check(!$denied['candles'] && $denied['empty_reason']===['exchange'=>'empty','server'=>'HTTP 403'],
        'Empty results distinguish server rejection without exposing response bodies');
    $invalid=ChartStore::read($config,$daily,false,static fn()=>[$bar($current-$day+1),$bar($current+2*$day)],$fail);
    $check(!$invalid['candles'],'Reject sub-second noise and future timestamps');
    $monthArgs=['period'=>'1M','count'=>3,'before'=>strtotime('2024-04-01 UTC')*1000]+$args;
    $months=ChartStore::read($config,$monthArgs,false,static function($ex,$sym,$period,$from)use($bar) {
        return [$bar($from),$bar(strtotime('2024-02-01 UTC')*1000),$bar(strtotime('2024-03-01 UTC')*1000)];
    },$fail);
    $check(!$months['incomplete'] && $months['candles'][0][0]===strtotime('2024-01-01 UTC')*1000,
        'Historical windows respect UTC calendar periods including leap February');
    file_put_contents($file,'broken chart cache');
    $page=ChartStore::read($config,$args,false,$exchange,$server);
    $check(count(glob($file.'.damaged-*'))===1 && !$page['incomplete'] && count($page['candles'])===4,
        'A corrupt chart cache is isolated and rebuilt from public data');

    $prefs=static fn($key,$value=null,$owner=false)=>ChartStore::preferences($root,compact('key','value'),$owner)['value'];
    $prefs('default','{"bars":90}');
    $prefs('m.abc','{"bars":60}');
    $check($prefs('m.abc')==='{"bars":60}' && $prefs('m.def')==='{"bars":90}' && $prefs('m.abc',null,true)===null,
        'Market overrides inherit defaults with distinct owner and user scopes');
    $prefs('default','{"bars":120}');
    $check($prefs('m.abc')==='{"bars":120}','Apply to all clears earlier market overrides');

    $db=new PDO('sqlite:'.$file);
    $db->beginTransaction();
    $add=$db->prepare('INSERT INTO bars VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    for ($n=1;$n<=4400;++$n) {
        $add->execute(['fixture','OLD/USD','1d',$n,str_repeat('1',850),'1','1','1','0',1,1]);
    }
    $db->commit();
    ChartStore::read($config,$args,false,$fail,$fail);
    $check($db->query("SELECT count(*) FROM bars WHERE exchange='kraken'")->fetchColumn()==4
        && $db->query("SELECT count(*) FROM bars WHERE exchange='fixture'")->fetchColumn()<4400,
        'LRU eviction retains the recently displayed market at the configured cache ceiling');
    echo json_encode(['suite'=>'gplus-charts','checks'=>$checks,'status'=>'passed','network_requests'=>0]).PHP_EOL;
} finally {
    unset($db,$add);
    foreach (glob($root.'/*') as $path) { if (is_file($path)) { unlink($path); } }
    rmdir($root);
}
