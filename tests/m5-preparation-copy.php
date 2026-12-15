<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Config,Database,Ledger};
use Trademinator\Client\M3\{Accounting,HardPoints,Numbers,Reconciler,Settings,Transfers};
use Trademinator\Client\M5\QualificationLedger;

$checks=0;
function check(bool $ok,string $message):void
{
    global $checks;
    ++$checks;
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS '.$message.PHP_EOL;
}
function refuses(callable $work,string $fragment,string $message):void
{
    $caught=null;
    try { $work(); } catch (Throwable $error) { $caught=$error; }
    check($caught instanceof RuntimeException && str_contains($caught->getMessage(),$fragment),$message);
}
function policy(string $id):array
{
    return Settings::validate(['accounts'=>[['account_id'=>$id,'api_key_env'=>'COPY_FIXTURE_KEY',
        'secret_env'=>'COPY_FIXTURE_SECRET','history_since_ms'=>0]]])['accounts'][0];
}
function batch(array $trades,array $operations,array $totals,int $at):array
{
    $balances=[];
    foreach ($totals as $currency=>$quantity) {
        $balances[$currency]=['total'=>$quantity,'free'=>$quantity,'used'=>'0'];
    }
    $orders=array_map(static fn($trade)=>['id'=>$trade['order'],'symbol'=>'ATOM/USD','side'=>'BUY',
        'type'=>'LIMIT','status'=>'filled','amount'=>$trade['amount'],'filled'=>$trade['amount'],
        'price'=>$trade['price'],'cost'=>$trade['cost'],'timestamp'=>$trade['timestamp'],'client_order_id'=>null],$trades);
    return ['complete'=>true,'at_ms'=>$at,'since_ms'=>0,'orders'=>$orders,'trades'=>$trades,
        'operations'=>$operations,'balances'=>$balances,'prices'=>[]];
}

$root=sys_get_temp_dir().'/trademinator-m5-preparation-copy-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($root);
$copy=null;
try {
    $db=new Database($root.'/client.sqlite');
    $ledger=new Ledger($db);$reconciler=new Reconciler($db);$math=new Accounting($db);
    $sender=$ledger->createAccount('kraken','Archived sender',null,['USD'=>'100']);
    $senderMarket=$ledger->registerMarket($sender,'ATOM/USD','ATOM','USD');
    $receiver=$ledger->createAccount('cryptocom','Receiver');
    $receiverMarket=$ledger->registerMarket($receiver,'ATOM/USD','ATOM','USD');
    $at=1700000000000;
    $trade=['id'=>'copy-buy','order'=>'copy-order','symbol'=>'ATOM/USD','side'=>'BUY','timestamp'=>$at,
        'amount'=>'5','price'=>'7','cost'=>'35','fees'=>[]];
    $withdrawal=['id'=>'withdrawal:copy-out','kind'=>'withdrawal','currency'=>'ATOM','amount'=>'2',
        'fees'=>[],'timestamp'=>$at+1000,'txid'=>'copy-transfer','address'=>null,'tag'=>null,'network'=>'ATOM'];
    $sent=batch([$trade],[$withdrawal],['USD'=>'65','ATOM'=>'3'],$at+2000);
    check($reconciler->apply($sender,$sent,policy($sender))['reconciled'],'source fixture records an acquisition and withdrawal');
    $hardPoints=new HardPoints($db,$root);
    $candidate=$hardPoints->capture($sender);
    $sent['at_ms']=$candidate['cutoff_ms']+1;
    check($hardPoints->verifyPending($sender,$sent)['verification']==='verified','source fixture verifies its immutable Hard H evidence');
    $hardPoints->promote($sender,$candidate['token']);
    $archiveRoot=$root.'/hard-points/'.$sender.'/'.$candidate['id'];
    $hardJson=file_get_contents($archiveRoot.'/hard.json');
    $manifestJson=file_get_contents($archiveRoot.'/manifest.json');
    $archiveHash=hash_file('sha256',$archiveRoot.'/archive.sqlite');
    $deposit=array_replace($withdrawal,['id'=>'deposit:copy-in','kind'=>'deposit','timestamp'=>$at+1500]);
    $received=batch([],[$deposit],['ATOM'=>'2'],$at+2500);
    $received['prices'][$deposit['id']]=['price'=>'99','source'=>'fixture','estimated'=>true];
    check($reconciler->apply($receiver,$received,policy($receiver))['reconciled'],'receiver fixture has a separate estimated deposit basis');

    $config=new Config(['data_dir'=>$root,'exchange'=>['accounts'=>[
        ['exchange'=>'kraken','api_key_env'=>'COPY_SENDER_KEY','secret_env'=>'COPY_SENDER_SECRET','valuation_quote'=>'CAD'],
        ['exchange'=>'cryptocom','api_key_env'=>'COPY_RECEIVER_KEY','secret_env'=>'COPY_RECEIVER_SECRET'],
    ]]]);
    $before=[$ledger->accountSnapshot($sender,true),$ledger->accountSnapshot($receiver,true)];
    $sourceCandidate=$root.'/hard-points/'.$sender.'/h-candidate.json';
    Backup::atomicJson($sourceCandidate,['sentinel'=>'source-candidate-must-survive']);
    $candidateHash=hash_file('sha256',$sourceCandidate);
    $copy=new QualificationLedger($db->path());
    $copyRoot=$copy->dataDirectory();
    [$selected,$account]=$copy->resolveAccount($config,'cryptocom');
    check(count($selected['accounts'])===1 && $account['account_id']===$receiver,
        'existing read-only resolution remains scoped to the selected exchange');
    [$managed,$account]=$copy->resolveAccount($config,'cryptocom',null,true);
    check(count($managed['accounts'])===2 && $account['account_id']===$receiver
        && $managed['accounts'][0]['account_id']===$sender && $managed['accounts'][0]['valuation_quote']==='CAD',
        'shared preparation retains every configured managed account and its valuation policy');
    check(!is_file($root.'/exchange-account-bindings.json') && is_file($copyRoot.'/exchange-account-bindings.json'),
        'automatic account bindings are written only inside the disposable copy');

    // Mutable source pointers are not the ancestry authority for an earlier SQLite snapshot.
    $activePath=$root.'/hard-points/'.$sender.'/active.json';
    $activeJson=file_get_contents($activePath);
    Backup::atomicJson($activePath,['id'=>'1999999999999','sentinel'=>'independent-new-pointer']);
    try { $copy->copyArchives($root); } finally { file_put_contents($activePath,$activeJson); }
    $privateArchive=$copyRoot.'/hard-points/'.$sender.'/'.$candidate['id'];
    check(file_get_contents($privateArchive.'/hard.json')===$hardJson
        && hash_file('sha256',$privateArchive.'/archive.sqlite')===$archiveHash,
        'copied SQLite ancestry selects the verified sender archive despite an advanced source pointer');
    check(!is_file($copyRoot.'/hard-points/'.$sender.'/active.json')
        && !is_file($copyRoot.'/hard-points/'.$sender.'/h-candidate.json'),
        'mutable hard-point pointers and approval candidates are excluded from the diagnostic copy');
    $copy->copyArchives($root);
    check(hash_file('sha256',$privateArchive.'/archive.sqlite')===$archiveHash,
        'a repeated archive-copy request retains the same verified immutable history');
    $privateCandidate=$copyRoot.'/hard-points/'.$sender.'/h-candidate.json';
    Backup::atomicJson($privateCandidate,['sentinel'=>'private-candidate']);
    $links=(new Transfers($copy->database(),$managed,$copy->dataDirectory()))->autoLink();
    $privateLedger=new Ledger($copy->database());
    check(count(array_filter($links,static fn($link)=>($link['linked']??false)))===1
        && $privateLedger->marketLots($receiverMarket)[0]['unit_cost']==='7',
        'private preparation links an archived withdrawal and preserves its original acquisition cost');
    check(!is_file($privateCandidate) && hash_file('sha256',$sourceCandidate)===$candidateHash,
        'archived transfer correction invalidates only the private hard-point candidate');
    check($before===[$ledger->accountSnapshot($sender,true),$ledger->accountSnapshot($receiver,true)]
        && $ledger->marketLots($receiverMarket)[0]['unit_cost']==='99'
        && file_get_contents($archiveRoot.'/hard.json')===$hardJson
        && hash_file('sha256',$archiveRoot.'/archive.sqlite')===$archiveHash,
        'private transfer replay leaves source accounts, acquisition basis and immutable archives unchanged');
    unset($privateLedger);
    $copy->close();$copy=null;
    check(!is_dir($copyRoot),'qualification cleanup removes the private database, bindings and archives');

    // No absent configured wallet can silently become an empty counterparty.
    $withMissing=new Config(['data_dir'=>$root,'exchange'=>['accounts'=>[
        ...$config->exchange['accounts'],
        ['exchange'=>'bitso','api_key_env'=>'COPY_MISSING_KEY','secret_env'=>'COPY_MISSING_SECRET'],
    ]]]);
    $copy=new QualificationLedger($db->path());
    check(count($copy->resolveAccount($withMissing,'cryptocom')[0]['accounts'])===1,
        'ordinary read-only qualification does not require unrelated configured accounts');
    refuses(fn()=>$copy->resolveAccount($withMissing,'cryptocom',null,true),'existing managed ledger accounts',
        'shared preparation refuses an unregistered managed account');
    check((int)$copy->database()->pdo()->query('SELECT COUNT(*) FROM exchange_accounts')->fetchColumn()===2,
        'missing managed account validation cannot create a fabricated empty wallet');
    $wrongExchange=new Config(['data_dir'=>$root,'exchange'=>['accounts'=>[
        ['account_id'=>$sender,'exchange'=>'binance','api_key_env'=>'COPY_WRONG_KEY','secret_env'=>'COPY_WRONG_SECRET','history_since_ms'=>0],
        $config->exchange['accounts'][1],
    ]]]);
    refuses(fn()=>$copy->resolveAccount($wrongExchange,'cryptocom',null,true),'existing managed ledger accounts',
        'managed account exchange identity must agree with the frozen ledger');
    $duplicateAccount=new Config(['data_dir'=>$root,'exchange'=>['accounts'=>[
        $config->exchange['accounts'][0],
        ['account_id'=>$sender,'api_key_env'=>'COPY_DUPLICATE_KEY','secret_env'=>'COPY_DUPLICATE_SECRET','history_since_ms'=>0],
        $config->exchange['accounts'][1],
    ]]]);
    refuses(fn()=>$copy->resolveAccount($duplicateAccount,'cryptocom',null,true),'unique existing managed ledger accounts',
        'automatic and explicit aliases cannot provide competing policies for the same managed account');
    $copy->close();$copy=null;

    $copy=new QualificationLedger($db->path());
    refuses(fn()=>$copy->copyArchives(dirname($root)),'does not match the copied ledger',
        'archive roots cannot be substituted independently of the copied database');
    $copy->close();$copy=null;
    rename($archiveRoot.'/archive.sqlite',$archiveRoot.'/archive.saved');
    try {
        $copy=new QualificationLedger($db->path());
        refuses(fn()=>$copy->copyArchives($root),'missing or unsafe','missing immutable history blocks financial preparation');
        check(!is_dir($copy->dataDirectory().'/hard-points'),'failed archive capture does not publish partial ancestry');
        $copy->close();$copy=null;
    } finally { rename($archiveRoot.'/archive.saved',$archiveRoot.'/archive.sqlite'); }

    file_put_contents($archiveRoot.'/hard.json',$hardJson."\n");
    try {
        $copy=new QualificationLedger($db->path());
        refuses(fn()=>$copy->copyArchives($root),'SHA-256 mismatch','changed immutable status is rejected by its manifest hash');
        $copy->close();$copy=null;
    } finally { file_put_contents($archiveRoot.'/hard.json',$hardJson); }

    if (PHP_OS_FAMILY!=='Windows') {
        rename($archiveRoot.'/archive.sqlite',$archiveRoot.'/archive.saved');
        symlink($archiveRoot.'/archive.saved',$archiveRoot.'/archive.sqlite');
        try {
            $copy=new QualificationLedger($db->path());
            refuses(fn()=>$copy->copyArchives($root),'symbolic link','symlinked archive artifacts are rejected before following them');
            $copy->close();$copy=null;
        } finally { unlink($archiveRoot.'/archive.sqlite');rename($archiveRoot.'/archive.saved',$archiveRoot.'/archive.sqlite'); }
    }

    $copy=new QualificationLedger($db->path());
    $badBaseline=Numbers::decode($before[0]['account']['hard_t0_json']);
    $badBaseline['hardpoint_id']='../outside';
    $copy->database()->pdo()->prepare('UPDATE exchange_accounts SET hard_t0_json=? WHERE id=?')
        ->execute([Numbers::json($badBaseline),$sender]);
    refuses(fn()=>$copy->copyArchives($root),'Invalid qualification archive identity','archive identities cannot traverse outside the selected account');
    $copy->close();$copy=null;

    // Hash-valid but self-referential ancestry is not a complete history.
    $cyclic=json_decode($hardJson,true,512,JSON_THROW_ON_ERROR);
    $cyclic['snapshot']['account']['hard_t0_json']=$before[0]['account']['hard_t0_json'];
    Backup::atomicJson($archiveRoot.'/hard.json',$cyclic);
    $cyclicManifest=json_decode($manifestJson,true,512,JSON_THROW_ON_ERROR);
    $cyclicManifest['hard_json_sha256']=hash_file('sha256',$archiveRoot.'/hard.json');
    Backup::atomicJson($archiveRoot.'/manifest.json',$cyclicManifest);
    try {
        $copy=new QualificationLedger($db->path());
        refuses(fn()=>$copy->copyArchives($root),'Cyclic qualification archive ancestry','cyclic immutable ancestry cannot authorize preparation');
        $copy->close();$copy=null;
    } finally {
        file_put_contents($archiveRoot.'/hard.json',$hardJson);
        file_put_contents($archiveRoot.'/manifest.json',$manifestJson);
    }
    check($before===[$ledger->accountSnapshot($sender,true),$ledger->accountSnapshot($receiver,true)]
        && hash_file('sha256',$sourceCandidate)===$candidateHash,
        'failed diagnostics leave source financial state and pending review intact');
    $emptyDb=new Database($root.'/empty.sqlite');
    (new Ledger($emptyDb))->createAccount('cryptocom','Unused account');
    $copy=new QualificationLedger($emptyDb->path());
    $copy->copyArchives($root);
    check(scandir($copy->dataDirectory().'/hard-points')===['.','..'],
        'an unused account needs no fabricated archive or unrelated source history');
    $copy->close();$copy=null;
    unset($emptyDb);
    echo json_encode(['suite'=>'m5-preparation-copy','status'=>'passed','checks'=>$checks,
        'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $copy?->close();
    unset($hardPoints,$reconciler,$ledger,$math,$db);
    gc_collect_cycles();
    Backup::removeTree($root);
}
