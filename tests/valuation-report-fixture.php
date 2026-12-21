<?php
declare(strict_types=1);

/** Full report/FX regression fixture shared with the archival contract test. */
function valuationReportChecks(string $dir,int $at,int $now):void
{
    \Trademinator\Client\M1\Backup::ensureDirectory($dir.'/paper');
    \Trademinator\Client\M1\Backup::ensureDirectory($dir.'/live');
    $financial=new \Trademinator\Client\M1\Database($dir.'/client.sqlite');
    $ledger=new \Trademinator\Client\M1\Ledger($financial);
    $liveId=$ledger->createAccount('fixture','Valuation parity',null,['USD'=>'1000','BTC'=>'1']);
    $market=$ledger->registerMarket($liveId,'BTC/USD','BTC','USD');
    $ledger->reconcileAccount($liveId,['USD'=>'1000','BTC'=>'1']);
    $ledger->recordOrder(['account_id'=>$liveId,'market_id'=>$market,'exchange_order_id'=>'still-open','side'=>'SELL',
        'quantity'=>'0.1','filled_quantity'=>'0','remaining_quantity'=>'0.1','price'=>'120','status'=>'open','occurred_at'=>'2024-01-01T00:00:00Z']);
    $financialBefore=$ledger->accountSnapshot($liveId,true);
    $paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $paper->exec('CREATE TABLE runs(id TEXT PRIMARY KEY,simulation_uuid TEXT,config TEXT,state TEXT)');
    $config=['execution_exchange'=>'fixture','markets'=>['ETH/USD'=>['tick_size'=>'0.01']]];
    $state=['orders'=>[],'time_ms'=>$at+3*86400000,'fills'=>[],'lots'=>[],'decisions'=>[]];
    foreach([10,40] as $i=>$sample) {
        $id='sell-'.$i;$ms=$at+$sample*900000;
        $state['orders'][$id]=['id'=>$id,'symbol'=>'ETH/USD','status'=>'filled','quantity'=>'1','remaining'=>'0',
            'filled'=>'1','price'=>'120','side'=>'sell','created_at_ms'=>$ms-1000,'accept_at_ms'=>$ms-1000,'closed_at_ms'=>$ms,'role'=>'main'];
        $state['fills'][]=['order_id'=>$id,'side'=>'sell','time_ms'=>$ms,'price'=>'120','quantity'=>'1','fee'=>['amount'=>'1','currency'=>'USD'],
            'allocations'=>[['lot_id'=>'opening-'.$i,'quantity'=>'1','cost'=>'100']],'realized_profit'=>'19'];
    }
    $paper->prepare('INSERT INTO runs VALUES(?,?,?,?)')->execute(['one','sample',json_encode($config),json_encode($state)]);
    $p=['mode'=>'paper','id'=>'one','exchange'=>'fixture','simulation'=>'sample','markets'=>[],
        'wallet'=>[['currency'=>'USD','total'=>'1000','free'=>'1000','used'=>'0'],['currency'=>'ETH','total'=>'1','free'=>'1','used'=>'0']]];
    $l=['mode'=>'live','id'=>$liveId,'exchange'=>'fixture','markets'=>[],
        'wallet'=>[['currency'=>'USD','total'=>'1000','free'=>'1000','used'=>'0'],['currency'=>'BTC','total'=>'1','free'=>'1','used'=>'0']]];
    for($i=0;$i<160;++$i) {
        $ms=$at+$i*900000;
        if ($i>=127) { $p['wallet'][0]['free']='900';$p['wallet'][0]['used']='100'; }
        if ($i>=128) { $l['wallet'][0]['free']='800';$l['wallet'][0]['used']='200'; }
        $fx=['symbol'=>'USD/CAD','current'=>(string)(1.25+($i%5)/100),'period_ms'=>86400000,'at'=>$ms];
        $p['markets']=[['symbol'=>'ETH/USD','current'=>(string)(100+$i%17),'period_ms'=>86400000,'at'=>$ms],$fx];
        $l['markets']=[['symbol'=>'BTC/USD','current'=>(string)(150+$i%19),'period_ms'=>86400000,'at'=>$ms],$fx];
        if ($i===30) { $p['markets']=[$fx]; }
        \Trademinator\Client\M6\Performance::observe($dir,['time'=>$ms,'accounts'=>[$p,$l]]);
    }
    $store=raw($dir.'/valuations.sqlite');
    $scope=json_encode(['paper','one','sample']);$liveScope=json_encode(['live',$liveId,'']);
    $original=history($store,$scope);$originalLive=history($store,$liveScope);$current=table($store,'current');
    $queries=[
        ['mode'=>'paper','account'=>'one','simulation'=>'sample','currency'=>'USD','timezone'=>'UTC','from'=>'2024-01-01','to'=>'2024-01-03'],
        ['mode'=>'paper','account'=>'one','simulation'=>'sample','currency'=>'CAD','timezone'=>'UTC','from'=>'2024-01-01','to'=>'2024-01-03',
            'compareFrom'=>'2024-01-01','compareTo'=>'2024-01-01'],
        ['mode'=>'paper','account'=>'one','simulation'=>'sample','currency'=>'CAD','timezone'=>'America/Toronto','from'=>'2023-12-31','to'=>'2024-01-02'],
        ['mode'=>'live','account'=>$liveId,'currency'=>'CAD','timezone'=>'UTC','from'=>'2024-01-01','to'=>'2024-01-03'],
    ];
    $reports=[];
    foreach($queries as $args) { $reports[]=\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$args,false); }
    check($reports[0]['period']['summary']['count']===2 && (float)$reports[0]['period']['summary']['profit']>0,
        'report parity fixture includes matched profitable sales');
    check($reports[1]['period']['summary']['incomplete']===0
        && $reports[1]['period']['summary']['profit']!==$reports[0]['period']['summary']['profit'],
        'CAD report uses genuine historical conversion rates for sales');
    check($reports[3]['period']['summary']['twr']!==null,'live parity fixture exercises a computed return, not only unavailable metrics');
    check(in_array('incomplete_valuation',$reports[0]['warnings'],true),
        'fixture retains explicit missing-price evidence in report warnings');
    $partial=\Trademinator\Client\M6\Performance::compact($dir,$now);
    check($partial['archived']===\Trademinator\Client\M6\ValuationArchive::BATCH,'first integration pass leaves a mixed active/archive history');
    foreach($queries as $i=>$args) {
        check(\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$args,false)===$reports[$i],
            'mixed-store report preserves exact balances, fees, returns, FX and warnings for scope '.$i);
    }
    drain($store,$now);
    foreach($queries as $i=>$args) {
        check(\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$args,false)===$reports[$i],
            'fully archived report preserves exact period/comparison results for scope '.$i);
    }
    check(history($store,$scope)===$original && history($store,$liveScope)===$originalLive && table($store,'current')===$current,
        'all scopes retain exact wallet-change flags, historical price timestamps and raw payloads');
    check($ledger->accountSnapshot($liveId,true)===$financialBefore,'archival never changes financial balances, lots, open orders or readiness evidence');
    $selected=\Trademinator\Client\M6\ValuationArchive::latest($store,$scope,$at,$at+10*900000);
    check($selected===$original[10],'sales conversion still selects the original archived historical-price observation');
    // Stale-rate and missing-rate decisions must remain identical too.
    $staleArgs=['mode'=>'paper','account'=>'one','simulation'=>'sample','currency'=>'MXN','timezone'=>'UTC','from'=>'2024-01-01','to'=>'2024-01-03'];
    $missing=\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$staleArgs,false);
    check($missing['period']['summary']['incomplete']===2 && in_array('missing_fx',$missing['warnings'],true),
        'archives do not invent missing currency conversions');
    $record=$store->prepare('SELECT ms,payload FROM valuation_archives WHERE scope=? AND ms=?');$record->execute([$scope,$at+10*900000]);$blob=$record->fetch();
    $store->prepare("UPDATE valuation_archives SET payload=X'00' WHERE scope=? AND ms=?")->execute([$scope,$blob['ms']]);
    rejects(fn()=>\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$queries[1],false),
        'report fails explicitly when requested historical pricing evidence is damaged');
    check(\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$queries[3],false)===$reports[3],
        'damage in another scope cannot change a live account report');
    $q=$store->prepare('UPDATE valuation_archives SET payload=? WHERE scope=? AND ms=?');$q->bindValue(1,$blob['payload'],PDO::PARAM_LOB);
    $q->bindValue(2,$scope);$q->bindValue(3,$blob['ms'],PDO::PARAM_INT);$q->execute();
    check(\Trademinator\Client\M6\Performance::report($financial->pdo(),$dir,$queries[1],false)===$reports[1],
        'restoring the original archive payload restores the exact report');
}
