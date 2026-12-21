<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,CheckpointArchive,Config,Database,HardPoints,Ledger,Paths};

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;++$checks;if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS '.$message.PHP_EOL;
}
function rejects(callable $fn,string $message):void {
    try { $fn(); } catch (Throwable) { check(true,$message);return; }
    check(false,$message);
}
function countRows(Database $db,string $table,string $account):int {
    $q=$db->pdo()->prepare('SELECT COUNT(*) FROM '.$table.' WHERE account_id=?');$q->execute([$account]);return (int)$q->fetchColumn();
}
// Recreate a pre-upgrade backlog from independently captured original checkpoint rows.
function materialize(Database $db,string $account,array $rows):void {
    $db->transaction(function()use($db,$account,$rows):void {
        foreach (['checkpoints','checkpoint_archive'] as $table) {
            $db->pdo()->prepare('DELETE FROM '.$table.' WHERE account_id=?')->execute([$account]);
        }
        foreach ($rows as $row) {
            $db->pdo()->prepare('INSERT INTO checkpoints('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
        }
    });
}
function runCli(array $args):array {
    $p=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($p)) { throw new RuntimeException('Could not start CLI.'); }
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];
}

$root=sys_get_temp_dir().'/tm-checkpoint-archive-'.bin2hex(random_bytes(6));Backup::ensureDirectory($root);
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);$archive=new CheckpointArchive($db);
    $account=$ledger->createAccount('fixture','Archive fixture',null,['USD'=>'1000']);
    $market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $otherMarket=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $other=$ledger->createAccount('fixture','Other account',null,['USD'=>'50']);
    $om=$ledger->registerMarket($other,'BTC/USD','BTC','USD');$ledger->reconcileAccount($other,['USD'=>'50']);$ledger->createCheckpoint($om);
    $otherBefore=$ledger->accountSnapshot($other);
    $ledger->reconcileAccount($account,['USD'=>'1000']);$ledger->createCheckpoint($otherMarket);
    $hard=new HardPoints($db,$root);$t0=$hard->createT0($account,true);
    $original=[];
    $remember=function(string $id)use($db,&$original):void {
        $q=$db->pdo()->prepare('SELECT * FROM checkpoints WHERE id=?');$q->execute([$id]);$original[]=$q->fetch(PDO::FETCH_ASSOC);
    };
    // T0 changes revisions; collect every original physical row before it is archived.
    $q=$db->pdo()->prepare('SELECT * FROM checkpoints WHERE account_id=?');$q->execute([$account]);$original=$q->fetchAll(PDO::FETCH_ASSOC);
    $remember($ledger->createCheckpoint($market));
    for ($i=1;$i<=72;++$i) {
        $ledger->recordOperation(['account_id'=>$account,'market_id'=>$market,'exchange_operation_id'=>'deposit-'.$i,
            'kind'=>'deposit','currency'=>'BTC','amount'=>'1','price_basis'=>'10','occurred_at'=>'2026-01-01T00:00:00Z']);
        $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
        $remember($ledger->createCheckpoint($market));
    }
    usort($original,fn($a,$b)=>strcmp($a['id'],$b['id']));
    check($ledger->checkpointHistory($account)===$original,'all original IDs, timestamps, state, wallet and reconstruction references survive exactly');
    check(countRows($db,'checkpoints',$account)===2 && countRows($db,'checkpoint_archive',$account)===72,'automatic compaction keeps each market latest checkpoint active');
    check($ledger->accountSnapshot($other)===$otherBefore,'compaction leaves other accounts unchanged');
    $snapshot=$ledger->accountSnapshot($account);$state=$ledger->accountState($account);$revision=$db->revision($account);
    check($ledger->createCheckpoint($market)===null && countRows($db,'checkpoint_archive',$account)===72,'idle checkpoint creation does no archive work');
    $latest=$ledger->marketState($market)['checkpoint_id'];
    $reader=new Database($root.'/client.sqlite',true);$readLedger=new Ledger($reader);
    check($readLedger->checkpointHistory($account)===$original && $readLedger->marketState($market)['checkpoint_id']===$latest,'read-only observers see complete history and the current checkpoint');
    if (function_exists('gzdeflate')) {
        $rawBytes=array_sum(array_map(fn($row)=>strlen(json_encode($row,JSON_THROW_ON_ERROR)),$original));
        $bytes=(int)$db->pdo()->query('SELECT SUM(length(payload)) FROM checkpoint_archive')->fetchColumn();
        check($bytes<$rawBytes/2,'representative repeated checkpoint state compresses to less than half its original size');
    }
    materialize($db,$account,$original);
    $proposal=$hard->proposeT1($account);
    check($proposal['eligible'],'backlog remains eligible for a hard-point proposal');
    rejects(fn()=>$db->transaction(function()use($archive,$account):void {
        $archive->compact($account);throw new RuntimeException('rollback');
    }),'outer transaction rolls back a successful nested compaction');
    check(countRows($db,'checkpoint_archive',$account)===0 && $ledger->accountSnapshot($account)===$snapshot,'rollback leaves the original checkpoint storage and logical snapshot intact');
    $db->pdo()->exec("CREATE TEMP TRIGGER fail_checkpoint_delete BEFORE DELETE ON checkpoints BEGIN SELECT RAISE(ABORT,'injected delete failure'); END");
    rejects(fn()=>$archive->compact($account),'a failure after archive insertion aborts the move');
    check(countRows($db,'checkpoint_archive',$account)===0 && $ledger->checkpointHistory($account)===$original,'failed move leaves neither duplicates nor missing checkpoints');
    $db->pdo()->exec('DROP TRIGGER fail_checkpoint_delete');
    check($archive->compact($account)===32 && countRows($db,'checkpoints',$account)===count($original)-32,'one maintenance pass respects its row budget');
    check($hard->proposeT1($account)['token']===$proposal['token'] && $db->revision($account)===$revision,'physical compaction does not invalidate financial revisions or an unchanged approval token');
    check($ledger->accountState($account)===$state && $ledger->accountSnapshot($account)===$snapshot,'balances, lots, readiness and snapshot digest are representation independent');
    $moved=[];do { $moved[]=$archive->compact($account); } while (end($moved)>0);
    check($moved===[32,8,0] && $ledger->checkpointHistory($account)===$original,'successive bounded passes drain the backlog without losing history');

    // The byte budget is independent of row count; a single oversized valid row must make progress.
    $big=array_slice(array_values(array_filter($original,fn($row)=>$row['market_id']===$market)),0,3);
    foreach ($big as &$row) { $row['state_json']=json_encode(['padding'=>str_repeat('x',2300000)]); }unset($row);
    materialize($db,$account,$big);
    check($archive->compact($account,$market)===1,'one pass stops before a second payload would exceed the byte budget');
    foreach ($big as &$row) { if ($row['market_id']===$market) { $row['state_json']=json_encode(['padding'=>str_repeat('x',4300000)]); } }unset($row);
    materialize($db,$account,$big);
    check($archive->compact($account,$market)===1,'an oversized first checkpoint moves alone instead of being stranded');
    unset($big);materialize($db,$account,$original);

    // The command uses the existing offline lock, validates the account and moves only one batch.
    [$exit,$out,$err]=runCli(['checkpoint-compact','--account='.$account,'--data-dir='.$root]);
    check($exit===0 && json_decode($out,true,512,JSON_THROW_ON_ERROR)['archived']===32,'offline CLI compacts one bounded batch: '.$err);
    [$exit]=runCli(['checkpoint-compact','--account=missing','--data-dir='.$root]);check($exit!==0,'offline CLI rejects an unknown account');
    $paths=new Paths(new Config(['data_dir'=>$root]));$lock=$paths->acquireLock();
    try { [$exit]=runCli(['checkpoint-compact','--account='.$account,'--data-dir='.$root]);check($exit!==0,'maintenance cannot run while the daemon lock is held'); }
    finally { flock($lock,LOCK_UN);fclose($lock); }

    // Restore imports the legacy logical snapshot format, then performs only one bounded pass.
    $fresh=new Database($root.'/fresh/client.sqlite');$restored=new Ledger($fresh);$restored->restoreAccountSnapshot($snapshot);
    check($restored->accountSnapshot($account)===$snapshot && countRows($fresh,'checkpoint_archive',$account)===32,'snapshot restore preserves all history and bounds its initial compaction');
    $restored->restoreAccountSnapshot($snapshot);
    check($restored->checkpointHistory($account)===$original && $fresh->integrityCheck()['ok'],'repeated account replacement cascades old archives without duplicates');

    // A cached financial projection must never freeze readiness or checkpoint identity.
    $readLedger->accountState($account);
    $db->pdo()->prepare('UPDATE exchange_accounts SET reconciled_revision=NULL WHERE id=?')->execute([$account]);
    check(!$readLedger->accountState($account)['reconciled'] && !$hard->proposeT1($account)['eligible'],'readiness and T1 eligibility see reconciliation changes without a financial revision');
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $op=['account_id'=>$account,'market_id'=>$market,'exchange_operation_id'=>'new-deposit','kind'=>'deposit','currency'=>'BTC','amount'=>'1','price_basis'=>'11'];
    $ledger->recordOperation($op);
    check(!$readLedger->marketState($market)['checkpoint_current'] && !$readLedger->accountState($account)['reconciled'],'new financial activity makes the checkpoint and reconciliation stale');
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));$new=$ledger->createCheckpoint($market);
    check($new!==$latest && $readLedger->marketState($market)['checkpoint_id']===$new && $readLedger->accountState($account)['reconciled'],'a live observer immediately sees a new checkpoint and reconciliation');
    $before=$ledger->accountSnapshot($account);
    rejects(fn()=>$db->transaction(function()use($ledger,$account,$market,$op):void {
        $op['exchange_operation_id']='rolled-back-deposit';$ledger->recordOperation($op);
        $ledger->reconcileAccount($account,$ledger->expectedBalances($account));$ledger->createCheckpoint($market);
        throw new RuntimeException('rollback new checkpoint and archive');
    }),'new financial activity, checkpoint and compaction share the same rollback');
    check($ledger->accountSnapshot($account)===$before,'rolled-back checkpoint creation preserves previous history');

    // History corruption is surfaced on historical reads; readiness does not inflate old payloads.
    rejects(fn()=>$db->transaction(function()use($db,$ledger,$account,$market,$new):void {
        $db->pdo()->prepare("UPDATE checkpoint_archive SET payload=X'00' WHERE account_id=?")->execute([$account]);
        check($ledger->marketState($market)['checkpoint_id']===$new,'current checkpoint checks do not scan archived payloads');
        rejects(fn()=>$ledger->accountSnapshot($account),'damaged archived history prevents a silently incomplete snapshot');
        throw new RuntimeException('rollback corruption probe');
    }),'corruption probe can be rolled back');
    check($ledger->accountSnapshot($account)===$before,'corruption probe rollback restores complete history');
    // Representation changes during archival must not look like a financial race.
    $original=$ledger->checkpointHistory($account);materialize($db,$account,$original);
    $proposal=$hard->proposeT1($account);
    $racing=new HardPoints($db,$root,static function(string $stage)use($archive,$account):void {
        if ($stage==='hardpoint.after_archive') { $archive->compact($account); }
        if ($stage==='hardpoint.after_commit') { throw new RuntimeException('postcommit crash'); }
    });
    rejects(fn()=>$racing->promoteT1($account,$proposal['token']),'postcommit fault leaves hard-point activation for recovery');
    check($hard->recover($account)[0]['action']==='completed','recovery completes a committed hard point despite a concurrent representation change');
    $active=$hard->active($account);$saved=$hard->verify($account,$active['id']);
    check($saved['snapshot']['checkpoints']===$original && is_file($t0['path'].'/archive.sqlite'),'permanent hard-point files retain every captured checkpoint and the older T0');
    check(countRows($db,'checkpoint_archive',$account)===0 && countRows($db,'checkpoints',$account)===2
        && array_intersect(array_column($ledger->checkpointHistory($account),'id'),array_column($original,'id'))===[],
        'T1 rebase replaces captured history with fresh baseline checkpoints only after archival');
    $recovery=new Database($root.'/recovered/client.sqlite');$recoverer=new HardPoints($recovery,$root);
    $recoverer->restore($account,$active['id'],true);$recovered=new Ledger($recovery);
    check($recovered->expectedBalances($account)===$ledger->expectedBalances($account) && !$recovered->accountState($account)['reconciled'],'hard-point recovery preserves balances and requires fresh reconciliation');
    check($hard->verify($account,$active['id'])['snapshot']['checkpoints']===$original,'recovery does not prune permanent checkpoint history');
    check($db->integrityCheck()['ok'] && $recovery->integrityCheck()['ok'],'compacted and recovered databases pass integrity and foreign-key checks');
} finally {
    unset($reader,$readLedger,$restored,$fresh,$recovery,$recoverer,$recovered,$racing,$hard,$archive,$ledger,$db,$q);
    gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m1-checkpoint-archive','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
