<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,HistoryIndex,HardPoints};
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\{Store,Settings,HistoryReader};
use Trademinator\Client\M6\OrderHistory;
function walletCheck(bool $ok,string $name):void { if(!$ok)throw new RuntimeException($name);echo 'PASS '.$name.PHP_EOL; }
function walletReject(callable $fn,string $name):void {
    try{$fn();}catch(RuntimeException){walletCheck(true,$name);return;}throw new RuntimeException($name);
}
$dir=sys_get_temp_dir().'/wallet-activity-'.bin2hex(random_bytes(10));mkdir($dir,0700);
try {
    $database=new Database($dir.'/client.sqlite');$db=$database->pdo();$ledger=new Ledger($database);
    $account=$ledger->createAccount('kraken','Household');$other=$ledger->createAccount('kraken','Other');
    $now=1800000000000;$since=$now-7*86400000;
    $order=function(string $symbol,int $at,string $status='cancelled',array $metadata=[],?string $scope=null)use($ledger,$account):void {
        $scope??=$account;[$base,$quote]=explode('/',$symbol);
        $market=$ledger->registerMarket($scope,$symbol,$base,$quote);
        $ledger->recordOrder(['account_id'=>$scope,'market_id'=>$market,'exchange_order_id'=>$symbol,
            'side'=>'BUY','quantity'=>'1','price'=>'1','filled_quantity'=>'0','status'=>$status,
            'occurred_at'=>Numbers::iso($at),'metadata'=>$metadata]);
    };
    $order('BTC/CAD',$since);$order('OLD/CAD',$since-1000);$order('OPEN/USD',$since-86400000,'open');
    $order('ETH/EUR',$since-86400000,'cancelled',['m3'=>['fills'=>[['id'=>'f','timestamp'=>$since,'amount'=>'1','price'=>'1']]]]);
    $order('FOREIGN/GBP',$now,'cancelled',[],$other);
    $args=['mode'=>'live','account'=>$account];
    $db->exec('UPDATE order_history_cursor SET complete=0 WHERE id=1');
    walletReject(fn()=>OrderHistory::walletActivity($db,$dir,$args,$now),'Incomplete order index cannot hide wallets');
    while(!HistoryIndex::ready($db))HistoryIndex::maintain($db);
    $before=$ledger->accountSnapshot($account);
    $result=OrderHistory::walletActivity($db,$dir,$args,$now);$currencies=$result['currencies'];sort($currencies);
    walletCheck($currencies===['BTC','CAD','ETH','EUR','OPEN','USD'],'Seven-day boundary, recent fills, both currencies and older open orders remain active');
    walletCheck($ledger->accountSnapshot($account)===$before,'Wallet presentation leaves ledger and balances unchanged');
    walletReject(fn()=>OrderHistory::walletActivity($db,$dir,['account'=>'missing','mode'=>'live'],$now),'Unknown account cannot supply an inactivity result');
    walletReject(fn()=>OrderHistory::walletActivity($db,$dir,$args+['simulation'=>'wrong'],$now),'Live activity rejects a paper simulation scope');
    // Promotion moves recent order evidence into an authenticated hard-point archive.
    $archived=$ledger->createAccount('kraken','Archived');$market=$ledger->registerMarket($archived,'ARCH/USD','ARCH','USD');
    $points=new HardPoints($database,$dir);$points->createT0($archived,true);
    $order('ARCH/USD',$now,'cancelled',[],$archived);
    $ledger->reconcileAccount($archived,$ledger->expectedBalances($archived));$ledger->createCheckpoint($market);
    $candidate=$points->proposeT1($archived);$points->promoteT1($archived,$candidate['token']);
    $result=OrderHistory::walletActivity($db,$dir,['mode'=>'live','account'=>$archived],$now);
    walletCheck(in_array('ARCH',$result['currencies'],true),'Recent activity survives hard-point archival');
    // Synthetic read-only paper fixture: archived metadata and retained open orders.
    $store=new Store($dir.'/paper');
    $config=Settings::validate(['account'=>'wallet-test','source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'reporting_currency'=>'USD','balances'=>['USD'=>'100','BTC'=>'0'],'policy'=>'main_only',
        'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01',
            'minimum_cost'=>'1','maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.30','period_ms'=>1000,'evaluation_ms'=>1000]]]);
    $store->create('wallet-test',$config,true);$paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $row=$paper->query("SELECT * FROM runs WHERE id='wallet-test'")->fetch(PDO::FETCH_ASSOC);
    $state=json_decode($row['state'],true);$state['time_ms']=$now;$state['_history']=['removed'=>[]];
    $state['orders']=['open'=>['symbol'=>'OPEN/USD','status'=>'open','created_at_ms'=>$since-1],
        'old'=>['symbol'=>'OLD/USD','status'=>'cancelled','created_at_ms'=>$since-1,'closed_at_ms'=>$since-1],
        'closed'=>['symbol'=>'CLOSED/USD','status'=>'cancelled','created_at_ms'=>$since-1,'closed_at_ms'=>$since]];
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'wallet-test']);
    HistoryReader::index($paper,'wallet-test','orders',0,['id'=>'archived','symbol'=>'BTC/CAD','created_at_ms'=>$since]);
    HistoryReader::index($paper,'wallet-test','fills',1,['id'=>'fill','order_id'=>'archived','symbol'=>'ETH/EUR','time_ms'=>$since]);
    HistoryReader::index($paper,'other-run','orders',0,['id'=>'other','symbol'=>'FOREIGN/GBP','created_at_ms'=>$now]);
    $paper->exec("INSERT OR REPLACE INTO paper_history_state VALUES('wallet-test','',0,1)");
    $args=['mode'=>'paper','account'=>'wallet-test','simulation'=>$row['simulation_uuid']];
    $result=OrderHistory::walletActivity($db,$dir,$args,$now);$currencies=$result['currencies'];sort($currencies);
    walletCheck($currencies===['BTC','CAD','CLOSED','ETH','EUR','OPEN','USD'],'Paper retained and archived activity respects the run and week boundary');
    walletReject(fn()=>OrderHistory::walletActivity($db,$dir,array_replace($args,['simulation'=>'wrong']),$now),'Paper simulation identities cannot cross');
    $paper->exec("UPDATE paper_history_state SET complete=0 WHERE run_id='wallet-test'");
    walletReject(fn()=>OrderHistory::walletActivity($db,$dir,$args,$now),'Incomplete paper archive keeps inactivity unknown');
    walletCheck(OrderHistory::runs($dir)[0]['ended_ms']===$now,'History selectors receive the recorded simulation date');
} finally {
    unset($paper,$store,$db,$database,$ledger,$points);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($dir);
}
