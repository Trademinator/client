<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger,LedgerCache};
use Trademinator\Client\M3\{Accounting,AccountingReplay,Numbers,Reconciler,Settings};

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;if (!$ok) { throw new RuntimeException($message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
function failed(callable $action):Throwable {
    try {$action();} catch (Throwable $e) {return $e;}
    throw new RuntimeException('Expected failure.');
}
final class ReadTrace extends PDOStatement
{
    public static int $bulk=0;
    protected function __construct() {}
    public function execute(?array $params=null):bool {
        if (preg_match('/^SELECT .*\bFROM (orders|operations|buys_vs_sells)\b/is',$this->queryString)
            && !preg_match('/\b(COUNT|LIMIT)\b/i',$this->queryString)) { ++self::$bulk; }
        return parent::execute($params);
    }
}
function trade(string $id,string $side,string $amount,string $price,int $at):array {
    return ['id'=>$id,'order'=>$id,'symbol'=>'ATOM/USD','side'=>$side,'amount'=>$amount,
        'price'=>$price,'cost'=>Numbers::decimal(bcmul($amount,$price,24)),'timestamp'=>$at,'fees'=>[]];
}
function batch(array $trades,array $totals):array {
    $balances=[];foreach ($totals as $c=>$q) {$balances[$c]=['total'=>$q,'free'=>$q,'used'=>'0'];}
    return ['complete'=>true,'at_ms'=>100000,'since_ms'=>0,'trades'=>$trades,'operations'=>[],
        'orders'=>array_map(static fn(array $t):array=>['id'=>$t['order'],'symbol'=>$t['symbol'],
            'side'=>$t['side'],'type'=>'LIMIT','status'=>'filled','amount'=>$t['amount'],'filled'=>$t['amount'],
            'price'=>$t['price'],'cost'=>$t['cost'],'timestamp'=>$t['timestamp'],'client_order_id'=>null],$trades),
        'balances'=>$balances,'prices'=>[]];
}
function setOpening(Database $db,string $account,string $usd):void {
    $db->pdo()->prepare('UPDATE exchange_accounts SET opening_balances_json=? WHERE id=?')
        ->execute([Numbers::json(['USD'=>$usd]),$account]);
}
$root=sys_get_temp_dir().'/ledger-cache-'.bin2hex(random_bytes(8));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');$db->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ReadTrace::class]);
    $ledger=new Ledger($db);$math=new Accounting($db);$r=new Reconciler($db);
    $account=$ledger->createAccount('fixture','Cache',null,['USD'=>'1000']);
    $market=$ledger->registerMarket($account,'ATOM/USD','ATOM','USD');
    $settings=Settings::validate(['accounts'=>[['account_id'=>$account,'history_since_ms'=>0,
        'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]])['accounts'][0];
    $trades=[trade('b1','BUY','6','10',1000),trade('b2','BUY','4','12',2000),trade('s1','SELL','5','20',3000)];
    $batch=batch($trades,['USD'=>'992','ATOM'=>'5']);$r->apply($account,$batch,$settings);
    LedgerCache::forget($db);ReadTrace::$bulk=0;$state=$ledger->accountState($account);$cold=ReadTrace::$bulk;
    ReadTrace::$bulk=0;$warm=(new Ledger($db))->accountState($account);
    check($cold>0 && ReadTrace::$bulk===0 && $warm===$state,'unchanged account state avoids bulk history reads across Ledger instances');
    check($state['expected_balances']===['ATOM'=>'5','USD'=>'992'] && $state['reconciled'],'cached calculations retain exact wallet reconciliation');
    $raw=$ledger->marketLots($market,false);$remaining=$ledger->marketLots($market,true);
    check(array_sum(array_column($raw,'quantity'))===10 && array_sum(array_column($remaining,'quantity'))===5,
        'raw acquisitions and remaining inventory have separate cache entries');
    $mutated=$remaining;$mutated[0]['quantity']='999';$mutated[0]['origin']['kind']='changed';
    check($ledger->marketLots($market)===$remaining,'caller changes cannot mutate cached lot trees');

    ReadTrace::$bulk=0;$r->invalidate($account);
    check(!$ledger->accountState($account)['reconciled'] && ReadTrace::$bulk===0,'readiness invalidation is fresh without recalculating history');
    $ledger->reconcileAccount($account,['ATOM'=>'5','USD'=>'992']);
    check($ledger->accountState($account)['reconciled'],'new wallet reconciliation is visible immediately');
    $math->execute('UPDATE exchange_accounts SET wallet_balances_json=? WHERE id=?',[Numbers::json(['ATOM'=>'5','USD'=>'993']),$account]);
    check(!$ledger->accountState($account)['reconciled'] && $ledger->expectedBalances($account)['USD']==='992',
        'wallet-only changes cannot reuse a stale readiness verdict');
    $ledger->reconcileAccount($account,['ATOM'=>'5','USD'=>'992']);
    $checkpoint=$math->rows('SELECT * FROM checkpoints WHERE market_id=?',[$market])[0];
    $math->execute('DELETE FROM checkpoints WHERE id=?',[$checkpoint['id']]);ReadTrace::$bulk=0;
    check(!$ledger->marketState($market)['checkpoint_current'] && ReadTrace::$bulk===0,'checkpoint deletion is visible while financial projections remain cached');
    $newCheckpoint=$ledger->createCheckpoint($market);
    check($newCheckpoint!==null && $ledger->marketState($market)['checkpoint_id']===$newCheckpoint,'new checkpoint identity is read fresh');
    $r->uncertain(['account_id'=>$account,'market_id'=>$market,'client_order_id'=>'unknown','side'=>'BUY','quantity'=>'1','price'=>'9']);
    check($ledger->marketState($market)['open_orders']===1 && $ledger->accountState($account)['open_orders']===1,
        'uncertain open orders immediately block the fresh state');
    $math->execute("UPDATE orders SET status='cancelled' WHERE exchange_order_id='intent:unknown'");
    check($ledger->marketState($market)['open_orders']===0,'order cancellation invalidates projections and updates open-order status');

    $revision=$db->revision($account);setOpening($db,$account,'1001');
    check($db->revision($account)===$revision && $ledger->expectedBalances($account)['USD']==='993',
        'direct SQL baseline edits invalidate without an application revision bump');
    setOpening($db,$account,'1000');$ledger->expectedBalances($account);
    $other=$ledger->createAccount('fixture','Other',null,['USD'=>'1']);setOpening($db,$other,'2');ReadTrace::$bulk=0;
    check($ledger->expectedBalances($account)['USD']==='992' && ReadTrace::$bulk===0,'another account local write preserves unrelated cached balances');
    $external=new PDO('sqlite:'.$db->path(),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $external->prepare('UPDATE exchange_accounts SET opening_balances_json=? WHERE id=?')->execute(['{"USD":"1002"}',$account]);
    check($ledger->expectedBalances($account)['USD']==='994','external commit invalidates the connection cache');
    setOpening($db,$account,'1000');

    // Deliberately do not read the restored state between rollback and a new
    // write: both branches would have the same transactional counter value.
    $key=null;
    failed(fn()=>$db->transaction(function()use($db,$account,$ledger,&$key):void {
        setOpening($db,$account,'1010');$key=(new AccountingReplay($db))->current($account);
        check($ledger->expectedBalances($account)['USD']==='1002','uncommitted financial reads reflect the current transaction');
        throw new RuntimeException('outer rollback');
    }));
    setOpening($db,$account,'1020');
    check((new AccountingReplay($db))->current($account)!==$key && $ledger->expectedBalances($account)['USD']==='1012',
        'rollback followed by an equal counter cannot reuse abandoned PHP data');
    $db->transaction(function()use($db,$account,$ledger):void {
        failed(fn()=>$db->transaction(function()use($db,$account,$ledger):void {
            setOpening($db,$account,'1030');$ledger->expectedBalances($account);throw new RuntimeException('savepoint rollback');
        }));
        setOpening($db,$account,'1040');
        check($ledger->expectedBalances($account)['USD']==='1032','nested savepoint rollback also prevents counter reuse');
    });
    setOpening($db,$account,'1000');
    $late=trade('late','BUY','1','9',1500);$changed=batch([...$trades,$late],['USD'=>'983','ATOM'=>'6']);
    check($r->apply($account,$changed,$settings)['reconciled'],'late fill reconciles with warm caches');
    check($ledger->marketLots($market)[0]['quantity']==='6' && count($ledger->marketLots($market))===1,
        'late fill updates strict LIFO allocation and depleted lots');
    $warm=$ledger->accountState($account);LedgerCache::forget($db);
    check($ledger->accountState($account)===$warm,'warm financial results equal a complete fresh calculation');
    $allocation=$math->rows('SELECT * FROM buys_vs_sells WHERE account_id=?',[$account])[0];
    $math->execute('UPDATE buys_vs_sells SET quantity=? WHERE id=?',['99',$allocation['id']]);
    $error=failed(fn()=>$ledger->marketState($market));
    check($error instanceof Throwable,'allocation corruption cannot be concealed by cached inventory');
    $math->execute('UPDATE buys_vs_sells SET quantity=? WHERE id=?',[$allocation['quantity'],$allocation['id']]);
    check($ledger->marketState($market)['holdings']==='6','repair recomputes after a failed calculation');

    $reader=new Database($db->path(),true);$readLedger=new Ledger($reader);$readState=$readLedger->expectedBalances($account);
    check($readState===$ledger->expectedBalances($account) && $readLedger->expectedBalances($account)===$readState,
        'query-only observer connections support reuse without TEMP writes');
    check((int)$reader->pdo()->query('SELECT COUNT(*) FROM sqlite_temp_master')->fetchColumn()===0,
        'read-only caching creates no SQLite TEMP objects');
    setOpening($db,$account,'1003');
    check($readLedger->expectedBalances($account)['USD']==='986','read-only observer notices another connection commit');
    $reader->pdo()->exec('BEGIN');
    $readLedger->expectedBalances($account);setOpening($db,$account,'1004');
    check($readLedger->expectedBalances($account)['USD']==='986','read-only cache respects an active SQLite read snapshot');
    $reader->pdo()->exec('ROLLBACK');
    check($readLedger->expectedBalances($account)['USD']==='987','ending a read snapshot exposes the newer committed state');
    setOpening($db,$account,'1000');unset($readLedger,$reader,$external);

    $saved=$ledger->accountSnapshot($other);$ledger->expectedBalances($other);
    $saved['account']['opening_balances_json']='{"USD":"3"}';
    $ledger->restoreAccountSnapshot($saved);
    check($ledger->expectedBalances($other)===['USD'=>'3'],'account replacement cannot reuse the previous account generation');

    $coldDb=new Database(':memory:');$coldLedger=new Ledger($coldDb);$coldAccount=$coldLedger->createAccount('fixture','Cold');
    failed(fn()=>$coldDb->transaction(function()use($coldLedger,$coldAccount):void {
        $coldLedger->expectedBalances($coldAccount);throw new RuntimeException('installation rollback');
    }));
    check($coldLedger->expectedBalances($coldAccount)===[],'rolled-back trigger installation is recreated with a new identity');

    // Check lifetime and both global caps across several live connections.
    $cacheCalls=0;$compute=function()use(&$cacheCalls):array {++$cacheCalls;return ['value'=>'same'];};
    LedgerCache::remember($coldDb,$coldAccount,'probe',$compute);LedgerCache::remember($coldDb,$coldAccount,'probe',$compute);
    check($cacheCalls===1,'stable financial token reuses a successful computation');
    $cacheCalls=0;
    $throws=function()use(&$cacheCalls):array {++$cacheCalls;throw new RuntimeException('calculation failure');};
    failed(fn()=>LedgerCache::remember($coldDb,$coldAccount,'failure',$throws));
    failed(fn()=>LedgerCache::remember($coldDb,$coldAccount,'failure',$throws));
    check($cacheCalls===2,'failed calculations never create successful cache entries');
    $cacheCalls=0;
    $changes=function()use($coldDb,$coldAccount,&$cacheCalls):array {
        ++$cacheCalls;$before=(new Ledger($coldDb))->expectedBalances($coldAccount);
        if ($cacheCalls===1) {setOpening($coldDb,$coldAccount,'10');}
        return $before;
    };
    LedgerCache::remember($coldDb,$coldAccount,'changes',$changes);
    check(LedgerCache::remember($coldDb,$coldAccount,'changes',$changes)===['USD'=>'10'] && $cacheCalls===2,
        'a result is not published when financial inputs change during calculation');
    unset($changes);
    $large=str_repeat('x',LedgerCache::MAX_ENTRY_BYTES+1);$cacheCalls=0;
    $oversized=function()use(&$cacheCalls,$large):array {++$cacheCalls;return ['large'=>$large];};
    LedgerCache::remember($coldDb,$coldAccount,'large',$oversized);LedgerCache::remember($coldDb,$coldAccount,'large',$oversized);
    check($cacheCalls===2,'oversized financial results are returned but never retained');unset($large,$oversized);
    LedgerCache::forget($db);LedgerCache::forget($coldDb);
    $payload=str_repeat('a',700000);
    for ($i=0;$i<16;$i++) {
        $d=$i%2===0?$db:$coldDb;$id=$i%2===0?$account:$coldAccount;
        LedgerCache::remember($d,$id,'bytes:'.$i,static fn():array=>[$payload]);
    }
    check(LedgerCache::usage()['bytes']<=LedgerCache::MAX_BYTES && LedgerCache::usage()['entries']<16,
        'serialized payload cap is shared across connections with eviction');unset($d,$payload);
    for ($i=0;$i<150;$i++) {LedgerCache::remember($coldDb,$coldAccount,'entry:'.$i,static fn():array=>[$i]);}
    check(LedgerCache::usage()['entries']<=LedgerCache::MAX_ENTRIES && LedgerCache::usage()['bytes']<=LedgerCache::MAX_BYTES,
        'entry count and byte bounds hold under continuing churn');
    $before=LedgerCache::usage()['entries'];unset($coldLedger,$coldDb);gc_collect_cycles();
    check(LedgerCache::usage()['entries']<$before,'cache does not retain a closed Database connection');
    $schema=$db->pdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%cache%' OR name LIKE 'm3_accounting_replay%'")->fetchColumn();
    check((int)$schema===0 && $db->integrityCheck()['ok'],'persistent schema and financial integrity remain unchanged');
    echo json_encode(['suite'=>'m1-ledger-cache','status'=>'passed','checks'=>$checks,
        'cold_bulk_reads'=>$cold,'warm_bulk_reads'=>0,'cache'=>LedgerCache::usage(),'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    unset($r,$math,$ledger,$db,$reader,$readLedger,$external,$coldLedger,$coldDb);gc_collect_cycles();Backup::removeTree($root);
}
