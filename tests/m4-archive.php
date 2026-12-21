<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M4\{Archive,Decimal as D,Engine,Report,Settings,Store,TwoOrderEngine};
use Trademinator\Client\M6\{ChartProfit,OrderHistory,Performance};
use Trademinator\Client\M5\BackupSession;

$checks=0;
function archiveCheck(bool $ok,string $label):void {
    global $checks;if (!$ok) { throw new RuntimeException($label); }++$checks;echo "PASS $label\n";
}
function archiveReject(callable $fn,string $label):void {
    try { $fn(); } catch (RuntimeException $e) { archiveCheck(true,$label);return; }
    throw new RuntimeException($label);
}
function archiveConfig(array $extra=[]):array {
    return Settings::validate(array_replace_recursive([
        'account'=>'archive-test','source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'reporting_currency'=>'USD','balances'=>['USD'=>'10000','BTC'=>'0'],
        'policy'=>'main_only','submission_delay_ms'=>0,'cancellation_delay_ms'=>100,'stale_ms'=>100000,
        'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01',
            'minimum_cost'=>'1','maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.30',
            'period_ms'=>1000,'evaluation_ms'=>1000]],
    ],$extra));
}
function archiveEvent(Engine $engine,string $type,int $at,array $data=[]):array {
    return ['id'=>'event-'.($engine->state['sequence']+1),'type'=>$type,'time_ms'=>$at,'symbol'=>'BTC/USD']+$data;
}
function archiveRows(PDO $db,string $run):array {
    $out=[];
    foreach (['runs'=>'id','events'=>'run_id','archived_state'=>'run_id','archived_events'=>'run_id'] as $table=>$key) {
        $q=$db->prepare('SELECT * FROM '.$table.' WHERE '.$key.'=? ORDER BY rowid');$q->execute([$run]);$out[$table]=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    return $out;
}
$root=sys_get_temp_dir().'/m4-archive-'.bin2hex(random_bytes(8));
mkdir($root,0700);
try {
    $store=new Store($root.'/paper');$db=new PDO('sqlite:'.$root.'/paper/paper.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $config=archiveConfig();
    foreach (['legacy'=>true,'current'=>false] as $run=>$legacy) {
        $baseline=$legacy?new Engine($config):new TwoOrderEngine($config);
        $store->create($run,$config,$legacy);$events=[];$at=1000;
        $send=function(string $type,array $data=[])use(&$baseline,&$events,&$at,$store,$run):void {
            $event=archiveEvent($baseline,$type,$at++,$data);$baseline->apply($event);$events[]=$event;$store->apply($run,$event);
        };
        // Real partial BUY fills, SELL allocation consumption, gaps, cancellations and new identities.
        for ($cycle=0;$cycle<180;$cycle++) {
            $send('book',['bids'=>[['99','0']],'asks'=>[['100','0']]]);
            $send('evaluate',['action'=>'buy','q3bar'=>'1','expires_at_ms'=>$at+900]);
            $store->compact($run);
            $send('trade',['side'=>'sell','price'=>'100','quantity'=>'0.4']);
            $send('trade',['side'=>'sell','price'=>'100','quantity'=>'0.6']);
            $send('book',['bids'=>[['120','0']],'asks'=>[['121','0']]]);
            $send('evaluate',['action'=>'sell','expires_at_ms'=>$at+900]);
            $send('trade',['side'=>'buy','price'=>'120','quantity'=>'1000']);
            $send('gap',['reason'=>'fixture']);$send('resume');
            if ($cycle%19===0) { $store->compact($run); }
        }
        archiveCheck(count($baseline->state['fills'])>=540 && count($baseline->state['orders'])===360,
            "$run fixture exercises acquired and consumed lots through hundreds of orders");
        archiveCheck($store->run($run)['state']===$baseline->state,"$run compacted execution exactly matches uncompacted execution");
        $store->compact($run);$active=$store->activeRun($run)['state'];
        archiveCheck(count($active['orders'])===0 && count($active['lots'])===0 && count($active['fills'])===Archive::TAIL
            && count($active['decisions'])===Archive::TAIL && count($active['gaps'])===Archive::TAIL,
            "$run active state drops closed history and spent lots while keeping bounded tails");
        archiveCheck(Report::build($store->run($run))===Report::build(['config'=>$config,'state'=>$baseline->state]),
            "$run full report, historical fees and profit remain identical");
        // Keep a partially filled BUY and its acquired lots through restart and event archival.
        $send('book',['bids'=>[['99','0']],'asks'=>[['100','0']]]);
        $send('evaluate',['action'=>'buy','q3bar'=>'1','expires_at_ms'=>$at+50000]);
        $send('trade',['side'=>'sell','price'=>'100','quantity'=>'0.4']);
        $last=$baseline->state['sequence'];$pending=[];
        for ($i=$last;$i<12600;$i++) {
            $event=archiveEvent($baseline,'clock',$at++);$baseline->apply($event);$events[]=$event;$pending[]=$event;
            if (count($pending)===Store::MAX_BATCH_EVENTS) { $store->applyBatch($run,$pending);$pending=[]; }
        }
        if ($pending) { $store->applyBatch($run,$pending); }
        $store->compact($run);$store=new Store($root.'/paper');
        archiveCheck($store->run($run)['state']===$baseline->state,"$run restart preserves open orders, balances and acquisition lots");
        $q=$db->prepare('SELECT count(*) FROM events WHERE run_id=?');$q->execute([$run]);
        $count=(int)$q->fetchColumn();$q->closeCursor();
        archiveCheck($count===Archive::LIVE_EVENTS,"$run keeps the complete 12000-event tournament tail live");
        $q=$db->prepare('SELECT count(*) FROM archived_events WHERE run_id=?');$q->execute([$run]);
        $count=(int)$q->fetchColumn();$q->closeCursor();
        archiveCheck($count===600,"$run older events move to the archive");
        archiveCheck(iterator_to_array($store->events($run))===$events,"$run export merges archived and live events in exact order");
        $before=archiveRows($db,$run);
        archiveCheck(($store->apply($run,$events[0])['duplicate']??false),"$run archived event retry remains idempotent");
        $next=archiveEvent($baseline,'clock',$at);
        archiveReject(fn()=>$store->applyBatch($run,[$next,array_replace($events[0],['time_ms'=>$at])]),
            "$run conflicting archived ID rejects the entire batch");
        archiveCheck(archiveRows($db,$run)===$before,"$run conflict rolls back newly inserted events and state");
        archiveCheck($store->replay($run,$run.'-replay')['matched'],"$run full replay crosses the archival boundary exactly");
        $send=function(string $type,array $data=[])use(&$baseline,&$events,&$at,$store,$run):void {
            $event=archiveEvent($baseline,$type,$at++,$data);$baseline->apply($event);$events[]=$event;$store->apply($run,$event);
        };
        $send('trade',['side'=>'sell','price'=>'100','quantity'=>'0.6']);
        archiveCheck($store->run($run)['state']===$baseline->state,"$run execution continues after restart without reusing fill or lot IDs");
        $send('book',['bids'=>[['120','0']],'asks'=>[['121','0']]]);
        $send('evaluate',['action'=>'sell','expires_at_ms'=>$at+1000]);
        $send('trade',['side'=>'buy','price'=>'120','quantity'=>'0.6']);
        $store->compact($run);$active=$store->activeRun($run)['state'];$open=array_filter($active['orders'],Engine::open(...));
        $sell=end($open);
        archiveCheck($sell['side']==='sell' && D::cmp($sell['remaining'],'0')>0
            && !array_diff(array_keys($sell['allocations']),array_keys($active['lots'])),
            "$run partial SELL keeps every allocation index, including depleted lots");
        $store=new Store($root.'/paper');
        $event=archiveEvent($baseline,'trade',$at++,['side'=>'buy','price'=>'120','quantity'=>'0.4']);
        $baseline->apply($event);$events[]=$event;$store->apply($run,$event);
        archiveCheck($store->run($run)['state']===$baseline->state,"$run resumed SELL consumes the original acquisition lots exactly");
    }

    archiveCheck(iterator_to_array($store->events('current',128))===array_slice($events,0,128),
        'Replay cursor excludes newer source events while reading the archive');
    $before=archiveRows($db,'current');
    $db->exec("CREATE TRIGGER fail_event_move BEFORE DELETE ON events WHEN OLD.run_id='current'
        BEGIN SELECT RAISE(ABORT,'injected event move failure'); END");
    archiveReject(fn()=>$store->compact('current'),'Injected event deletion failure rejects compaction');
    archiveCheck(archiveRows($db,'current')===$before,'Failed event move rolls back archived payload, duplicate index and state together');
    $db->exec('DROP TRIGGER fail_event_move');

    // Create an old-format run with no archive metadata, as an upgrade would encounter it.
    $store->create('upgrade',$config);$q=$db->prepare('UPDATE runs SET state=? WHERE id=?');
    $upgrade=$baseline->state;
    $upgrade['lots'][0]['remaining']='0.1';$upgrade['balances']['BTC']=D::add($upgrade['balances']['BTC'],'0.1');
    $q->execute([json_encode($upgrade,JSON_THROW_ON_ERROR),'upgrade']);
    $simulation=$store->run('upgrade')['simulation_uuid'];
    $args=['mode'=>'paper','account'=>'upgrade','simulation'=>$simulation,'symbol'=>'BTC/USD'];
    $mainDb=new PDO('sqlite::memory:');
    $history=OrderHistory::page($mainDb,$root,$args,false);
    $profit=ChartProfit::estimate($mainDb,$root,$args+['quantity'=>'0.1']);
    $inventory=new ReflectionMethod(Performance::class,'inventory');
    $performance=(new ReflectionClass(Performance::class))->newInstanceWithoutConstructor();
    $positions=fn()=>iterator_to_array($inventory->invoke($performance,$root,
        ['mode'=>'paper','id'=>'upgrade','simulation'=>$simulation,'exchange'=>'bitso'],[],[]));
    $originalPositions=$positions();
    archiveCheck(!isset($profit['unavailable']),'Inventory fixture provides an actual profit estimate');
    $before=archiveRows($db,'upgrade');
    $db->exec("CREATE TRIGGER fail_archive BEFORE INSERT ON archived_state WHEN NEW.run_id='upgrade' AND NEW.kind='fills'
        BEGIN SELECT RAISE(ABORT,'injected archive failure'); END");
    archiveReject(fn()=>$store->apply('upgrade',archiveEvent($baseline,'clock',$at)),
        'Injected archive failure rolls back automatic archival during event application');
    archiveCheck(archiveRows($db,'upgrade')===$before,'Archive rows, active state and new events roll back together');
    $db->exec('DROP TRIGGER fail_archive');
    // A WAL reader must see one consistent version while the writer compacts.
    $db->beginTransaction();$old=Archive::read($db,'upgrade');
    $store->compact('upgrade');
    archiveCheck(Archive::read($db,'upgrade')===$old,'An existing read snapshot remains coherent during concurrent compaction');
    $db->commit();
    archiveCheck($store->run('upgrade')['state']===$upgrade,'Legacy state upgrades losslessly');
    archiveCheck(OrderHistory::page($mainDb,$root,$args,false)===$history,'Paginated order history includes archived orders and linked buys');
    archiveCheck(ChartProfit::estimate($mainDb,$root,$args+['quantity'=>'0.1'])===$profit,
        'Profit estimate preserves acquisition basis and sparse lot indices');
    archiveCheck($positions()===$originalPositions && $positions()[0]['oldest']===$upgrade['fills'][0]['time_ms'],
        'Performance retains the original acquisition timestamp after its BUY fill is archived');
    $historyState=$store->activeRun('upgrade')['state'];
    $before=$historyState['_history']['removed'];$store->compact('upgrade');
    archiveCheck($store->activeRun('upgrade')['state']['_history']['removed']===$before,'Repeated compaction does not archive a record twice');

    // Pin closed parents, pending keep/cancel references and zero-sized allocations until no longer needed.
    $store->create('pins',$config);$state=(new TwoOrderEngine($config))->state;
    $state['lots']=[['id'=>'opening-0','symbol'=>'BTC/USD','remaining'=>'0','unit_cost'=>'100']];
    $state['orders']=['order-1'=>['status'=>'filled','parent'=>null,'allocations'=>[0=>'0']],
        'order-2'=>['status'=>'open','parent'=>'order-1','allocations'=>[]],
        'order-3'=>['status'=>'cancelled','parent'=>null,'allocations'=>[]],
        'order-4'=>['status'=>'cancelled','parent'=>null,'allocations'=>[]]];
    $state['pending']=['BTC/USD'=>['keep'=>['backup'=>'order-2'],'cancel'=>['order-3']]];
    $q->execute([json_encode($state,JSON_THROW_ON_ERROR),'pins']);$store->compact('pins');
    $active=$store->activeRun('pins')['state'];
    archiveCheck(array_keys($active['orders'])===['order-1','order-2','order-3'] && count($active['lots'])===1,
        'Closed parent, pending cancellation and referenced depleted lot stay active');
    archiveCheck($store->run('pins')['state']===$state,'Pinned state hydrates without reordering');
    // Exercise insertion-order metadata independently of numeric IDs.
    $backup=$active['orders']['order-2'];unset($active['orders']['order-2']);
    Archive::orderAdded($active,'order-5');$active['orders']['order-5']=['status'=>'open','parent'=>null,'allocations'=>[]];
    Archive::orderAdded($active,'order-2');$active['orders']['order-2']=$backup;
    $q->execute([json_encode($active,JSON_THROW_ON_ERROR),'pins']);$store->compact('pins');
    archiveCheck(array_keys($store->run('pins')['state']['orders'])===['order-1','order-3','order-4','order-5','order-2'],
        'A retained Backup stays behind its replacement Main across hydration');

    // Capture real M6.1C inference answers, then execute them offline on both state representations.
    $lifecycleConfig=archiveConfig(['policy'=>'two_order','balances'=>['USD'=>'1000'],
        'markets'=>['BTC/USD'=>['risk_factor'=>'0.25','period_ms'=>3000]]]);
    $session=new BackupSession(fn($body)=>['context_id'=>'fixture','model_id'=>'model','projected_at_ms'=>$body['projected_at_ms'],
        'comparable'=>true,'action'=>'buy','price'=>$body['candle'][4],'confidence'=>0.7]);
    $capture=new TwoOrderEngine($lifecycleConfig,null,$session);$reference=new TwoOrderEngine($lifecycleConfig);
    $store->create('lifecycle',$lifecycleConfig);
    $signal=['confidence'=>0.6,'model_id'=>'model','backup_context'=>['supported'=>true,'context_id'=>'fixture','period_ms'=>500,
        'server_atr'=>'6','local_atr'=>'6','candles'=>[[500,'100','101','95','100','1']],
        'observed'=>[0,'100','101','95','100','1'],'elapsed_ms'=>1000]];
    $book=['symbol'=>'BTC/USD','type'=>'book','time_ms'=>1000,'bids'=>[['97','1']],'asks'=>[['100','0']]];
    $buy=['type'=>'evaluate','lifecycle'=>'m6.1c','symbol'=>'BTC/USD','action'=>'buy','time_ms'=>1000,'expires_at_ms'=>3000,
        'q3bar'=>'1','next_evaluation_ms'=>2000,'intelligence'=>['signal'=>$signal]];
    $review=['time_ms'=>1100,'next_evaluation_ms'=>2100]+$buy;
    $review['intelligence']['signal']['backup_context']['candles'][0][3]='93';
    foreach ([$book,$buy,['time_ms'=>1100,'asks'=>[['102','0']]]+$book,$review,
        ['type'=>'clock','time_ms'=>1200],
        ['type'=>'trade','symbol'=>'BTC/USD','side'=>'sell','price'=>'100','quantity'=>'1','time_ms'=>1250],
        ['type'=>'trade','symbol'=>'BTC/USD','side'=>'sell','price'=>'90','quantity'=>'2','time_ms'=>1300]] as $event) {
        $event['id']='lifecycle-'.($reference->state['sequence']+1);$capture->apply($event);
        if ($event['type']==='evaluate') { $event['intelligence']['signal']['backup_answers']=$session->trace['requests']; }
        $reference->apply($event);$store->apply('lifecycle',$event);$store->compact('lifecycle');
        archiveCheck($store->run('lifecycle')['state']===$reference->state,
            'M6.1C pending replacement, parent gating and fill order survive compaction at step '.$reference->state['sequence']);
    }
    archiveCheck($reference->state['orders']['order-2']['parent']==='order-3'
        && array_keys($reference->state['orders'])===['order-1','order-3','order-2'],
        'Lifecycle fixture actually replaces Main and reorders the retained Backup');
    archiveCheck($store->replay('lifecycle','lifecycle-replay')['matched'],'M6.1C lifecycle replay restores exact order iteration order');

    $store->create('backlog',$config);$state=(new TwoOrderEngine($config))->state;
    for ($i=1;$i<=Archive::BATCH+100;$i++) { $state['orders']['order-'.$i]=['status'=>'cancelled','parent'=>null,'allocations'=>[]]; }
    $q->execute([json_encode($state,JSON_THROW_ON_ERROR),'backlog']);
    $store->compact('backlog');
    archiveCheck(count($store->activeRun('backlog')['state']['orders'])===100,'One maintenance pass moves at most 512 records per state kind');
    $store->compact('backlog');
    archiveCheck($store->run('backlog')['state']===$state && !$store->activeRun('backlog')['state']['orders'],
        'Bounded maintenance passes drain legacy backlog without losing records');
    $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','paper-compact','--data-dir='.$root,'--run=backlog'],
        [1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    archiveCheck(proc_close($process)===0 && (json_decode($output,true)['removed']['orders']??null)===Archive::BATCH+100,
        'CLI maintenance executes one bounded pass on the requested paper run');

    $db->exec("UPDATE archived_events SET payload='Zdamaged' WHERE run_id='current' AND sequence=1");
    archiveReject(fn()=>iterator_to_array($store->events('current')),'Damaged archived event fails export instead of silently dropping history');
    $db->exec("DELETE FROM archived_state WHERE run_id='upgrade' AND kind='orders' AND position=0");
    archiveReject(fn()=>$store->run('upgrade'),'Missing state archive fails a full history read');
    archiveCheck($db->query('PRAGMA integrity_check')->fetchColumn()==='ok','Paper database remains structurally valid');
    echo json_encode(['checks'=>$checks,'network_requests'=>0,'live_orders_submitted'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unset($store,$db,$q);
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()); }rmdir($root);
}
