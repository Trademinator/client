<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger,Paths};
use Trademinator\Client\M3\{CcxtAccount,FinancialLease,Reconciler,Runtime,Settings,WeeklyAudit,WeeklyReview};
use React\Promise\Deferred;
use function React\Promise\resolve;
use function React\Async\await;

$checks=0;
function verifyWeekly(bool $ok,string $name):void {
    global $checks;
    if (!$ok) { throw new RuntimeException($name); }
    ++$checks;echo "PASS $name\n";
}
function removeWeekly(string $dir):void {
    foreach (array_diff(scandir($dir),['.','..']) as $entry) {
        $path=$dir.'/'.$entry;
        if (is_dir($path) && !is_link($path)) { removeWeekly($path); }
        else { unlink($path); }
    }
    rmdir($dir);
}
$dir=sys_get_temp_dir().'/m61d-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
try {
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $id=$ledger->createAccount('fixture','weekly',null,['USD'=>'100']);
    $atom=$ledger->registerMarket($id,'ATOM/USD','ATOM','USD');
    $peer=$ledger->registerMarket($id,'BTC/CAD','BTC','CAD');
    $db->pdo()->exec("UPDATE markets SET state='ACTIVE'");
    $settings=Settings::validate(['accounts'=>[['account_id'=>$id,'api_key_env'=>'M3_TEST_KEY',
        'secret_env'=>'M3_TEST_SECRET','history_since_ms'=>0]]]);
    $account=$settings['accounts'][0];
    $now=(int)floor(microtime(true)*1000);
    $buy=['id'=>'t1','order'=>'o1','symbol'=>'ATOM/USD','side'=>'BUY','timestamp'=>$now-1000,
        'amount'=>'2','price'=>'10','cost'=>'20','fees'=>[['currency'=>'USD','cost'=>'1']]];
    $sale=['id'=>'t2','order'=>'o2','symbol'=>'ATOM/USD','side'=>'SELL','timestamp'=>$now,
        'amount'=>'1','price'=>'15','cost'=>'15','fees'=>[]];
    $orders=array_map(fn($t)=>['id'=>$t['order'],'type'=>'LIMIT','status'=>'filled','filled'=>$t['amount'],
        'client_order_id'=>null]+$t,[$buy,$sale]);
    $balances=[];
    foreach (['USD'=>'94','ATOM'=>'1'] as $currency=>$value) { $balances[$currency]=['free'=>$value,'total'=>$value,'used'=>'0']; }
    $batch=['at_ms'=>$now,'since_ms'=>0,'complete'=>true,'orders'=>$orders,'trades'=>[$buy,$sale],
        'operations'=>[],'prices'=>[],'balances'=>$balances];
    $result=(new Reconciler($db))->apply($id,$batch,$account);
    verifyWeekly($result['reconciled'],'Fixture has profitable inventory and a quote fee');
    $snapshot=$ledger->accountSnapshot($id,true);
    $audit=new WeeklyAudit($snapshot,0,$now);
    $history=['history_complete'=>true]+$batch;
    $history['trades'][]=['id'=>'late','timestamp'=>$now+1]+$buy;
    $history['operations'][]=['timestamp'=>$now+1];
    $history['balances']=[];
    $report=$audit->compare($history);
    verifyWeekly($report['reconciled'] && $report['counts']===['trades'=>2,'operations'=>0],'Inclusive cutoff ignores later fills, funding and changing wallet totals');
    verifyWeekly($snapshot===$ledger->accountSnapshot($id,true),'Comptability reconstruction leaves original ledger unchanged');
    $prefix=new WeeklyAudit($snapshot,$now,$now);
    verifyWeekly($prefix->compare($history)['counts']['trades']===1,'Verified prefix is excluded on both sides');
    $changed=$history;
    $changed['trades'][0]['fees'][0]['cost']='2';
    $bad=$audit->compare($changed);
    verifyWeekly($bad['blocked_symbols']===['ATOM/USD'] && $bad['discrepancies']===['trades_changed'=>1],'Changed fee isolates the affected market');
    $missing=$history;unset($missing['trades'][0]);
    verifyWeekly(isset($audit->compare($missing)['discrepancies']['trades_missing_exchange']),'Missing historical trade detected');
    $extra=$history;$extra['operations'][]=['timestamp'=>$now,'id'=>'deposit:external','currency'=>'CAD','amount'=>'1','fees'=>[],'kind'=>'deposit'];
    verifyWeekly($audit->compare($extra)['blocked_symbols']===['BTC/CAD'],'Funding discrepancy follows currency exposure');
    $broken=$history;$broken['trades'][]=['price'=>'11']+$buy;
    foreach ([$broken,['history_complete'=>false]+$history,['since_ms'=>1]+$history,['at_ms'=>$now-1]+$history] as $input) {
        $refused=false;
        try { $audit->compare($input); } catch (RuntimeException) { $refused=true; }
        verifyWeekly($refused,'Incomplete or conflicting evidence cannot establish success');
    }
    $corrupt=$snapshot;
    foreach ($corrupt['orders'] as &$row) {
        if ($row['side']!=='SELL') { continue; }
        $meta=json_decode($row['metadata_json'],true,512,JSON_THROW_ON_ERROR);
        $receipt=array_key_first($meta['m3']['profit_accounting']);
        $meta['m3']['profit_accounting'][$receipt]['realized_profit']='999';
        $row['metadata_json']=json_encode($meta,JSON_THROW_ON_ERROR);
    }
    unset($row);
    $replay=(new WeeklyAudit($corrupt,0,$now))->compare($history);
    verifyWeekly(isset($replay['discrepancies']['inventory_or_profit']),'Incorrect realized profit is caught even with matching exchange records');
    $path=WeeklyReview::path($dir,$id);
    Paths::atomicJson($path,['due'=>$now-1000,'last_success'=>$now-604800000]);
    $schedule=new WeeklyReview($path,$now);
    $schedule->tickerVolume('ATOM/USD','10');
    $schedule->tickerVolume('BTC/CAD','100000');
    verifyWeekly($schedule->tickerVolume('ATOM/USD','11')===$schedule->tickerVolume('BTC/CAD','110000'),
        'Relative volume normalizes different market scales');
    $schedule->finish($now,$now+2000,$bad);
    $schedule=new WeeklyReview($path,$now+3000);
    verifyWeekly(!$schedule->due($now+3000) && $schedule->deadline()===$now-1000 &&
        $schedule->status()['last_success_ms']===$now-604800000,'Restart keeps overdue deadline and bounded retry');
    verifyWeekly(WeeklyReview::blocked($dir,$id,'ATOM/USD') && !WeeklyReview::blocked($dir,$id,'BTC/CAD')
        && !WeeklyReview::blocked($dir,'other','ATOM/USD'),'Durable suspension is account and market specific');
    $schedule->finish($now+65000,$now+70000,['reconciled'=>false,'reason'=>'incomplete_review']);
    verifyWeekly(WeeklyReview::blocked($dir,$id,'ATOM/USD'),'Incomplete retry cannot clear suspension');
    $schedule->finish($now+200000,$now+210000,$report);
    verifyWeekly(!WeeklyReview::blocked($dir,$id,'ATOM/USD') && $schedule->status()['window_ms']===12000,'Successful rerun clears block and applies margin once');

    $fixture=new class($batch) {
        public int $reads=0;
        public Deferred $history;
        public array $context=[];
        public function __construct(public array $batch) { $this->history=new Deferred(); }
        public function wsCapabilities():array { return []; }
        public function snapshot(array $context):object { ++$this->reads;return resolve($this->batch); }
        public function weeklyHistory(array $context):object { $this->context=$context;return $this->history->promise(); }
        public function close():void {}
    };
    Paths::atomicJson($path,['due'=>$now-1000,'last_success'=>null]);
    $live=['enabled'=>true,'scopes'=>[['account_id'=>$id]]];
    $runtime=new Runtime($db,$settings,fn()=>$fixture,dataDir:$dir,liveExecution:$live);
    $runtime->tick();$runtime->tick();
    verifyWeekly(($fixture->context['cutoff_ms']??null)===$now,'Overdue review starts after startup sync');
    $lease=FinancialLease::acquire($db);$lease->close();
    $guard=fopen($dir.'/weekly-review.lock','c+b');
    verifyWeekly(!flock($guard,LOCK_EX|LOCK_NB),'Trading lease available while calibration excluded');
    $later=['id'=>'t3','order'=>'o3','timestamp'=>$now+1]+$buy;
    $fixture->batch['trades'][]=$later;
    $fixture->batch['orders'][]=['id'=>'o3','timestamp'=>$now+1]+$orders[0];
    $fixture->batch['balances']['USD']=['total'=>'73','free'=>'73','used'=>'0'];
    $fixture->batch['balances']['ATOM']=['total'=>'3','free'=>'3','used'=>'0'];
    $fixture->batch['at_ms']=$now+2;
    $runtime->command('exchange-refresh',['account'=>$id]);$runtime->tick();
    verifyWeekly($fixture->reads===2,'Regular reconciliation continues during weekly history download');
    verifyWeekly(count($ledger->accountSnapshot($id)['orders'])===3,'A post-cutoff fill is recorded while the weekly read is pending');
    $fixture->history->resolve($history);
    for ($i=0;$i<5;$i++) { $runtime->tick(); }
    $status=$runtime->status()['accounts'][$id]['weekly_review'];
    verifyWeekly(!$status['in_progress'] && $status['last_run']['reconciled'] && $status['last_success_ms']>=$now,'Independent audit completes across generation changes');
    verifyWeekly(count($ledger->accountSnapshot($id)['orders'])===3 && $status['last_run']['counts']['trades']===2,
        'Review neither counts nor rolls back the later fill');
    verifyWeekly(flock($guard,LOCK_EX|LOCK_NB),'Calibration resumes after comparison');
    fclose($guard);
    $runtime->close();
    $paper=new Runtime($db,$settings,fn()=>$fixture,dataDir:$dir);
    verifyWeekly(!isset($paper->status()['accounts'][$id]['weekly_review']),'Paper-only instance has no weekly schedule');
    $paper->close();

    $rest=new class {
        public array $has=['fetchDeposits'=>true,'fetchWithdrawals'=>true];
        public function load_markets():object { return resolve([['spot'=>true,'symbol'=>'ATOM/USD']]); }
        public function fetch_my_trades(...$args):object { return resolve([]); }
        public function fetch_deposits(...$args):object { return resolve([]); }
        public function fetch_withdrawals(...$args):object { return resolve([]); }
        public function close():void {}
    };
    $reader=new CcxtAccount('fixture',$settings,$account,$rest);
    $read=await($reader->weeklyHistory(['symbols'=>['ATOM/USD'],'since_ms'=>0,'cutoff_ms'=>$now]));
    verifyWeekly($read['history_complete'] && !isset($read['complete'],$read['balances']),'Historical reader cannot masquerade as a wallet snapshot');
    echo json_encode(['suite'=>'m61d','checks'=>$checks,'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0])."\n";
} finally { removeWeekly($dir); }
