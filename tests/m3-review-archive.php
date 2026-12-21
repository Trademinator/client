<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Database,HardPoints,Ledger,Paths};
use Trademinator\Client\M3\{InventoryEvidenceError,MovementDecisions,MovementReviews,Numbers,ReviewArchive,TransferReviews};
require_once __DIR__.'/movement-fixture.php';

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }echo 'PASS '.$message.PHP_EOL;
}
function rejects(callable $fn,string $message):void {
    try { $fn(); } catch (Throwable) { check(true,$message);return; }check(false,$message);
}
function countRows(Database $db,string $table,string $account):int {
    $q=$db->pdo()->prepare('SELECT COUNT(*) FROM '.$table.' WHERE account_id=?');$q->execute([$account]);return (int)$q->fetchColumn();
}
function transfer(string $id,string $status='confirmed',string $reason='bitso_user_transfer_route',string $currency='USD'):array {
    $op=['id'=>'deposit:'.$id,'kind'=>'deposit','currency'=>$currency,'amount'=>'10.123456789012345678901234','fees'=>[],
        'timestamp'=>1700000000000];
    $label=['label'=>'user_deposit','status'=>$status,'reason'=>$reason,'evidence'=>[
        'exchange_supports_user_transfers'=>true,'internal_flag'=>false,'peer_route'=>$reason==='bitso_user_transfer_route',
        'counterparty_present'=>false,'external_evidence_present'=>false]];
    return ['complete'=>true,'operations'=>[$op],'transfer_labels'=>[$op['id']=>$label]];
}
function gap(string $account,string $id,string $shortfall='185'):InventoryEvidenceError {
    return new InventoryEvidenceError(['currency'=>'USD','at'=>Numbers::iso(2000),'kind'=>'withdrawal','sequence'=>0,
        'row'=>['account_id'=>$account,'exchange_operation_id'=>$id]],'185',$shortfall,[],[]);
}
function cli(array $args):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($p)) { throw new RuntimeException('CLI unavailable'); }
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];
}
function worker(string $dir,bool $compact):array {
    $packet=['settings'=>['data_dir'=>$dir],'command'=>'valuations.record','owner'=>false,
        'args'=>['time'=>1704000000000,'accounts'=>[]]];
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/m6/visual-worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($p)) { throw new RuntimeException('Worker unavailable'); }
    fwrite($pipes[0],($compact?'1':'0').json_encode($packet));fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($p),$out,$err];
}
$root=sys_get_temp_dir().'/tm-review-archive-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);$archive=new ReviewArchive($db);
    $labels=new TransferReviews($db);$movements=new MovementReviews($db);
    $account=$ledger->createAccount('bitso','History',null,['USD'=>'1000']);
    $market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');$ledger->reconcileAccount($account,['USD'=>'1000']);
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'buy1','side'=>'BUY',
        'quantity'=>'1','filled_quantity'=>'1','remaining_quantity'=>'0','price'=>'100','status'=>'filled','occurred_at'=>'2026-10-15T10:00:00Z']);
    $open=['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'sell1','side'=>'SELL',
        'quantity'=>'0.25','filled_quantity'=>'0','remaining_quantity'=>'0.25','price'=>'120','status'=>'open','occurred_at'=>'2026-10-15T11:00:00Z'];
    $ledger->recordOrder($open);$ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $other=$ledger->createAccount('bitso','Other');$labels->observe($other,transfer('other'));
    for ($i=0;$i<70;++$i) { $labels->observe($account,transfer('confirmed-'.$i)); }
    $labels->observe($account,transfer('pending','pending_confirmation','supported_exchange_without_external_evidence'));
    for ($i=0;$i<40;++$i) { $movements->observeInventoryGap($account,gap($account,'gap-'.$i)); }
    $movements->resolveInventoryGaps($account);
    $movements->observeInventoryGap($account,gap($account,'still-pending'));
    $original=$ledger->accountSnapshot($account,true);$financial=$ledger->accountSnapshot($account);
    $state=$ledger->accountState($account);$confirmed=$labels->confirmed($account,10);$pending=$movements->pending($account);
    $revision=$db->revision($account);
    rejects(fn()=>$db->transaction(function()use($archive,$account):void {
        $archive->compact($account);throw new RuntimeException('rollback');
    }),'outer rollback undoes nested review archival');
    check(countRows($db,'transfer_label_archive',$account)===0 && $ledger->accountSnapshot($account,true)===$original,
        'outer rollback retains exact original evidence');
    $db->pdo()->exec("CREATE TEMP TRIGGER fail_move BEFORE DELETE ON movement_reviews BEGIN SELECT RAISE(ABORT,'failure'); END");
    rejects(fn()=>$archive->compact($account),'failure in movement batch rolls back earlier transfer moves');
    check(countRows($db,'transfer_label_archive',$account)===0 && countRows($db,'movement_review_archive',$account)===0
        && $ledger->accountSnapshot($account,true)===$original,'failed batch leaves no lost or duplicate review');
    $db->pdo()->exec('DROP TRIGGER fail_move');
    check($archive->compact($account)===['transfer_labels'=>32,'movement_reviews'=>32],'one pass moves at most 32 records per table');
    check(countRows($db,'transfer_labels',$account)===39 && countRows($db,'movement_reviews',$account)===9,'active working sets shrink by the bounded batch');
    check(countRows($db,'transfer_labels',$other)===1 && countRows($db,'transfer_label_archive',$other)===0,'account-scoped maintenance isolates other accounts');
    check($ledger->accountSnapshot($account,true)===$original && $labels->confirmed($account,10)===$confirmed,'logical history and bounded confirmed reports are unchanged');
    check($archive->compact($account)===['transfer_labels'=>32,'movement_reviews'=>8]
        && $archive->compact($account)===['transfer_labels'=>6,'movement_reviews'=>0]
        && array_sum($archive->compact($account))===0,'bounded passes drain the backlog and idle pass is empty');
    check($labels->pending($account)['count']===1 && $movements->pending($account)===$pending,'pending counts remain fresh after compaction');
    check($db->revision($account)===$revision && $ledger->accountSnapshot($account)===$financial && $ledger->accountState($account)===$state,
        'archival preserves balances, lots, revisions and financial readiness');
    $labels->observe($account,transfer('confirmed-0'));
    $labels->observe($account,transfer('confirmed-0','pending_confirmation','supported_exchange_without_external_evidence'));
    check($ledger->accountSnapshot($account,true)===$original && countRows($db,'transfer_labels',$account)===1,
        'repeated or weaker evidence does not reactivate or downgrade a confirmed transfer');
    $bad=transfer('confirmed-0');$bad['operations'][0]['amount']='11';
    rejects(fn()=>$labels->observe($account,$bad),'archived transfer fingerprint still rejects changed financial evidence');
    $bad=transfer('confirmed-0');$bad['operations'][0]['fees']=[['currency'=>'USD','amount'=>'1']];
    rejects(fn()=>$labels->observe($account,$bad),'archived transfer fingerprint still rejects changed fees');
    check($ledger->accountSnapshot($account,true)===$original,'failed observations leave archive unchanged');

    $oldGap=$archive->movement($account,hash('sha256',Numbers::json([$account,'inventory_shortfall',gap($account,'gap-0')->diagnostic['outflow_ref'],'USD'])));
    $db->pdo()->exec("CREATE TEMP TRIGGER fail_reactivation BEFORE UPDATE ON movement_reviews BEGIN SELECT RAISE(ABORT,'failure'); END");
    rejects(fn()=>$movements->observeInventoryGap($account,gap($account,'gap-0','100')),'reactivation update failure rolls back the move');
    check($archive->movement($account,$oldGap['id'])===$oldGap && countRows($db,'movement_review_archive',$account)===40,
        'failed reactivation retains original archived gap');$db->pdo()->exec('DROP TRIGGER fail_reactivation');
    $reopened=$movements->observeInventoryGap($account,gap($account,'gap-0','100'));
    $newGap=$archive->movement($account,$oldGap['id']);
    check($reopened['changed'] && $movements->pending($account)['count']===2 && $newGap['status']==='pending_confirmation'
        && $newGap['amount']==='100' && $newGap['first_observed_at']===$oldGap['first_observed_at'],
        'recurring shortfall reopens original identity and retains its first observation');
    check(countRows($db,'movement_review_archive',$account)===39 && !$movements->observeInventoryGap($account,gap($account,'gap-0','100'))['changed'],
        'reactivation removes archive copy and repeated observation stays idempotent');
    $ledger->restoreAccountSnapshot($original);
    check($archive->movement($account,$oldGap['id'])['status']==='pending_confirmation','older resolved snapshot cannot hide a newly reopened gap');
    $movements->resolveInventoryGaps($account);$archive->compact($account);

    $ndax=$ledger->createAccount('ndax','Receipts');
    $ticket=transfer('ticket','pending_confirmation','supported_exchange_without_external_evidence','CAD');
    $labels->observe($ndax,$ticket);$oldTicket=$ledger->accountSnapshot($ndax,true);
    $native=$ticket;$native['transfer_labels']=[];$native['ndax_cad_tickets']=['deposit:ticket'=>true];
    $labels->observe($ndax,$native);check($archive->compact($ndax)['transfer_labels']===1,'superseded NDAX ticket is archived');
    $retired=$archive->transfer($ndax,'deposit:ticket');$labels->observe($ndax,$native);
    check($archive->transfer($ndax,'deposit:ticket')===$retired && countRows($db,'transfer_labels',$ndax)===0,'unchanged native ticket stays archived');
    $ledger->restoreAccountSnapshot($oldTicket);
    check($labels->pending($ndax)['count']===0,'current archived supersession survives an older pending snapshot');$archive->compact($ndax);
    $late=$ticket;$late['transfer_labels']['deposit:ticket']['reason']='ndax_transfer_reference';
    $db->pdo()->exec("CREATE TEMP TRIGGER fail_transfer_reactivation BEFORE UPDATE ON transfer_labels BEGIN SELECT RAISE(ABORT,'failure'); END");
    rejects(fn()=>$labels->observe($ndax,$late),'failed late-evidence update rolls back transfer reactivation');
    check(countRows($db,'transfer_labels',$ndax)===0 && $archive->transfer($ndax,'deposit:ticket')===$retired,'failed transfer reactivation retains archive evidence');
    $db->pdo()->exec('DROP TRIGGER fail_transfer_reactivation');$labels->observe($ndax,$late);
    check($labels->pending($ndax)['count']===1 && countRows($db,'transfer_label_archive',$ndax)===0,
        'late NDAX routing evidence reactivates an archived superseded label');
    check($archive->transfer($ndax,'deposit:ticket')['first_observed_at']===$retired['first_observed_at'],'NDAX reactivation preserves first observation');
    $receipt=transfer('ndax-transfer:receipt','pending_confirmation','ndax_transfer_reference','CAD');$labels->observe($ndax,$receipt);
    $beforeAck=$ledger->accountSnapshot($ndax,true);$row=$archive->transfer($ndax,'deposit:ndax-transfer:receipt');
    $labels->acknowledgeNdax($ndax,$row['id']);$archive->compact($ndax);$explained=$archive->transfer($ndax,'deposit:ndax-transfer:receipt');
    $labels->observe($ndax,$receipt);
    check($archive->transfer($ndax,'deposit:ndax-transfer:receipt')===$explained && $explained['status']==='explained',
        'archived human acknowledgment survives repeated observation');
    $ledger->restoreAccountSnapshot($beforeAck);
    check($archive->transfer($ndax,'deposit:ndax-transfer:receipt')===$explained,'archived acknowledgment outranks older pending recovery evidence');

    $kraken=$ledger->createAccount('kraken','Decisions');$decisions=new MovementDecisions($db);$batch=rawBatch($kraken);
    $proposals=$decisions->prepare($kraken,$batch,true)['movement_proposals'];
    foreach ($proposals as $i=>$proposal) {
        $action=$i===0?'reject':'confirm';$decisions->decide($kraken,$batch,$action,$proposal[$action.'_token'],'reviewed');
    }
    $decisionHistory=$decisions->history($kraken,true);$decisionSnapshot=$ledger->accountSnapshot($kraken,true);
    check(array_sum($archive->compact($kraken))===0 && $ledger->accountSnapshot($kraken,true)===$decisionSnapshot,
        'confirmed and rejected multi-posting operator decisions remain active');
    check($decisions->history($kraken,true)===$decisionHistory && $movements->pending($kraken)['count']>0,
        'operator audit and rejected readiness blockers remain available');
    // A malformed superseded operator record must not be silently archived either.
    rejects(fn()=>$db->transaction(function()use($db,$archive,$kraken):void {
        $db->pdo()->prepare("UPDATE movement_reviews SET status='superseded' WHERE account_id=?")->execute([$kraken]);
        check(array_sum($archive->compact($kraken))===0,'exchange_event evidence excludes even a superseded operator record');
        throw new RuntimeException('test rollback');
    }),'operator exclusion test rolls back its temporary state');
    // Archived machine observations retain financial conflict checks and can reopen as rejected.
    $leg=['source_ref'=>hash('sha256','machine-leg'),'kind'=>'transfer','direction'=>'in','currency'=>'BSV','amount'=>'3.14','timestamp'=>1542584500000];
    $machine=['complete'=>true,'unclassified_movements'=>[$leg]];$movements->observeLedgerMovements($kraken,$machine);
    $db->pdo()->prepare("UPDATE movement_reviews SET status='superseded' WHERE account_id=? AND source_ref=?")->execute([$kraken,$leg['source_ref']]);
    check($archive->compact($kraken)['movement_reviews']===1,'superseded non-decision machine review is eligible');
    $machineRow=$archive->ledgerMovements($kraken,$leg['source_ref'])[0];
    $bad=$machine;$bad['unclassified_movements'][0]['amount']='3.15';
    rejects(fn()=>$movements->observeLedgerMovements($kraken,$bad),'archived machine review rejects conflicting amounts');
    $machineResult=$movements->observeLedgerMovements($kraken,$machine)[0];
    check($machineResult['status']==='rejected' && $machineResult['changed'] && countRows($db,'movement_review_archive',$kraken)===0,
        'reobserved unknown ledger posting reopens as an active rejected blocker');
    check($archive->ledgerMovements($kraken,$leg['source_ref'])[0]['first_observed_at']===$machineRow['first_observed_at'],
        'machine review reactivation preserves first observation');

    $archive->compact($ndax);while(array_sum($archive->compact($account))>0) {}
    $full=$ledger->accountSnapshot($account,true);
    $copy=new Database(':memory:');$copyLedger=new Ledger($copy);$copyLedger->restoreAccountSnapshot($full);
    check($copyLedger->accountSnapshot($account,true)===$full,'fresh recovery reconstructs complete active and archived review history');
    $older=$full;$older['transfer_labels'][0]['amount']='9';
    rejects(fn()=>$ledger->restoreAccountSnapshot($older),'recovery rejects financial conflicts with archived labels');
    check($ledger->accountSnapshot($account,true)===$full,'conflicting restore rolls back account and both review stores');
    $financialOnly=$ledger->accountSnapshot($account);$ledger->restoreAccountSnapshot($financialOnly);
    check($ledger->accountSnapshot($account,true)===$full,'financial-only snapshot preserves current archived reviews');
    while(array_sum($archive->compact($account))>0) {}
    $ledger->recordOrder(array_replace($open,['status'=>'cancelled']));
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $hard=new HardPoints($db,$root);$point=$hard->createT0($account,true);$verified=$hard->verify($account,$point['id']);
    check($verified['snapshot']['transfer_labels']===$full['transfer_labels'] && $verified['snapshot']['movement_reviews']===$full['movement_reviews'],
        'hard-point capture includes compressed review history');
    $archiveFile=$point['path'].'/archive.sqlite';$hash=hash_file('sha256',$archiveFile);
    $hard->restore($account,$point['id'],true);
    check($ledger->accountSnapshot($account,true)['transfer_labels']===$full['transfer_labels'] && hash_file('sha256',$archiveFile)===$hash,
        'hard-point recovery retains review history without modifying immutable archives');
    while(array_sum($archive->compact($account))>0) {}
    $payload=$db->pdo()->query('SELECT SUM(length(payload)) FROM transfer_label_archive')->fetchColumn();
    if (function_exists('gzdeflate')) { check($payload<strlen(json_encode($full['transfer_labels'])),'compressed storage reduces review payload bytes'); }
    $q=$db->pdo()->prepare('SELECT id,payload FROM transfer_label_archive WHERE account_id=? LIMIT 1');$q->execute([$account]);$saved=$q->fetch();$q->closeCursor();
    $db->pdo()->prepare('UPDATE transfer_label_archive SET payload=? WHERE id=?')->execute(['Jbroken',$saved['id']]);
    rejects(fn()=>$ledger->accountSnapshot($account,true),'damaged archived evidence fails closed during recovery reads');
    $q=$db->pdo()->prepare('UPDATE transfer_label_archive SET payload=? WHERE id=?');$q->bindValue(1,$saved['payload'],PDO::PARAM_LOB);$q->bindValue(2,$saved['id']);$q->execute();
    check($ledger->accountSnapshot($account,true)['transfer_labels']===$full['transfer_labels'],'repair restores exact original archive evidence');

    $big=$ledger->createAccount('bitso','Byte limit');
    for($i=0;$i<3;++$i) { $labels->observe($big,transfer('big-'.$i)); }
    $q=$db->pdo()->prepare('UPDATE transfer_labels SET evidence_json=? WHERE account_id=?');
    $q->execute([json_encode(['padding'=>str_repeat('x',2300000)]),$big]);
    check($archive->compact($big)['transfer_labels']===1,'byte budget stops a batch before a second large record');
    $q->execute([json_encode(['padding'=>str_repeat('x',ReviewArchive::BYTES+1)]),$big]);
    check($archive->compact($big)['transfer_labels']===1,'one oversized first record moves alone without being discarded');
    check(count(ReviewArchive::history($db->pdo(),'transfer_labels',$big))===3,'large records remain losslessly recoverable');
    $db->pdo()->prepare('DELETE FROM exchange_accounts WHERE id=?')->execute([$big]);
    check(countRows($db,'transfer_label_archive',$big)===0,'account removal cascades to archived records');
    $plan=$db->pdo()->query('EXPLAIN QUERY PLAN SELECT id FROM movement_reviews WHERE '.ReviewArchive::MOVEMENTS.' ORDER BY account_id,id LIMIT 32')->fetchAll();
    check(str_contains(json_encode($plan),'movement_reviews_archivable') && !str_contains(json_encode($plan),'TEMP B-TREE'),
        'global maintenance uses eligible-record index without sorting full history');
    $plan=$db->pdo()->query('EXPLAIN QUERY PLAN SELECT id FROM transfer_labels WHERE '.ReviewArchive::TRANSFERS.' ORDER BY account_id,id LIMIT 32')->fetchAll();
    check(str_contains(json_encode($plan),'transfer_labels_archivable') && !str_contains(json_encode($plan),'TEMP B-TREE'),
        'transfer maintenance scans only the eligible-record index');
    check($db->integrityCheck()['ok'],'all review moves preserve database integrity');
    $config=new Config(['data_dir'=>$root]);$lock=(new Paths($config))->acquireLock();
    try { [$code]=cli(['review-compact','--data-dir='.$root]);check($code!==0,'manual maintenance respects the daemon lock'); }
    finally { flock($lock,LOCK_UN);fclose($lock); }
    [$code,$out,$err]=cli(['review-compact','--data-dir='.$root,'--account='.$other]);
    check($code===0 && json_decode($out,true)['archived']['transfer_labels']===1,'manual command runs one account-scoped batch: '.$err);
    [$code]=cli(['review-compact','--data-dir='.$root,'--account=missing']);check($code!==0,'manual command rejects unknown accounts');
    $labels->observe($other,transfer('worker'));
    [$code,$out,$err]=worker($root,false);
    check($code===0 && $out==='' && countRows($db,'transfer_labels',$other)===1,'ordinary valuation work skips review compaction: '.$out.$err);
    Paths::atomicStatusJson($root.'/background-budget.json',['at'=>time(),'level'=>'reduced','budget'=>1]);
    [$code,$out,$err]=worker($root,true);
    check($code===0 && $out==='' && countRows($db,'transfer_labels',$other)===1,'resource pressure defers review maintenance');
    unlink($root.'/background-budget.json');
    [$code,$out,$err]=worker($root,true);
    check($code===0 && $out==='' && countRows($db,'transfer_labels',$other)===0 && countRows($db,'transfer_label_archive',$other)===2,
        'existing background maintenance worker archives eligible reviews: '.$out.$err);
    check(ReviewArchive::maintain($root.'/absent')===[] && !is_dir($root.'/absent'),'maintenance does not create a missing ledger');
    $beforeRestart=$ledger->accountSnapshot($account,true);unset($ledger,$labels,$movements,$archive,$hard,$decisions,$db);gc_collect_cycles();
    $db=new Database($root.'/client.sqlite');
    check((new Ledger($db))->accountSnapshot($account,true)===$beforeRestart,'restart preserves logical review history');
} finally {
    unset($db,$copy,$copyLedger);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m3-review-archive','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
