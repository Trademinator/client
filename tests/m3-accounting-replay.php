<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\{Accounting,AccountingReplay,InventoryEvidenceError,InventoryPreview,Numbers,Reconciler,Settings};

$checks=0;
function check(bool $ok,string $message): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($message); }
    ++$checks; echo 'PASS '.$message.PHP_EOL;
}
function failed(callable $action): Throwable {
    try { $action(); } catch (Throwable $error) { return $error; }
    throw new RuntimeException('Expected failure.');
}
function trade(string $id,string $side,string $amount,string $price,int $at): array {
    return ['id'=>$id,'order'=>$id,'symbol'=>'ATOM/USD','side'=>$side,'amount'=>$amount,
        'price'=>$price,'cost'=>Numbers::decimal(bcmul($amount,$price,24)),'timestamp'=>$at,'fees'=>[]];
}
function batch(array $trades,array $totals): array {
    $balances=[];
    foreach ($totals as $currency=>$quantity) { $balances[$currency]=['total'=>$quantity,'free'=>$quantity,'used'=>'0']; }
    return ['complete'=>true,'at_ms'=>100000,'since_ms'=>0,'trades'=>$trades,'operations'=>[],
        'orders'=>array_map(static fn(array $t): array=>['id'=>$t['order'],'symbol'=>$t['symbol'],
            'side'=>$t['side'],'type'=>'LIMIT','status'=>'filled','amount'=>$t['amount'],'filled'=>$t['amount'],
            'price'=>$t['price'],'cost'=>$t['cost'],'timestamp'=>$t['timestamp'],'client_order_id'=>null],$trades),
        'balances'=>$balances,'prices'=>[]];
}
function instrument(Database $db): void {
    $db->pdo()->exec('CREATE TEMP TABLE replay_writes (account_id TEXT);');
    $db->pdo()->exec('CREATE TEMP TRIGGER count_replay_deletes AFTER DELETE ON main.buys_vs_sells
        BEGIN INSERT INTO replay_writes VALUES(OLD.account_id); END');
}
function writes(Database $db,string $account): int {
    $q=$db->pdo()->prepare('SELECT COUNT(*) FROM replay_writes WHERE account_id=?');$q->execute([$account]);
    return (int)$q->fetchColumn();
}
$root=sys_get_temp_dir().'/m3-accounting-replay-'.bin2hex(random_bytes(8));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);$math=new Accounting($db);$r=new Reconciler($db);
    $account=$ledger->createAccount('fixture','Replay',null,['USD'=>'1000']);
    $market=$ledger->registerMarket($account,'ATOM/USD','ATOM','USD');
    $settings=Settings::validate(['accounts'=>[['account_id'=>$account,'history_since_ms'=>0,
        'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]])['accounts'][0];
    $trades=[trade('buy1','BUY','6','10',1000),trade('buy2','BUY','4','12',2000),trade('sell','SELL','5','20',3000)];
    $batch=batch($trades,['USD'=>'992','ATOM'=>'5']);instrument($db);
    check($r->apply($account,$batch,$settings)['reconciled'],'initial sync reconstructs and reconciles the ledger');
    $allocations=$math->rows('SELECT * FROM buys_vs_sells WHERE account_id=? ORDER BY allocation_key',[$account]);
    check(count($allocations)===2,'SELL uses both real acquisition lots');
    $revision=$db->revision($account);$before=writes($db,$account);
    $fresh=$batch;$fresh['at_ms']++;$fresh['since_ms']=500;
    $fresh['balances']['USD']['free']='990';$fresh['balances']['USD']['used']='2';
    $r->invalidate($account);
    check($r->apply($account,$fresh,$settings)['reconciled'] && $db->revision($account)===$revision,
        'new observation and readiness invalidation still reconcile without a financial revision');
    check(writes($db,$account)===$before && $allocations===$math->rows('SELECT * FROM buys_vs_sells WHERE account_id=? ORDER BY allocation_key',[$account]),
        'identical sync does not delete or recreate allocations');
    $bad=$fresh;$bad['balances']['USD']['total']='993';$bad['balances']['USD']['free']='991';
    check(!$r->apply($account,$bad,$settings)['reconciled'] && !$ledger->accountState($account)['reconciled']
        && writes($db,$account)===$before,'fresh balance discrepancy blocks readiness even when replay is skipped');
    check($r->apply($account,$fresh,$settings)['reconciled'],'fresh matching balance restores reconciliation');
    check(!$math->rebuildIfChanged($account),'unchanged projection is reusable across Accounting instances');

    $late=trade('late','BUY','1','9',1500);$changed=batch([...$trades,$late],['USD'=>'983','ATOM'=>'6']);
    check($r->apply($account,$changed,$settings)['reconciled'] && writes($db,$account)>$before,
        'late historical fill invalidates and replays chronological allocations');
    $lots=$ledger->marketLots($market);
    check(count($lots)===1 && $lots[0]['quantity']==='6' && $lots[0]['unit_cost']==='10',
        'late fill changes strict LIFO attribution correctly');
    $before=writes($db,$account);$r->apply($account,$changed,$settings);
    check(writes($db,$account)===$before,'repeated corrected history skips the next replay');
    $math->rebuild($account);
    check(writes($db,$account)>$before,'explicit audit/recovery rebuild always performs full replay');
    $before=writes($db,$account);
    $db->pdo()->exec('DELETE FROM buys_vs_sells');
    check($math->rebuildIfChanged($account) && count($math->rows('SELECT * FROM buys_vs_sells'))===2,
        'missing derived rows invalidate the proof and are reconstructed');
    $revision=$db->revision($account);
    $math->execute('UPDATE markets SET baseline_lots_json=baseline_lots_json WHERE id=?',[$market]);
    check(!$math->rebuildIfChanged($account),'SQL no-op updates do not invalidate accounting');
    $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['2',$market]);
    check($db->revision($account)===$revision && $math->rebuildIfChanged($account),
        'local SQL changes invalidate without relying on application revisions');

    $other=$ledger->createAccount('fixture','Other');$otherMarket=$ledger->registerMarket($other,'BTC/USD','BTC','USD');
    $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['3',$otherMarket]);
    check(!$math->rebuildIfChanged($account),'unrelated account writes on this connection preserve the proof');
    $external=new PDO('sqlite:'.$db->path());$external->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $external->exec("UPDATE markets SET min_notional='4' WHERE id=".$external->quote($market));
    check($db->revision($account)===$revision && $math->rebuildIfChanged($account),
        'another SQLite connection invalidates the proof even without a revision bump');
    unset($external);

    $before=writes($db,$account);
    $error=failed(fn()=>$db->transaction(function()use($db,$math,$market,$account):void {
        $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['5',$market]);
        check($math->rebuildIfChanged($account),'changed state replays inside an outer transaction');
        throw new RuntimeException('rollback-fixture');
    }));
    check($error->getMessage()==='rollback-fixture' && writes($db,$account)===$before
        && !$math->rebuildIfChanged($account),'outer rollback restores both projection and replay proof');
    $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['6',$market]);
    check($math->rebuildIfChanged($account),'same counter value after rollback cannot reuse the abandoned projection');
    $db->transaction(function()use($db,$math,$market,$account):void {
        failed(fn()=>$db->transaction(function()use($math,$market,$account):void {
            $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['7',$market]);
            $math->rebuildIfChanged($account);throw new RuntimeException('savepoint-fixture');
        }));
        check(!$math->rebuildIfChanged($account),'savepoint rollback restores the previous successful proof');
    });
    check($db->pdo()->query("SELECT COUNT(*) FROM main.sqlite_master WHERE name LIKE 'm3_accounting_replay%'")->fetchColumn()===0,
        'replay markers and triggers are absent from persistent schema and backups');

    // Preview reuse must avoid even opening/resetting the scratch ledger.
    $r->validateInventory($account,$changed,$settings);
    check($r->inventoryPreview($account)['stage']==='complete','first inventory preview still replays');
    $path=$r->inventoryPreview($account)['path'];$lock=fopen($path.'.lock','c+b');
    check(flock($lock,LOCK_EX|LOCK_NB),'test holds the account preview lock');
    $fresh=$changed;$fresh['at_ms']++;$fresh['since_ms']=1000;$fresh['balances']=[];$fresh['quotes']=['ATOM/USD'=>'999'];
    $r->validateInventory($account,$fresh,$settings);
    check($r->inventoryPreview($account)['stage']==='unchanged' && $r->inventoryPreview($account)['reused'],
        'unchanged inventory reuses successful validation without opening the locked scratch ledger');
    $different=$fresh;$different['prices']=['unused'=>['price'=>'3','source'=>'fixture']];
    $error=failed(fn()=>$r->validateInventory($account,$different,$settings));
    check($error->getMessage()==='Inventory validation is already running for this account.',
        'changed incoming price evidence requires a new inventory preview');
    $different=$fresh;$different['kraken_trade_ledger_verified']=false;
    check(failed(fn()=>$r->validateInventory($account,$different,$settings))->getMessage()
        ==='Inventory validation is already running for this account.',
        'exchange-specific validation evidence cannot reuse an older preview');
    flock($lock,LOCK_UN);fclose($lock);unset($lock);
    $r->validateInventory($account,$fresh,$settings);
    $policy=$settings;$policy['currency_markets']['ATOM']='ATOM/USD';
    $r->validateInventory($account,$fresh,$policy);
    check($r->inventoryPreview($account)['stage']==='complete','changed accounting policy requires a new preview');
    $incomplete=$fresh;$incomplete['complete']=false;
    check(failed(fn()=>$r->validateInventory($account,$incomplete,$policy))->getMessage()==='Incomplete exchange snapshot.',
        'cached preview never bypasses completeness checks');
    $bad=batch([...$trades,$late,trade('oversell','SELL','100','20',500)],[]);
    check(failed(fn()=>$r->validateInventory($account,$bad,$settings)) instanceof InventoryEvidenceError,
        'new inventory shortfall is still rejected');
    check(failed(fn()=>$r->validateInventory($account,$bad,$settings)) instanceof InventoryEvidenceError
        && $r->inventoryPreview($account)['status']==='failed','failed previews are never cached as successful');
    $r->validateInventory($account,$fresh,$settings);
    $math->execute('UPDATE markets SET min_notional=? WHERE id=?',['8',$market]);
    $r->validateInventory($account,$fresh,$settings);
    check($r->inventoryPreview($account)['stage']==='complete','local ledger changes invalidate inventory validation');

    $deposit=['id'=>'deposit:new','kind'=>'deposit','currency'=>'ATOM','amount'=>'2','timestamp'=>4000,
        'fees'=>[],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null];
    $funded=$changed;$funded['operations']=[$deposit];$funded['prices']=[$deposit['id']=>['price'=>'12','source'=>'fixture']];
    $funded['balances']['ATOM']=['total'=>'8','free'=>'8','used'=>'0'];$before=writes($db,$account);
    check($r->apply($account,$funded,$settings)['reconciled'] && writes($db,$account)>$before,
        'new funding operation invalidates replay');
    $before=writes($db,$account);$r->apply($account,$funded,$settings);
    check(writes($db,$account)===$before,'identical funding history skips replay');
    $math->execute('UPDATE operations SET price_basis=? WHERE account_id=?',['15',$account]);
    check($math->rebuildIfChanged($account) && in_array('15',array_column($ledger->marketLots($market),'unit_cost'),true),
        'basis correction invalidates replay even without a revision change');
    // A successful preview created inside an abandoned transaction cannot survive it.
    $rollbackBatch=$funded;$rollbackBatch['transfer_rates']=[];
    failed(fn()=>$db->transaction(function()use($r,$account,$rollbackBatch,$settings):void {
        $r->validateInventory($account,$rollbackBatch,$settings);throw new RuntimeException('preview-rollback');
    }));
    $r->validateInventory($account,$rollbackBatch,$settings);
    check($r->inventoryPreview($account)['stage']==='complete','preview success rolls back with the outer transaction');

    unset($r,$math,$ledger,$db);$db=new Database($root.'/client.sqlite');$math=new Accounting($db);instrument($db);
    check(!$math->rebuildIfChanged($account) && writes($db,$account)===0,'reopened connection reuses a durable completed projection');
    $cold=new Database(':memory:');$coldLedger=new Ledger($cold);$coldAccount=$coldLedger->createAccount('fixture','Rollback install');
    failed(fn()=>$cold->transaction(function()use($cold,$coldAccount):void {
        (new Accounting($cold))->rebuildIfChanged($coldAccount);throw new RuntimeException('install-fixture');
    }));
    check((new Accounting($cold))->rebuildIfChanged($coldAccount),'rolled-back TEMP installation is safely recreated');
    $cold->transaction(function()use($cold,$coldAccount):void {
        (new Accounting($cold))->rebuild($coldAccount,static function():void {});
    });
    check((new Accounting($cold))->rebuildIfChanged($coldAccount),'cooperative verification never leaves a reusable live replay proof');
    check($db->integrityCheck()['ok'],'ledger integrity and foreign keys remain valid');
} finally {
    if (isset($lock) && is_resource($lock)) { flock($lock,LOCK_UN);fclose($lock); }
    unset($external,$coldLedger,$cold,$r,$math,$ledger,$db);gc_collect_cycles();Backup::removeTree($root);
}
echo json_encode(['suite'=>'m3-accounting-replay','status'=>'passed','checks'=>$checks,'network_requests'=>0],JSON_PRETTY_PRINT).PHP_EOL;
