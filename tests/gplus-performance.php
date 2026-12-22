<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M6\Performance as P;
use Trademinator\Client\M6\ValuationArchive as V;

$checks=0;
function perfAssert(bool $condition,string $label):void
{
    global $checks;
    if (!$condition) { throw new RuntimeException($label); }
    ++$checks;
    echo "PASS $label\n";
}
$dir=sys_get_temp_dir().'/tm-valuation-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
mkdir($dir.'/paper',0700);
mkdir($dir.'/live',0700);
try {
    $at=1704067200000;
    $wallet=['USDC'=>['total'=>'100','used'=>'40','free'=>'60']];
    $markets=['USDC/USD'=>['0.97',$at,5000]];
    $v=P::value(compact('wallet','markets'),'USD',$at);
    perfAssert((float)$v['total']===97. && (float)$v['reserved']===38.8,'Quoted stablecoin and reserved units counted once');
    perfAssert(P::value(compact('wallet','markets'),'USD',$at+6000)['total']===null,'Stale valuation remains unavailable');
    perfAssert((float)P::liquidation('2',[['100','1'],['98','1']],'0.01',false)===196.02,'Depth-weighted proceeds less fees');
    perfAssert(P::liquidation('3',[['100','1'],['98','1']],'0.01',false)===null,'No extrapolation past available depth');
    $r=P::returns([0=>'100',86400000=>'150',2*86400000=>'135'],[86400000=>'50']);
    perfAssert(abs($r['twr']+10)<1e-8 && abs($r['drawdown']-10)<1e-8 && (float)$r['gain']===-15.,
        'Contributions are excluded from growth and drawdown');
    perfAssert(abs(P::returns([0=>'100',365*86400000=>'110'],[])['xirr']-10)<1e-8,'Annualized return uses dated cash flows');
    $a=['mode'=>'paper','id'=>'one','exchange'=>'kraken','simulation'=>'sample','markets'=>[],
        'wallet'=>[['currency'=>'USD','total'=>'100','free'=>'100','used'=>'0']]];
    foreach ([$at,$at+60_000,$at+120_000,$at+900_000] as $time) {
        if ($time===$at+120_000) { $a['wallet'][0]['total']=$a['wallet'][0]['free']='110'; }
        P::observe($dir,['accounts'=>[$a],'time'=>$time]);
    }
    $snap=new PDO('sqlite:'.$dir.'/valuations.sqlite');
    perfAssert((int)$snap->query('SELECT count(*) FROM valuations WHERE event=1')->fetchColumn()===2,
        'Retain the evidence before and after a wallet change');
    P::compact($dir,$at+400*86400000);
    $scope=json_encode(['paper','one','sample']);
    $history=iterator_to_array(V::range($snap,$scope,0,PHP_INT_MAX));
    perfAssert(count(array_filter($history,fn($row)=>$row['event']===1))===2,
        'Lossless archival retains both wallet-change event snapshots');
    $paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $paper->exec('CREATE TABLE runs(id TEXT PRIMARY KEY,simulation_uuid TEXT,config TEXT,state TEXT)');
    $config=['execution_exchange'=>'kraken','markets'=>['ETH/USD'=>['tick_size'=>'0.01']]];
    $state=['orders'=>[],'time_ms'=>$at+86400000,'fills'=>[],'lots'=>[],'decisions'=>[]];
    foreach ([['1000','50'],['100','10']] as $i=>[$cost,$gain]) {
        $id='s'.$i;
        $state['orders'][$id]=['id'=>$id,'symbol'=>'ETH/USD','status'=>'filled','quantity'=>'1','remaining'=>'0',
            'filled'=>'1','price'=>(string)((int)$cost+(int)$gain),'side'=>'sell','created_at_ms'=>$at,'accept_at_ms'=>$at,
            'closed_at_ms'=>$at+1000,'role'=>'main'];
        $state['fills'][]=['order_id'=>$id,'side'=>'sell','time_ms'=>$at+1000,'price'=>$state['orders'][$id]['price'],'quantity'=>'1',
            'fee'=>['amount'=>'0','currency'=>'USD'],'allocations'=>[['lot_id'=>'opening-'.$i,'quantity'=>'1','cost'=>$cost]],
            'realized_profit'=>$gain];
    }
    $paper->prepare('INSERT INTO runs VALUES(?,?,?,?)')->execute(['one','sample',json_encode($config),json_encode($state)]);
    $args=['mode'=>'paper','account'=>'one','simulation'=>'sample','from'=>'2024-01-01','to'=>'2024-01-01','timezone'=>'UTC'];
    $db=new PDO('sqlite::memory:');
    $r=P::report($db,$dir,$args,false)['period']['summary'];
    perfAssert($r['count']===2 && (float)$r['profit']===60. && abs($r['weighted']-60/11)<1e-8 && $r['mean']===7.5,
        'Total matched cost weights confirmed sales independently of mean return');
    perfAssert((float)$r['balance']===110.,'Report reads the isolated simulation valuation');
    $original=$state;
    $state['fills'][0]['fee']['amount']='2';$state['fills'][0]['realized_profit']='-50';
    $state['fills'][1]['fee']['amount']='-1';$state['fills'][1]['realized_profit']='-10';
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'one']);
    $costs=P::report($db,$dir,$args,false)['period']['summary'];
    perfAssert(bccomp($costs['fees'],'1',24)===0 && bccomp($costs['tradingFeeCharges'],'2',24)===0 && bccomp($costs['tradingRebates'],'1',24)===0
        && bccomp($costs['profit'],'-60',24)===0 && abs($costs['feeShare']-100/1160)<1e-10,
        'Negative profit does not distort net fees divided by matching traded notional');
    perfAssert($costs['feeShareBasis']==='net_trading_fees_over_traded_notional','Metric definition accompanies feeShare');
    $state=$original;$paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'one']);
    $args['timezone']='America/Toronto';
    perfAssert(P::report($db,$dir,$args,false)['period']['summary']['count']===0,'Report boundaries use the selected timezone');
    $args['timezone']='UTC';$args['currency']='CAD';
    $r=P::report($db,$dir,$args,false);
    perfAssert($r['period']['summary']['incomplete']===2 && $r['period']['native'][0]['key']==='USD',
        'Missing historical FX excludes conversion and keeps the original currency');
    $args['model']='private';
    try { P::report($db,$dir,$args,false);throw new RuntimeException('Expected rejection'); }
    catch (InvalidArgumentException) { perfAssert(true,'Regular users cannot probe proprietary model IDs'); }
    $roll=['mode'=>'paper','id'=>'one','exchange'=>'kraken','simulation'=>'sample','wallet'=>[
        ['currency'=>'ETH','total'=>'1','free'=>'1','used'=>'0']], 'markets'=>[]];
    $prices=['5','6','8','11','7','4','10','6','8','5','6','9'];
    $next=$at+86400000;
    foreach ($prices as $index=>$price) {
        $ms=$next+$index*900000;
        $roll['markets']=[['symbol'=>'ETH/USD','current'=>$price,'period'=>'4h','at'=>$ms]];
        P::observe($dir,['accounts'=>[$roll],'time'=>$ms]);
    }
    P::compact($dir,$at+400*86400000);
    $rows=array_column(iterator_to_array(V::range($snap,$scope,$next,PHP_INT_MAX)),'usd');
    perfAssert(array_map('intval',$rows)===array_map('intval',$prices),'Lossless archival preserves every price sample, including daily extrema');
    $roll['markets']=[];
    P::observe($dir,['accounts'=>[$roll],'time'=>$next+12*900000]);
    $roll['markets']=[['symbol'=>'ETH/USD','current'=>'11','period'=>'4h','at'=>$next+13*900000]];
    P::observe($dir,['accounts'=>[$roll],'time'=>$next+13*900000]);
    $day=['timezone'=>'UTC','mode'=>'paper','account'=>'one','from'=>'2024-01-02','to'=>'2024-01-02'];
    $gap=P::report($db,$dir,$day,false);
    perfAssert($gap['period']['summary']['twr']===null && in_array('incomplete_returns',$gap['warnings'],true),
        'Missing observation does not silently bridge a performance gap');
    $live=new \Trademinator\Client\M1\Database($dir.'/client.sqlite');
    $ledger=new \Trademinator\Client\M1\Ledger($live);
    $id=$ledger->createAccount('bitso','performance',null,['ETH'=>'2']);
    $ledger->registerMarket($id,'ETH/USD','ETH','USD',null,['opening_lots'=>[['quantity'=>'2','unit_cost'=>'75']]]);
    $now=(int)(microtime(true)*1000);
    $depth=['market'=>['account_id'=>$id,'exchange'=>'bitso','symbol'=>'ETH/USD'],
        'at'=>$now,'valid_until'=>$now+30000,'bids'=>[['100','1'],['98','1']],
        'rules'=>['highest_fee'=>'0.01','fee_asset'=>'quote','tick_size'=>'0.01','test_secret'=>'unrelated']];
    $scope=['mode'=>'live','account'=>$id,'from'=>gmdate('Y-m-d'),'to'=>gmdate('Y-m-d',time()+86400),'timezone'=>'UTC'];
    $view=static fn()=>P::report($live->pdo(),$dir,$scope,false)['period']['inventory'][0];
    perfAssert($view()['liquidation']===null,'Missing live depth cannot be priced');
    P::recordDepth($dir,$depth);
    $liveRow=$view();
    perfAssert((float)$liveRow['liquidation']===196.02 && (float)$liveRow['netGain']===46.02,
        'Live projection uses bounded bid depth and the captured fee ceiling');
    $file=glob($dir.'/live/depth-*.json')[0];
    perfAssert(!str_contains(file_get_contents($file),'unrelated'),'No raw decision data in the live valuation cache');
    $expired=json_decode(file_get_contents($file),true);
    $expired['until']=$now-1;
    file_put_contents($file,json_encode($expired));
    perfAssert($view()['liquidation']===null,'Expired live depth cannot produce a liquidation estimate');
    echo json_encode(['suite'=>'gplus-performance','checks'=>$checks,'status'=>'passed'])."\n";
} finally {
    unset($paper,$snap,$live,$ledger,$view);
    foreach ([$dir.'/paper',$dir.'/live',$dir] as $folder) {
        foreach (glob($folder.'/*') as $file) { unlink($file); }
        rmdir($folder);
    }
}
