<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger,HardPoints};
use Trademinator\Client\M6\OrderHistory;
use Trademinator\Client\M5\StrategyProvider;

function historyCheck(bool $ok,string $label):void
{
    if (!$ok) { throw new RuntimeException($label); }
    echo 'PASS '.$label.PHP_EOL;
}

$dir=sys_get_temp_dir().'/order-history-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
try {
    $database=new Database($dir.'/client.sqlite');
    $db=$database->pdo();
    $ledger=new Ledger($database);
    $account=$ledger->createAccount('kraken','Orders',null,['USD'=>'500']);
    $other=$ledger->createAccount('kraken','Other');
    $market=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $trade=['id'=>'x1','amount'=>'1','price'=>'100','timestamp'=>1620012345000,'cost'=>'100',
        'fees'=>[['currency'=>'USD','cost'=>'0.8']]];
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'first','side'=>'BUY',
        'quantity'=>'1','price'=>'100','filled_quantity'=>'1','fee_currency'=>'USD','fee_amount'=>'0.8',
        'metadata'=>['m3'=>['submission'=>'confirmed','fills'=>['x1'=>$trade],'private'=>'hidden-detail']]]);
    $args=['mode'=>'live','account'=>$account,'symbol'=>'ETH/USD'];
    $page=OrderHistory::page($db,$dir,$args,false);
    $fill=$page['orders'][0]['fills'][0];
    historyCheck(!$page['more'] && $fill['fees'][0]['amount']==='0.8'
        && bccomp($fill['unit_cost'],'100.8',24)===0,'Live fill retains the fee-inclusive acquisition price');
    historyCheck(!str_contains(json_encode($page),'hidden-detail'),'Raw exchange metadata never leaves the daemon');
    $ranged=OrderHistory::page($db,$dir,['from'=>'1620012345000','to'=>'1620012345001']+$args,false);
    historyCheck(count($ranged['orders'])===1,'Public live history date filter includes fills on the lower boundary');
    historyCheck(count(OrderHistory::page($db,$dir,['view'=>'list','from'=>'1620012345000','to'=>'1620012345001']+$args,false)['orders'])===1,
        'Lazy live list includes fills in range without loading full evidence');
    historyCheck(!OrderHistory::page($db,$dir,['from'=>'1620012344999','to'=>'1620012345000']+$args,false)['orders'],
        'Public live history date filter excludes fills on the upper boundary');

    historyCheck(!OrderHistory::page($db,$dir,['account'=>$other]+$args,true)['orders'],'Account scope cannot cross wallets');
    // Inject a closed, synthetic pre-placement snapshot. No exchange transport exists in this fixture.
    mkdir($dir.'/live',0700);
    $strategy=(new ReflectionClass(StrategyProvider::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($strategy,'period'))->setValue($strategy,'4h');
    $capture=new ReflectionProperty($strategy,'captured');
    $evidence=['book'=>['observed_at_ms'=>100000,'bids'=>[['101','1'],['100','2']],'asks'=>[['103','1']]]];
    $input=['evidence'=>$evidence,'signal'=>['action'=>'buy','evidence'=>['detail'=>['market'=>['signal'=>[
        'confidence'=>0.81,'model_id'=>'protected-parameters']]]]]];
    $capture->setValue($strategy,['inputs'=>$input]);
    $scope=['account_id'=>$account,'id'=>$market,'symbol'=>'ETH/USD'];
    $placed=['id'=>'first','side'=>'buy','price'=>'100','remaining'=>'1','eta'=>104000];
    OrderHistory::observeLive($db,$dir,$scope,[$placed],$strategy);
    $position=OrderHistory::liveQueue($dir,$account,'ETH/USD','first');
    historyCheck($position['type']==='estimated' && bccomp($position['ahead'],'3',24)===0 &&
        $position['original_eta']===104000,'Live queue uses pre-placement evidence independently of exchange execution');
    historyCheck(!OrderHistory::liveQueue($dir,$other,'ETH/USD','first') &&
        !str_contains(json_encode(OrderHistory::page($db,$dir,$args,false)),'protected-parameters'),
        'Live queue and protected indicators stay account and owner scoped');
    historyCheck(OrderHistory::page($db,$dir,$args,true)['orders'][0]['decision']['model_id']==='protected-parameters',
        'Owner may inspect the original live model');
    $points=new HardPoints($database,$dir);
    $points->createT0($account,true);
    // A separate M1-only account can promote T1. M3 accounts require full H1 verification.
    $account=$other;
    $market=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $points->createT0($account,true);
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'first','side'=>'BUY',
        'quantity'=>'1','price'=>'100','filled_quantity'=>'0','status'=>'cancelled']);
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $ledger->createCheckpoint($market);
    $candidate=$points->proposeT1($account);
    $points->promoteT1($account,$candidate['token']);
    $args['account']=$account;
    $after=$ledger->accountSnapshot($account);
    $page=OrderHistory::page($db,$dir,$args,false);
    historyCheck(count($page['orders'])===1 && $page['orders'][0]['id']==='first'
        && isset($page['orders'][0]['archive']),'Hard-point order history survives ledger rebase');
    historyCheck($ledger->accountSnapshot($account)===$after,'Archive access cannot restore historical balances');
    historyCheck(OrderHistory::page($db,$dir,['view'=>'list']+$args,false)['orders'][0]['id']==='first',
        'Lazy list includes verified hard-point history');
    $archiveReader=iterator_to_array(OrderHistory::archives($dir,$account));
    $archived=$archiveReader[array_key_first($archiveReader)]->query("SELECT * FROM orders WHERE exchange_order_id='first'")->fetch(PDO::FETCH_ASSOC);
    $oldAt=\Trademinator\Client\M3\Numbers::ms($archived['occurred_at']);
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'older-active','side'=>'BUY',
        'quantity'=>'1','price'=>'100','filled_quantity'=>'0','status'=>'cancelled','occurred_at'=>\Trademinator\Client\M3\Numbers::iso($oldAt-1000)]);
    historyCheck(array_column(OrderHistory::page($db,$dir,['view'=>'list']+$args,false)['orders'],'id')===['first','older-active'],
        'Lazy list merges current and archived orders in global newest-first order');
    $db->prepare("DELETE FROM orders WHERE account_id=? AND exchange_order_id='older-active'")->execute([$account]);
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'first','side'=>'BUY',
        'quantity'=>'1','price'=>'100','filled_quantity'=>'0','status'=>'cancelled',
        'occurred_at'=>\Trademinator\Client\M3\Numbers::iso($oldAt+172800000)]);
    historyCheck(iterator_to_array(OrderHistory::stream($db,$dir,['_range'=>[$oldAt,$oldAt+1]]+$args,false),false)===[],
        'range filtering never resurrects an archive version superseded outside the selected dates');
    historyCheck(OrderHistory::page($db,$dir,['view'=>'list','from'=>(string)$oldAt,'to'=>(string)($oldAt+1)]+$args,false)['orders']===[],
        'Lazy date filtering never resurrects superseded archive orders');
    $db->prepare('DELETE FROM orders WHERE account_id=?')->execute([$account]);unset($archiveReader);
    $session=new \Trademinator\Client\M6\ArchiveSession();
    $readers=iterator_to_array(OrderHistory::archives($dir,$account,$session));
    $active=\Trademinator\Client\M1\Backup::readJson($dir.'/hard-points/'.$account.'/active.json');
    $archiveFile=$dir.'/hard-points/'.$account.'/'.$active['id'].'/archive.sqlite';
    $original=file_get_contents($archiveFile);
    file_put_contents($archiveFile,'damaged');
    try {
        $again=iterator_to_array(OrderHistory::archives($dir,$account,$session));
        historyCheck($readers[array_key_first($readers)]===$again[array_key_first($again)]
            && (int)$again[array_key_first($again)]->query('SELECT COUNT(*) FROM orders')->fetchColumn()>0,
            'one report reuses an immutable verified copy instead of rereading mutable source bytes');
        $rejected=false;
        try { iterator_to_array(OrderHistory::archives($dir,$account,new \Trademinator\Client\M6\ArchiveSession())); }
        catch (RuntimeException) { $rejected=true; }
        historyCheck($rejected,'a new report re-verifies source archives and rejects damage');
    } finally { file_put_contents($archiveFile,$original);unset($readers,$again,$session); }
    mkdir($dir.'/paper',0700);
    $paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $paper->exec('CREATE TABLE runs(id TEXT,config TEXT,state TEXT,simulation_uuid TEXT)');
    $config=['execution_exchange'=>'kraken','markets'=>['ETH/USD'=>['tick_size'=>'0.01']]];
    $state=['time_ms'=>6000000,'books'=>['ETH/USD'=>['time_ms'=>6000000,'bids'=>[['101','1'],['100','4']],'asks'=>[['103','1']]]],
        'orders'=>[],'decisions'=>[],'lots'=>[],'fills'=>[]];
    for ($i=1;$i<=21;$i++) {
        $id='order-'.$i;
        $state['orders'][$id]=['id'=>$id,'symbol'=>'ETH/USD','side'=>'buy','role'=>'main','price'=>'100',
            'quantity'=>'1','filled'=>'0','remaining'=>'1','status'=>'cancelled','created_at_ms'=>1000*$i,
            'accept_at_ms'=>1000*$i+40,'closed_at_ms'=>1000*$i+100,'reserve_unit'=>'100','queue'=>'2'];
    }
    $state['orders']['order-21']['status']='open';
    $state['orders']['order-21']['closed_at_ms']=null;
    $state['decisions'][]=['time_ms'=>21000,'action'=>'buy','orders'=>['order-21'],'reason'=>'submitted',
        'intelligence'=>['signal'=>['confidence'=>0.9,'model_id'=>'owner-algorithm']]];
    $state['orders']['order-19']=array_replace($state['orders']['order-19'],[
        'side'=>'sell','status'=>'filled','filled'=>'1','remaining'=>'0','price'=>'117']);
    $state['fills'][]=['order_id'=>'order-19','side'=>'sell','time_ms'=>19050,'quantity'=>'1','price'=>'117',
        'fee'=>['currency'=>'USD','amount'=>'1'],'allocations'=>[
            ['lot_id'=>'newer','quantity'=>'0.4','cost'=>'40'],['lot_id'=>'older','quantity'=>'0.6','cost'=>'70']],
        'realized_profit'=>'6'];
    $paper->prepare('INSERT INTO runs VALUES(?,?,?,?)')->execute(['run',json_encode($config),json_encode($state),'run-id']);
    OrderHistory::recordOrigins($dir,'run-id',['order-21'=>['original_eta'=>6010000,'original_ahead'=>'6']]);
    OrderHistory::recordOrigins($dir,'run-id',['order-21'=>['original_eta'=>6020000,'original_ahead'=>'4']]);
    $args=['mode'=>'paper','account'=>'run','simulation'=>'run-id','symbol'=>''];
    $page=OrderHistory::page($db,$dir,$args,false);
    $q=$page['orders'][0]['queue'];
    $sale=$page['orders'][2]['fills'][0];
    historyCheck(bccomp($sale['cost'],'110',24)===0 && $sale['profit']==='6' &&
        $sale['matches'][0]['lot_id']==='newer' &&
        bccomp(bcadd($sale['matches'][0]['profit'],$sale['matches'][1]['profit'],24),'6',24)===0,
        'Unequal LIFO lots reconcile exactly to the net sale without double-counting fees');
    historyCheck($q['original_eta']===6010000 && $q['original_ahead']==='6','Initial queue evidence survives subsequent estimates');
    historyCheck($q['type']==='simulated' && $q['better_levels']===1 && bccomp($q['ahead'],'3',24)===0,
        'Queue calculation uses simulated residual same-price volume and strictly better prices');
    historyCheck(!str_contains(json_encode($page),'owner-algorithm')
        && $page['orders'][0]['decision']['confidence']===0.9,'Regular history preserves confidence and hides the model');
    historyCheck($page['more'] && count($page['orders'])===20 &&
        OrderHistory::page($db,$dir,['page'=>1]+$args,false)['orders'][0]['id']==='order-1','Order pages are deterministic and newest first');
    historyCheck(OrderHistory::page($db,$dir,['order'=>'order-21']+$args,true)['orders'][0]['decision']['model_id']==='owner-algorithm',
        'Owner can inspect historical order intelligence');
    historyCheck(OrderHistory::page($db,$dir,['simulation'=>'new-id']+$args,true)['orders']===[],'Simulation identity checked');
    historyCheck(array_column(OrderHistory::page($db,$dir,['from'=>'19050','to'=>'19051']+$args,false)['orders'],'id')===['order-19'],
        'Public paper range includes fills from earlier orders');
    historyCheck(!OrderHistory::page($db,$dir,['from'=>'19049','to'=>'19050']+$args,false)['orders'],
        'Public paper range is exclusive at the end');
    foreach ([['from'=>'oops'],['from'=>19050],['from'=>'20000','to'=>'10000'],['from'=>'0','to'=>'0'],['to'=>'8640000000000001']] as $bad) {
        $rejected=false;try {OrderHistory::page($db,$dir,$bad+$args,false);}catch (RuntimeException $e){$rejected=$e->getMessage()==='invalid_arguments';}
        historyCheck($rejected,'Malformed or reversed public date bounds are rejected');
    }
    $paper->prepare('INSERT INTO runs VALUES(?,?,?,?)')->execute(['other-run',json_encode($config),json_encode($state),'other-simulation']);
    $separate=OrderHistory::page($db,$dir,['account'=>'other-run','simulation'=>'other-simulation','from'=>'19050','to'=>'19051']+$args,false);
    historyCheck(count($separate['orders'])===1 && $separate['orders'][0]['account']==='other-run'
        && $separate['orders'][0]['simulation']==='other-simulation','Repeated order IDs retain their own simulation identity');
    historyCheck(!OrderHistory::page($db,$dir,['account'=>'other-run','simulation'=>'run-id','from'=>'19050','to'=>'19051']+$args,false)['orders'],
        'Date filters never weaken simulation scope checks');

    historyCheck(OrderHistory::queue(['side'=>'buy','price'=>'50','remaining'=>'1'],$state['books']['ETH/USD'])['type']==='unavailable',
        'Truncated depth cannot establish queue position');
    $matchArgs=['symbol'=>'ETH/USD']+$args;
    $matches=OrderHistory::recentSales($db,$dir,$matchArgs,false)['sales'];
    historyCheck(count($matches)===1 && $matches[0]['id']==='order-19'
        && bccomp($matches[0]['cost'],'110',24)===0 && bccomp($matches[0]['profit'],'6',24)===0,
        'Dedicated sales read preserves recorded costs and profits');
    historyCheck($matches[0]['matches'][0]['price']==='117',
        'Matched-sales price is the SELL execution price, not acquisition price');
    historyCheck(OrderHistory::recentSales($db,$dir,['simulation'=>'different']+$matchArgs,false)['sales']===[]
        && OrderHistory::recentSales($db,$dir,['account'=>'missing']+$matchArgs,false)['sales']===[]
        && OrderHistory::recentSales($db,$dir,['symbol'=>'BTC/USD']+$matchArgs,false)['sales']===[],
        'Dedicated sales read isolates simulation, account and market');
    $state['fills'][0]['allocations']=[];
    for ($i=0;$i<100;$i++) $state['fills'][0]['allocations'][]=[
        'lot_id'=>'lot-'.str_pad((string)$i,40,'0',STR_PAD_LEFT),'quantity'=>'0.01','cost'=>'1'];
    $stored=json_encode($state);
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([$stored,'run']);
    $matches=OrderHistory::recentSales($db,$dir,$matchArgs,false);
    historyCheck(strlen(json_encode($matches))>16000 && count($matches['sales'][0]['matches'])===100,
        'Sales exceeding the dashboard per-market budget remain available separately');
    historyCheck($paper->query("SELECT state FROM runs WHERE id='run'")->fetchColumn()===$stored,
        'Dedicated sales read leaves stored paper history unchanged');
    for ($i=0;$i<6;$i++) {
        $id='later-'.$i;
        $state['orders'][$id]=array_replace($state['orders']['order-19'],['id'=>$id,'created_at_ms'=>30000+$i]);
        $state['fills'][]=array_replace($state['fills'][0],['order_id'=>$id,'time_ms'=>40000+$i]);
    }
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'run']);
    $matches=OrderHistory::recentSales($db,$dir,$matchArgs,false)['sales'];
    historyCheck(count($matches)===5 && array_column($matches,'id')===['later-1','later-2','later-3','later-4','later-5'],
        'Dedicated sales read returns the five most recently executed matched sales');

    // Build an indexed lossless archive of the fixture, preserving sparse fill IDs.
    $beforePages=[OrderHistory::page($db,$dir,$args,false),OrderHistory::page($db,$dir,['page'=>1]+$args,false)];
    $beforeSales=OrderHistory::recentSales($db,$dir,$matchArgs,false);
    \Trademinator\Client\M4\Archive::install($paper);
    $originalOrders=$state['orders'];$positions=array_flip(array_keys($state['orders']));
    $state['_history']=['order_positions'=>$positions,'removed'=>array_fill_keys(['orders','fills','decisions','gaps','lots'],0)];
    $save=$paper->prepare('INSERT INTO archived_state VALUES(?,?,?,?,?,?)');
    foreach (['orders','fills','decisions','lots'] as $kind) {
        foreach ($state[$kind] as $key=>$item) {
            if ($kind==='orders' && $item['status']==='open') { continue; }
            $position=$kind==='orders'?$positions[$key]:(int)$key;$json=json_encode($item,JSON_THROW_ON_ERROR);
            $save->execute(['run',$kind,$position,(string)$key,hash('sha256',$json),'J'.$json]);
            $projection=$item;
            if ($kind==='fills') { $projection['symbol']=$originalOrders[$item['order_id']]['symbol']; }
            \Trademinator\Client\M4\HistoryReader::index($paper,'run',$kind,$position,$projection);
            unset($state[$kind][$key]);++$state['_history']['removed'][$kind];
            if ($kind==='orders') { unset($state['_history']['order_positions'][$key]); }
        }
    }
    $paper->prepare('INSERT OR REPLACE INTO paper_history_state VALUES(?,?,?,1)')->execute(['run','lots',999]);
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'run']);
    historyCheck(OrderHistory::page($db,$dir,$args,false)===$beforePages[0]
        && OrderHistory::page($db,$dir,['page'=>1]+$args,false)===$beforePages[1],
        'indexed paper history preserves pages, sparse fill IDs and linked lots');
    historyCheck(OrderHistory::recentSales($db,$dir,$matchArgs,false)===$beforeSales,
        'indexed five-sale selection preserves all amounts and execution ordering');
    $ranged=iterator_to_array(OrderHistory::stream($db,$dir,['_range'=>[40002,40004]]+$args,false),false);
    historyCheck(array_column($ranged,'id')===['later-3','later-2'],
        'indexed date selection includes old orders with fills inside the requested period');
    historyCheck(array_column(OrderHistory::page($db,$dir,['from'=>'40002','to'=>'40004']+$args,false)['orders'],'id')===['later-3','later-2'],
        'Public history date filters use indexed archived paper history');

    $tail=json_decode(\Trademinator\Client\M4\Archive::unpack(
        $paper->query("SELECT payload FROM archived_state WHERE kind='fills' AND item_key='1'")->fetchColumn(),
        $paper->query("SELECT digest FROM archived_state WHERE kind='fills' AND item_key='1'")->fetchColumn()),true);
    $state['fills'][7]=array_replace($tail,['order_id'=>'later-0','time_ms'=>40003]);
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'run']);
    $ranged=iterator_to_array(OrderHistory::stream($db,$dir,['_range'=>[40002,40004]]+$args,false),false);
    historyCheck(array_column($ranged,'id')===['later-3','later-2','later-0'],
        'archived orders retain date visibility for fills in the active tail');
    historyCheck(array_column(OrderHistory::page($db,$dir,['view'=>'list','from'=>'40002','to'=>'40004']+$args,false)['orders'],'id')===['later-3','later-2','later-0'],
        'Lazy indexed paper list includes archive and active-tail fills');
    unset($state['fills'][7]);$paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'run']);
    $unrelated=$paper->query("SELECT * FROM archived_state WHERE kind='fills' AND item_key='1'")->fetch(PDO::FETCH_ASSOC);
    $paper->exec("UPDATE archived_state SET payload='damaged' WHERE kind='fills' AND item_key='1'");
    historyCheck(count(OrderHistory::page($db,$dir,['order'=>'order-19']+$args,false)['orders'])===1,
        'one-order history does not decode an unrelated archived fill');
    $paper->prepare("UPDATE archived_state SET payload=? WHERE kind='fills' AND item_key='1'")->execute([$unrelated['payload']]);

} finally {
    unset($ledger,$db,$database,$paper);
    $tree=new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
    }
    rmdir($dir);
}
