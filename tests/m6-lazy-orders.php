<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\{Archive,HistoryReader};
use Trademinator\Client\M6\{OrderHistory,Registry};

function lazyCheck(bool $ok,string $label):void {
    if (!$ok) { throw new RuntimeException($label); } echo 'PASS '.$label.PHP_EOL;
}
$dir=sys_get_temp_dir().'/lazy-orders-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
    $database=new Database($dir.'/client.sqlite');$db=$database->pdo();$ledger=new Ledger($database);
    $account=$ledger->createAccount('kraken','Test');$other=$ledger->createAccount('kraken','Other');
    $market=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $base=1700000000000;
    for ($i=0;$i<61;$i++) {
        $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'live-'.$i,
            'side'=>'BUY','quantity'=>'1','price'=>'100','filled_quantity'=>'0','status'=>'cancelled',
            'occurred_at'=>Numbers::iso($base+intdiv($i,2)), 'metadata'=>['private'=>'do-not-disclose']]);
    }
    $args=['mode'=>'live','account'=>$account,'view'=>'list','count'=>5];
    lazyCheck(Registry::validate('orders.history',$args,'web')==='read','List remains a read-only registered command');
    $first=OrderHistory::page($db,$dir,$args,false);
    lazyCheck(count($first['orders'])===5 && $first['more'] && $first['next']!==null,'First batch is bounded and has a continuation');
    lazyCheck($first['orders'][0]['id']==='live-60' && !str_contains(json_encode($first),'do-not-disclose'), 'Newest first and no raw metadata');
    lazyCheck(!isset($first['orders'][0]['events'],$first['orders'][0]['fills']),'List does not hydrate evidence');
    $expected=$db->query('SELECT exchange_order_id FROM orders ORDER BY occurred_at DESC,id DESC')->fetchAll(PDO::FETCH_COLUMN);
    $all=array_column($first['orders'],'id');$page=$first;
    // A new insertion ahead of the cursor cannot shift the next page.
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'newer',
        'side'=>'BUY','quantity'=>'1','price'=>'100','filled_quantity'=>'0','status'=>'cancelled','occurred_at'=>Numbers::iso($base+999)]);
    while ($page['more']) {
        $page=OrderHistory::page($db,$dir,['cursor'=>$page['next']]+$args,false);
        $all=array_merge($all,array_column($page['orders'],'id'));
    }
    lazyCheck($all===$expected,'Equal timestamps and concurrent insertions do not duplicate or skip rows');
    lazyCheck(OrderHistory::page($db,$dir,['account'=>$other]+$args,false)['orders']===[],'Account isolation');
    lazyCheck(array_column(OrderHistory::page($db,$dir,['search'=>'LIVE-1','market'=>'eth/us','state'=>'cancelled']+$args,false)['orders'],'id')!==[],'Filters are applied by the daemon');
    lazyCheck(OrderHistory::page($db,$dir,['side'=>'sell']+$args,false)['orders']===[],'Side filter returns an explicit empty result');
    foreach (['not-a-cursor',base64_encode('[1]'),base64_encode('[{},"x"]')] as $bad) {
        $rejected=false;try { OrderHistory::page($db,$dir,['cursor'=>$bad]+$args,false); } catch (RuntimeException $e) { $rejected=$e->getMessage()==='invalid_arguments'; }
        lazyCheck($rejected,'Malformed cursor rejected');
    }
    mkdir($dir.'/paper');$paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');$paper->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $paper->exec('CREATE TABLE runs(id TEXT,config TEXT,state TEXT,simulation_uuid TEXT)');Archive::install($paper);
    $state=['orders'=>[],'fills'=>[],'decisions'=>[],'lots'=>[], '_history'=>['order_positions'=>[]]];
    $config=['execution_exchange'=>'kraken','markets'=>['ETH/USD'=>['tick_size'=>'0.01']]];
    $save=$paper->prepare('INSERT INTO archived_state VALUES(?,?,?,?,?,?)');
    $expected=[];
    for ($i=0;$i<70;$i++) {
        // Numeric-looking IDs exercise SQLite text ordering on tied timestamps.
        $id=(string)$i;$o=['id'=>$id,'symbol'=>'ETH/USD','side'=>'buy','role'=>'main','price'=>'100','quantity'=>'1','remaining'=>'0','filled'=>'1','status'=>'filled','created_at_ms'=>$base+intdiv($i,3)];
        $expected[]=$o;
        if ($i%2) { $state['orders'][$id]=$o;$state['_history']['order_positions'][$id]=$i; }
        else {
            $json=json_encode($o);$save->execute(['run','orders',$i,$id,hash('sha256',$json),'J'.$json]);HistoryReader::index($paper,'run','orders',$i,$o);
        }
    }
    $paper->exec("INSERT INTO paper_history_state VALUES('run',NULL,NULL,1)");
    $write=$paper->prepare('INSERT INTO runs VALUES(?,?,?,?)');$write->execute(['run',json_encode($config),json_encode($state),'simulation']);
    $args=['mode'=>'paper','account'=>'run','simulation'=>'simulation','view'=>'list','count'=>5];
    usort($expected,static fn($a,$b)=>($b['created_at_ms']<=>$a['created_at_ms'])?:strcmp($b['id'],$a['id']));
    $all=[];$cursor=null;
    do {
        $page=OrderHistory::page($db,$dir,($cursor?['cursor'=>$cursor]:[])+$args,false);
        $all=array_merge($all,array_column($page['orders'],'id'));$cursor=$page['next'];
    } while ($page['more']);
    lazyCheck($all===array_column($expected,'id'),'Paper keysets merge indexed archives and active rows with stable text ties');
    lazyCheck(OrderHistory::page($db,$dir,['simulation'=>'wrong']+$args,false)['orders']===[],'Simulation isolation');
    // Damaged older payload proves the first page does not unpack the full history.
    $original=$paper->query("SELECT payload FROM archived_state WHERE item_key='0'")->fetchColumn();
    $paper->exec("UPDATE archived_state SET payload='damaged' WHERE item_key='0'");
    lazyCheck(count(OrderHistory::page($db,$dir,$args,false)['orders'])===5,'Old archive payloads are not read while displaying the newest page');
    $paper->prepare("UPDATE archived_state SET payload=? WHERE item_key='0'")->execute([$original]);
    $paper->exec('UPDATE paper_history_state SET complete=0');
    lazyCheck(array_column(OrderHistory::page($db,$dir,$args,false)['orders'],'id')===array_slice(array_column($expected,'id'),0,5),
        'Legacy paper archives retain newest-first results through bounded-memory disk sorting');
    $paper->exec('UPDATE paper_history_state SET complete=1');
    // An old order remains eligible when it has a fill in the selected date range.
    $state['fills'][]=['order_id'=>'1','time_ms'=>$base+1000];
    $paper->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state),'run']);
    $ranged=OrderHistory::page($db,$dir,['from'=>(string)($base+1000),'to'=>(string)($base+1001)]+$args,false);
    lazyCheck(array_column($ranged['orders'],'id')===['1'],'Date range includes older orders filled in range');
    $plan=$paper->query("EXPLAIN QUERY PLAN SELECT * FROM paper_history_meta WHERE run_id='run' AND kind='orders' AND (time_ms,item_id)<(1700000000010,'9') ORDER BY time_ms DESC,item_id DESC")->fetchAll(PDO::FETCH_ASSOC);
    lazyCheck(str_contains(json_encode($plan),'paper_history_newest') && !str_contains(json_encode($plan),'TEMP B-TREE'),'Indexed keyset avoids a whole-history sort');
} finally {
    unset($db,$database,$ledger,$paper);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());
    }rmdir($dir);
}
