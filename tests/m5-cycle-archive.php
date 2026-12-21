<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Paths};
use Trademinator\Client\M5\{CycleArchive,Journal};

$checks=0;
function check(bool $ok,string $label):void { global $checks;++$checks;if (!$ok) { throw new RuntimeException($label); }echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $fn,string $label):void { try { $fn(); } catch(Throwable) { check(true,$label);return; }check(false,$label); }
function raw(string $file):PDO { return new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); }
function allEvents(PDO $db):array {
    $rows=$db->query('SELECT * FROM market_cycle_events ORDER BY sequence')->fetchAll();
    foreach ($db->query('SELECT * FROM cycle_event_archives ORDER BY id') as $block) { array_push($rows,...CycleArchive::unpack($block)); }
    usort($rows,fn($a,$b)=>$a['sequence']<=>$b['sequence']);return $rows;
}
function snapshot(PDO $db):array {
    $all=[];foreach (['market_cycles','market_cycle_events','managed_orders','clustered_backups','cycle_archive_state','cycle_event_orders','cycle_event_archives','cycle_archive_orders'] as $table) {
        $all[$table]=$db->query('SELECT * FROM '.$table)->fetchAll();
    }return $all;
}
function insert(PDO $db,array $row):void {
    $db->prepare('INSERT INTO market_cycle_events('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
}
function cli(string $root):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','cycle-compact','--data-dir='.$root],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($p),$out,$err];
}
$root=sys_get_temp_dir().'/tm-cycle-'.bin2hex(random_bytes(5));Backup::ensureDirectory($root);
try {
    $j=new Journal($root.'/live');$db=raw($root.'/live/live-orders.sqlite');
    $m=['account_id'=>'account-a','exchange'=>'bitso','symbol'=>'BTC/USD'];$other=['account_id'=>'account-b']+$m;
    $j->remember($m,'main',['role'=>'main','side'=>'buy','price'=>'10'],null,'client-main',99999);
    $j->remember($m,'backup',['role'=>'backup','side'=>'buy','price'=>'9'],'main','client-backup',99999);
    $j->cluster($m,'backup',true);$identity=$j->identity($m,'backup');$original=[];
    for ($slot=1;$slot<=12;++$slot) {
        foreach (['reconciling','submitting_backup','awaiting_evaluation'] as $phase) {
            $j->mark($m,$slot,$phase,['main','backup'],$slot*100);
            $original[]=$db->query('SELECT * FROM market_cycle_events ORDER BY sequence DESC LIMIT 1')->fetch();
        }
    }
    check(allEvents($db)===$original,'every original sequence, scope, slot, phase, order list and timestamp survives exactly');
    check((int)$db->query('SELECT COUNT(*) FROM market_cycle_events')->fetchColumn()===3,'automatic archival retains every event in the current cycle');
    check($j->identity($m,'backup')===$identity && $j->cluster($m,'backup'),'Main/Backup relationships, expiry and cluster identities remain unchanged');
    $timeline=CycleArchive::timeline($db,$m,'main');$summary=CycleArchive::summary($db,$m,'main');
    check(count($timeline)===36 && $summary['events']===36 && $summary['bytes']===array_sum(array_map(fn($e)=>strlen(json_encode($e))+1,$timeline)),
        'indexed timeline summaries match all active and archived events');
    check(CycleArchive::timeline($db,$other,'main')===[] && CycleArchive::timeline($db,['symbol'=>'ETH/USD']+$m,'main')===[],
        'timeline lookup isolates account and symbol even when order IDs are reused');
    $j->mark($m,13,'submitting_backup',['main'],1300);$j->mark($m,13,'uncertain',['main'],1301);
    $state=$j->state($m);$j->compact();
    check($j->backupInterrupted($m,13) && $j->state($m)===$state,'interrupted Backup evidence survives compaction unchanged');
    $j->mark($m,14,'complete',[],1400);$j->mark($m,15,'reconciled',[],1500);$j->mark($m,16,'complete',[],1600);
    $j->compact();
    check((int)$db->query('SELECT COUNT(*) FROM market_cycle_events WHERE slot=13')->fetchColumn()===2
        && (int)$db->query('SELECT COUNT(*) FROM market_cycle_events WHERE slot=15')->fetchColumn()===1,
        'older unresolved cycles remain active even when a newer slot exists');
    check($j->backupInterrupted($m,13),'older unresolved Backup evidence remains usable for diagnosis');
    $j->mark($other,1,'uncertain',['main'],1700);
    rejects(fn()=>$j->assertNoSharedUncertain(['symbol'=>'ETH/USD']+$other),'archival cannot clear the shared-currency uncertainty fence');

    $before=snapshot($db);
    $db->exec("CREATE TRIGGER fail_archive_delete BEFORE DELETE ON market_cycle_events BEGIN SELECT RAISE(ABORT,'delete failure'); END");
    rejects(fn()=>$j->mark($m,17,'reconciled',[],1800),'a failed archive move aborts the new cycle mark');
    check(snapshot($db)===$before,'archive insertion, indexes, current cycle and new event roll back together');
    $db->exec('DROP TRIGGER fail_archive_delete');
    $j->mark($m,17,'reconciled',[],1800);
    check($db->query('PRAGMA integrity_check')->fetchColumn()==='ok','journal integrity survives failed and successful moves');

    // Recreate a legacy backlog, then reopen through the additive schema migration.
    $rows=allEvents($db);unset($j);
    $db->beginTransaction();$db->exec('DELETE FROM market_cycle_events');foreach ($rows as $row) { insert($db,$row); }
    foreach (['cycle_event_orders','cycle_archive_orders','cycle_event_archives','cycle_archive_state'] as $table) { $db->exec('DROP TABLE '.$table); }
    $db->exec('DROP INDEX market_cycle_events_scope; PRAGMA user_version=0');$db->commit();
    check(CycleArchive::timeline($db,$m,'backup')===array_values(array_filter($timeline,fn($e)=>$e['time_ms']<=1200)),
        'read-only legacy timeline lookup remains complete before migration');
    $j=new Journal($root.'/live');check((int)$db->query('PRAGMA user_version')->fetchColumn()===2,'existing journal gains the archive schema without changing current-cycle state');
    check((int)$db->query('SELECT COUNT(*) FROM cycle_event_orders')->fetchColumn()===0,'schema migration does not eagerly backfill the entire history');
    $expected=CycleArchive::timeline($db,$m,'main');$reader=raw($root.'/live/live-orders.sqlite');$reader->beginTransaction();
    check(CycleArchive::timeline($reader,$m,'main')===$expected,'a reader can start before legacy compaction');
    $result=$j->compact();
    check($result['indexed']<=64 && $result['archived']<=64 && $result['archived']>0,'both backfill and archival respect their row budgets');
    check(CycleArchive::timeline($reader,$m,'main')===$expected,'a concurrent reader sees one consistent pre-compaction snapshot');
    $reader->rollBack();
    check(CycleArchive::timeline($reader,$m,'main')===$expected && allEvents($db)===$rows,'subsequent readers see the identical complete history after the atomic move');
    $stable=snapshot($db);$result=$j->compact();
    check($result===['indexed'=>0,'archived'=>0] && snapshot($db)===$stable,'idle maintenance is idempotent');

    // A long legacy record is valid JSON. Preserve all its bytes, including whitespace.
    $bytesJournal=new Journal($root.'/bytes/live');$bytesDb=raw($root.'/bytes/live/live-orders.sqlite');
    $bytesJournal->mark($m,9,'complete',[],9000);
    $large=$m+['slot'=>1,'phase'=>'complete','exchange_ids'=>'["large"]'.str_repeat(' ',2200000),'updated_at_ms'=>1];
    insert($bytesDb,$large);insert($bytesDb,$large);
    $pass=$bytesJournal->compact();check($pass===['indexed'=>1,'archived'=>1],'byte budget stops before adding a second large record');
    $bytesJournal->compact();$large['slot']=2;$large['exchange_ids']='["oversize"]'.str_repeat(' ',4300000);insert($bytesDb,$large);
    $pass=$bytesJournal->compact();
    check($pass===['indexed'=>1,'archived'=>1] && count(CycleArchive::timeline($bytesDb,$m,'oversize'))===1,
        'one oversized first record makes progress without truncation');
    $rows=allEvents($bytesDb);check($rows[array_key_last($rows)]['exchange_ids']===$large['exchange_ids'],'oversized records round-trip byte for byte');

    // A multi-batch backlog uses the same cutoff and cannot rewind/reuse archived sequences.
    for ($i=0;$i<150;++$i) { insert($db,$m+['slot'=>0,'phase'=>'complete','exchange_ids'=>'["legacy"]','updated_at_ms'=>$i]); }
    insert($db,['account_id'=>'orphan']+$m+['slot'=>0,'phase'=>'complete','exchange_ids'=>'["orphan"]','updated_at_ms'=>0]);
    $all=allEvents($db);$total=0;$passes=0;
    do {
        $p=$j->compact();check($p['indexed']<=64 && $p['archived']<=64,'backlog pass is bounded');$total+=$p['archived'];++$passes;
        check(count(CycleArchive::timeline($db,$m,'legacy'))===150 && CycleArchive::summary($db,$m,'legacy')['events']===150,
            'partial index backfill and archival preserve complete timelines without duplicate events');
    }
    while ($p['indexed'] || $p['archived']);
    check($total===150 && $passes===4 && allEvents($db)===$all,'multiple passes preserve every event without duplicates');
    check((int)$db->query("SELECT COUNT(*) FROM market_cycle_events WHERE account_id='orphan'")->fetchColumn()===1,'events without a current market-cycle record remain active for review');
    $max=max(array_column($all,'sequence'));$j->mark($m,18,'complete',[],1900);
    check((int)$db->query('SELECT MAX(sequence) FROM market_cycle_events')->fetchColumn()>$max,'SQLite AUTOINCREMENT never reuses archived event sequences');
    $latest=$j->state($m);unset($j);$j=new Journal($root.'/live');
    check($j->state($m)===$latest && $j->backupInterrupted($m,13),'restart preserves current state and unresolved recovery evidence');
    [$exit,$out,$err]=cli($root);check($exit===0 && isset(json_decode($out,true)['archived']),'offline command reports bounded maintenance: '.$err);
    $paths=new Paths(new Config(['data_dir'=>$root]));$lock=$paths->acquireLock();
    try { [$exit]=cli($root);check($exit!==0,'offline command respects the daemon lock'); } finally { flock($lock,LOCK_UN);fclose($lock); }
    [$exit,$out]=cli($root.'/empty');check($exit===0 && !is_file($root.'/empty/live/live-orders.sqlite'),'maintenance does not invent a live journal for a paper-only instance');
} finally {
    unset($j,$db,$reader,$bytesJournal,$bytesDb);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m5-cycle-archive','checks'=>$checks,'status'=>'passed','network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
