<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Database,HardPoints,Ledger,Paths};
use Trademinator\Client\M4\{Archive,Engine,Settings,Store};
use Trademinator\Client\M5\Journal;
use Trademinator\Client\M6\{OrderHistory,QueueArchive as Q};
$checks=0;
function check(bool $ok,string $label):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($label); }echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $work,string $label):void { try { $work(); } catch(Throwable) { check(true,$label);return; }check(false,$label); }
function rows(PDO $db,string $table):array { return $db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC); }
function position(string $id,string $account='a'):array { return ['account'=>$account,'symbol'=>'BTC/USD','id'=>$id,'at_ms'=>10,
    'initial'=>' {"original_eta":123,"original_ahead":"4.000","decision":{"model_id":"original-model","confidence":0.8}} ',
    'current_json'=>'{"eta":555,"ahead":"2"}']; }
function origin(string $id,string $simulation='simulation'):array { return ['simulation'=>$simulation,'order_id'=>$id,'original_eta'=>123,'original_ahead'=>'4.000']; }
function drain(PDO $db,string $kind,callable $eligible,int $passes=6):int { $total=0;for($i=0;$i<$passes;++$i) { $r=Q::compact($db,$kind,$eligible);check($r['scanned']<=64 && $r['archived']<=64,'row budget enforced');$total+=$r['archived']; }return $total; }
function cli(string $dir):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','queue-compact','--data-dir='.$dir],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];
}
$root=sys_get_temp_dir().'/tm-queues-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    foreach (['positions','origins'] as $kind) {
        Backup::ensureDirectory($root.'/'.$kind);$db=Q::open($root.'/'.$kind.'/queue.sqlite',true);Q::install($db,$kind);
        $lookup=Q::reader($db,$kind);$fixture=$kind==='positions'?position('one'):origin('one');$key=$kind==='positions'?['a','BTC/USD','one']:['simulation','one'];
        Q::write($db,$kind,$fixture);$before=$lookup($key);
        $reader=Q::open($root.'/'.$kind.'/queue.sqlite');$reader->beginTransaction();$read=Q::reader($reader,$kind);check($read($key)===$before,'initial read snapshot');
        $result=Q::compact($db,$kind,fn()=>true);check($result['archived']===1 && rows($db,$kind)===[],'move removes only the active record');
        check($read($key)===$before,'concurrent reader sees the pre-move snapshot');$reader->rollBack();check($read($key)===$before && $lookup($key)===$before,'archive round-trip preserves every original field');
        check($lookup($kind==='positions'?['different','BTC/USD','one']:['different','one'])===null,'account and simulation isolation');
        if ($kind==='positions') {
            Q::write($db,$kind,array_replace($fixture,['at_ms'=>9,'initial'=>'new','current_json'=>'old']));check($lookup($key)===$before,'stale update restores identity without changing original or latest metadata');
            Q::write($db,$kind,array_replace($fixture,['at_ms'=>11,'initial'=>'new','current_json'=>'{"eta":999}']));
            check($lookup($key)['initial']===$fixture['initial'] && $lookup($key)['current_json']==='{"eta":999}','newer observation updates current estimate but preserves original decision metadata');
        } else {
            Q::write($db,$kind,array_replace($fixture,['original_eta'=>999,'original_ahead'=>'99']));check($lookup($key)===$before,'duplicate origin after archival remains first-record-wins');
        }
        // Reset wrapping cursor; then inject a failure after the archive INSERT.
        Q::compact($db,$kind,fn()=>false);$saved=rows($db,$kind);$archives=rows($db,'queue_archives');$cursor=rows($db,'queue_archive_cursor');
        $db->exec('CREATE TRIGGER fail_move BEFORE DELETE ON '.$kind." BEGIN SELECT RAISE(ABORT,'injected failure'); END");
        rejects(fn()=>Q::compact($db,$kind,fn()=>true),'injected deletion failure rejects the batch');
        check(rows($db,$kind)===$saved && rows($db,'queue_archives')===$archives && rows($db,'queue_archive_cursor')===$cursor,'active row, payload and cursor roll back together');$db->exec('DROP TRIGGER fail_move');
        Q::compact($db,$kind,fn()=>true);$archived=rows($db,'queue_archives');$db->exec("UPDATE queue_archives SET payload=X'00'");
        rejects(fn()=>$lookup($key),'requested corrupt archive fails validation');
        $other=$kind==='positions'?position('other'):origin('other');Q::write($db,$kind,$other);
        check($lookup($kind==='positions'?['a','BTC/USD','other']:['simulation','other'])===$other,'an unrelated corrupt archive is never decoded');
        $q=$db->prepare('UPDATE queue_archives SET payload=?');$q->bindValue(1,$archived[0]['payload'],PDO::PARAM_LOB);$q->execute();
        $db->exec('CREATE TRIGGER fail_restore BEFORE INSERT ON '.$kind." BEGIN SELECT RAISE(ABORT,'restore failure'); END");
        rejects(fn()=>Q::write($db,$kind,$fixture),'failed restoration rejects update');check(count(rows($db,'queue_archives'))===1,'failed restoration retains original archive');$db->exec('DROP TRIGGER fail_restore');
        check($db->query('PRAGMA integrity_check')->fetchColumn()==='ok','queue database integrity');
    }
    $backlog=Q::open($root.'/backlog.sqlite',true);Q::install($backlog,'origins');
    for($i=0;$i<180;++$i) { Q::write($backlog,'origins',origin(str_pad((string)$i,3,'0',STR_PAD_LEFT))); }
    check(drain($backlog,'origins',fn($r)=>(int)$r['order_id']>=70)===110 && count(rows($backlog,'origins'))===70,'protected prefix cannot starve later eligible records');
    $wide=Q::open($root.'/wide.sqlite',true);Q::install($wide,'positions');
    for($i=0;$i<55;++$i) { Q::write($wide,'positions',array_replace(position('id-'.str_pad((string)$i,3,'0',STR_PAD_LEFT)),['initial'=>str_repeat('x',100000)])); }
    $r=Q::compact($wide,'positions',fn()=>true);check($r['archived']>0 && $r['archived']<55,'byte budget limits highly compressible batches before row cap');
    Q::write($wide,'positions',array_replace(position('huge'),['initial'=>str_repeat('x',Q::BYTES+1)]));
    drain($wide,'positions',fn()=>true);check((Q::reader($wide,'positions'))(['a','BTC/USD','huge'])!==null && count(rows($wide,'positions'))===1,'oversized legacy data stays intact and active');
    $legacy=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$legacy->exec('CREATE TABLE origins(simulation TEXT,order_id TEXT,original_eta INTEGER,original_ahead TEXT,PRIMARY KEY(simulation,order_id))');
    $legacy->exec("INSERT INTO origins VALUES('old','one',5,'6')");check((Q::reader($legacy,'origins'))(['old','one'])['original_eta']===5
        && !$legacy->query("SELECT 1 FROM sqlite_master WHERE name='queue_archives'")->fetchColumn(),'legacy reader needs no schema migration');

    $oldRead=Q::reader($legacy,'origins');Q::install($legacy,'origins');Q::compact($legacy,'origins',fn()=>true);
    check($oldRead(['old','one'])['original_eta']===5,'reader prepared before migration follows a subsequent archive move');

    // Integrate queue archival with genuine managed-order archives and permanent financial history.
    $dir=$root.'/integration';Backup::ensureDirectory($dir);$financial=new Database($dir.'/client.sqlite');$ledger=new Ledger($financial);
    $account=$ledger->createAccount('fixture','Queue history',null,['USD'=>'100']);$market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $points=new HardPoints($financial,$dir);$points->createT0($account,true);
    $scope=['account_id'=>$account,'exchange'=>'fixture','symbol'=>'BTC/USD'];$journal=new Journal($dir.'/live');
    foreach(['closed','open','unknown'] as $id) { $journal->remember($scope,$id,['role'=>'main','side'=>'buy','price'=>'10'],null,null,99); }
    $journal->mark($scope,1,'complete',[],1);$scan=$journal->closureCandidates($scope);
    $journal->recordClosures($scope,$scan,['closed'=>'cancelled'],2,['revision'=>1,'generation'=>'fixture'],fn()=>null);
    for($i=0;$i<3;++$i) { $journal->compactManaged($scope); }
    $queue=Q::open($dir.'/live/queue-estimates.sqlite',true);Q::install($queue,'positions');
    foreach(['closed','open','unknown'] as $id) { Q::write($queue,'positions',position($id,$account)); }
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'closed','side'=>'BUY','quantity'=>'1','price'=>'10','status'=>'cancelled']);
    $args=['mode'=>'live','account'=>$account,'symbol'=>'BTC/USD','order'=>'closed'];
    $before=OrderHistory::page($financial->pdo(),$dir,$args,true);$state=$ledger->accountSnapshot($account,true);
    $journal->mark($scope,2,'uncertain',[],3);$result=Q::maintain($dir);
    check($result['positions']['archived']===0,'unresolved live cycle defers estimate archival');
    $journal->mark($scope,2,'complete',[],4);$moved=0;
    for($i=0;$i<3;++$i) { $result=Q::maintain($dir);$moved+=$result['positions']['archived']; }
    check($moved===1,'only reconciliation-backed managed archive qualifies a live position');
    check(OrderHistory::page($financial->pdo(),$dir,$args,true)===$before && $ledger->accountSnapshot($account,true)===$state,'archived live history preserves queue, original model and financial state');
    check(!str_contains(json_encode(OrderHistory::page($financial->pdo(),$dir,$args,false)),'original-model'),'archived decision metadata remains owner scoped');
    check(count(rows($queue,'positions'))===2,'open and unknown IDs stay active');
    $blob=rows($queue,'queue_archives')[0];$queue->exec("UPDATE queue_archives SET payload=X'00'");
    rejects(fn()=>OrderHistory::page($financial->pdo(),$dir,$args,true),'corrupt requested live estimate cannot silently drop original decision metadata');
    $restoreLive=$queue->prepare('UPDATE queue_archives SET payload=?');$restoreLive->bindValue(1,$blob['payload'],PDO::PARAM_LOB);$restoreLive->execute();
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));$ledger->createCheckpoint($market);$candidate=$points->proposeT1($account);$points->promoteT1($account,$candidate['token']);
    $after=OrderHistory::page($financial->pdo(),$dir,$args,true)['orders'][0];
    check($after['archive']!==null && $after['queue']===$before['orders'][0]['queue'] && $after['decision']===$before['orders'][0]['decision'],'permanent hard-point history preserves original estimates and decision metadata');

    // Real paper compaction retains open orders and makes terminal order evidence available by exact key.
    $config=Settings::validate(['account'=>'paper','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD','balances'=>['USD'=>'1000','BTC'=>'0'],
        'submission_delay_ms'=>0,'cancellation_delay_ms'=>0,'stale_ms'=>100000,'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01',
            'minimum_cost'=>'1','maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.3','period_ms'=>1000,'evaluation_ms'=>1000]]]);
    $store=new Store($dir.'/paper');$store->create('run',$config,true);$time=1000;$sequence=0;
    $send=function(string $type,array $extra=[])use($store,&$time,&$sequence):void { $store->apply('run',['id'=>'e'.++$sequence,'type'=>$type,'time_ms'=>$time++,'symbol'=>'BTC/USD']+$extra); };
    $send('book',['bids'=>[['99','0']],'asks'=>[['100','0']]]);$send('evaluate',['action'=>'buy','q3bar'=>'1','expires_at_ms'=>99999]);
    $send('trade',['side'=>'sell','price'=>'100','quantity'=>'100']);$time+=2000;$send('book',['bids'=>[['120','0']],'asks'=>[['121','0']]]);$send('evaluate',['action'=>'sell','expires_at_ms'=>99999]);
    $simulation=$store->activeRun('run')['simulation_uuid'];$full=$store->run('run');
    foreach($full['state']['orders'] as $id=>$order) { OrderHistory::recordOrigins($dir,$simulation,[$id=>['original_eta'=>123,'original_ahead'=>'4.000']]); }
    $paperArgs=['mode'=>'paper','account'=>'run','simulation'=>$simulation,'symbol'=>'BTC/USD'];$expected=OrderHistory::page($financial->pdo(),$dir,$paperArgs,true);
    $store->compact('run');$paperState=$store->run('run');$result=Q::maintain($dir);
    check($result['origins']['archived']===1,'closed archived paper order qualifies while open order stays active');
    check(OrderHistory::page($financial->pdo(),$dir,$paperArgs,true)===$expected && $store->run('run')===$paperState,'paper estimates, replay state, balances and lots survive archival unchanged');
    $paperQueue=Q::open($dir.'/paper/queue-estimates.sqlite',true);$saved=rows($paperQueue,'queue_archives')[0];$paperQueue->exec("UPDATE queue_archives SET payload=X'00'");
    $active=rows($paperQueue,'origins')[0];$single=OrderHistory::page($financial->pdo(),$dir,['order'=>$active['order_id']]+$paperArgs,true);
    check(count($single['orders'])===1 && $single['orders'][0]['queue']['original_eta']===123,'exact paper order history never loads unrelated corrupt archived estimates');
    rejects(fn()=>OrderHistory::page($financial->pdo(),$dir,['order'=>$saved['order_id']]+$paperArgs,true),'requested corrupt paper estimate is not silently replaced');
    $restore=$paperQueue->prepare('UPDATE queue_archives SET payload=?');$restore->bindValue(1,$saved['payload'],PDO::PARAM_LOB);$restore->execute();
    OrderHistory::recordOrigins($dir,$simulation,[$saved['order_id']=>['original_eta'=>999,'original_ahead'=>'99']]);
    check((Q::reader($paperQueue,'origins'))([$simulation,$saved['order_id']])['original_eta']===123,'late paper observations preserve original values across restore');
    OrderHistory::recordOrigins($dir,'different-simulation',[$saved['order_id']=>['original_eta'=>999,'original_ahead'=>'99']]);
    check((Q::reader($paperQueue,'origins'))(['different-simulation',$saved['order_id']])['original_eta']===999,'reused order ID in a new simulation has independent first evidence');
    [$exit,$out,$err]=cli($dir);check($exit===0 && isset(json_decode($out,true)['positions']),'offline bounded maintenance command: '.$err);
    $lock=(new Paths(new Config(['data_dir'=>$dir])))->acquireLock();try { [$exit]=cli($dir);check($exit!==0,'offline command respects daemon lock'); } finally { flock($lock,LOCK_UN);fclose($lock); }
    [$exit]=cli($root.'/empty');check($exit===0 && !is_file($root.'/empty/live/queue-estimates.sqlite'),'empty maintenance does not create telemetry databases');
} finally {
    unset($db,$reader,$read,$lookup,$backlog,$wide,$legacy,$financial,$ledger,$points,$journal,$queue,$store,$paperQueue,$restore);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m6-queue-archive','checks'=>$checks,'status'=>'passed','network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
