<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Backup;
use Trademinator\Client\M5\{Authorization,Qualification,QualificationStore,TrialPermit,ControlledLive,Journal,ExchangePort,AccountingPort};

$checks=0;
function qcheck(bool $ok,string $name):void { global $checks;if (!$ok) { throw new RuntimeException('FAIL '.$name); }++$checks;echo 'PASS '.$name.PHP_EOL; }
function qrefuse(callable $fn,string $name):void { try { $fn(); } catch (Throwable) { qcheck(true,$name);return; }qcheck(false,$name); }
function qreport():array {
    $r=['exchange'=>'cryptocom','symbol'=>'ETH/USD','status'=>'financial_preparation_passed',
        'production_financial_preparation'=>'verified_in_isolated_copy','financial_handoff'=>'shared_lease_and_generation_verified',
        'market_state'=>'ACTIVE','market_status'=>'confirmed_active','controlled_live'=>'not_run',
        'cryptocom_history_coverage'=>['complete'=>true],'cryptocom_trade_ledger_verified'=>true,
        'cryptocom_funding_effects_verified'=>true,'cryptocom_funding_identity_verified'=>true,'cryptocom_funding_verification'=>'empty'];
    foreach (['read_only','read_only_snapshot_verified','isolated_replay','m3_wallet_reconciled','m3_inventory_balanced',
        'market_registered','market_acquisition_cost_known','market_no_unmatched_sells','wallet_confirmed_after_preparation','live_fee_policy_ready'] as $key) { $r[$key]=true; }
    foreach (['source_ledger_modified','configuration_changed','live_execution_qualified'] as $key) { $r[$key]=false; }
    foreach (['exchange_orders_submitted','exchange_orders_cancelled','source_financial_operations_written','wallet_discrepancy_count',
        'markets_with_unknown_cost','pending_transfer_reviews','pending_movement_reviews','open_order_count','transfer_block_count'] as $key) { $r[$key]=0; }
    return $r;
}
final class QVenue implements ExchangePort {
    public int $writes=0,$cancels=0,$sequence=0;
    public array $orders=[];
    public bool $fill=false,$loseAck=false,$loseCancel=false;
    public ?TrialPermit $permit=null;
    public function __construct(private Closure $clock) {}
    public function rules(array $m):array { return ['tick_size'=>'0.01','amount_step'=>'0.1','minimum_amount'=>'0.1',
        'minimum_cost'=>'10','highest_fee'=>'0.005','fee_asset'=>'get','live_fee_policy_ready'=>true]; }
    public function balances(array $m):array { return ['ETH'=>['free'=>'100','used'=>'0','total'=>'100'],'USD'=>['free'=>'100','used'=>'0','total'=>'100']]; }
    public function openOrders(array $m):array { return array_keys(array_filter($this->orders,fn($o)=>$o['status']==='open')); }
    public function order(array $m,string $id):array { return $this->orders[$id]; }
    public function submit(array $m,array $order,?Closure $beforeWrite=null):array {
        $this->permit->check($m,'submit',$order);
        $beforeWrite();
        $this->permit->rules($this->rules($m));
        $this->permit->check($m,'submit',$order,true);$this->writes++;
        $id='venue-'.(++$this->sequence);
        $this->orders[$id]=['id'=>$id,'symbol'=>$m['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','amount'=>$order['quantity'],'price'=>$order['price'],'filled'=>$this->fill?$order['quantity']:'0',
            'status'=>$this->fill?'filled':'open','timestamp'=>($this->clock)()];
        if ($this->loseAck) { throw new RuntimeException('offline lost acknowledgement'); }
        return ['id'=>$id];
    }
    public function cancel(array $m,string $id):void {
        $this->permit->check($m,'cancel',$id,true);$this->cancels++;
        $this->orders[$id]['status']='cancelled';
        if ($this->loseCancel) { throw new RuntimeException('offline lost cancel response'); }
    }
}
final class QAccounting implements AccountingPort {
    public bool $ready=true,$profitable=true,$changed=false;
    public function __construct(private QVenue $venue,private Closure $clock) {}
    public function withOwnership(array $m,callable $work):mixed { return $work(); }
    public function reconcile(array $m,array $ids,int $afterMs):array { return ['reconciled'=>$this->ready,'balances'=>$this->venue->balances($m),'at_ms'=>($this->clock)()]; }
    public function invalidate(array $m):void {}
    public function assertCurrent(array $m):void { if ($this->changed) { throw new RuntimeException('financial change'); } }
    public function sellCapacity(array $m,string $p,array $r,string $profit,string $reserved):string { return $this->profitable?'100':'0'; }
}
$root=sys_get_temp_dir().'/tm-m5216-'.bin2hex(random_bytes(12));Backup::ensureDirectory($root);
putenv('M5216_FAKE_KEY=fixture-key');putenv('M5216_FAKE_SECRET=fixture-secret');
$market=['account_id'=>'fixture-account','exchange'=>'cryptocom','symbol'=>'ETH/USD'];
$settings=['accounts'=>[['account_id'=>'fixture-account','exchange'=>'cryptocom','api_key_env'=>'M5216_FAKE_KEY','secret_env'=>'M5216_FAKE_SECRET']]];
$offline=[];
foreach (QualificationStore::SUITES as $suite) { $offline[$suite]=['suite'=>$suite,'status'=>'passed','checks'=>1,'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0]; }
$now=(int)floor(microtime(true)*1000);$clock=static function()use(&$now):int{return $now;};
$guard=static function():void {};
$proof=static fn():array=>['order_digest'=>hash('sha256','offline M3 fixture')];
try {
    $store=new QualificationStore($root);
    qrefuse(fn()=>$store->requireQualified($market,$settings),'missing evidence denies qualification');
    qrefuse(fn()=>$store->captureReadOnly($market,$settings,qreport()),'read-only cannot precede offline evidence');
    qrefuse(fn()=>$store->captureOffline(array_slice($offline,1,true)),'incomplete offline qualification refused');
    $bad=$offline;$bad['m5']['network_requests']=1;
    qrefuse(fn()=>$store->captureOffline($bad),'networked offline result refused');
    $store->captureOffline($offline);
    $bad=qreport();$bad['pending_movement_reviews']=1;
    qrefuse(fn()=>$store->captureReadOnly($market,$settings,$bad),'unresolved accounting blocks capture');
    $bad=qreport();$bad['live_fee_policy_ready']=false;
    qrefuse(fn()=>$store->captureReadOnly($market,$settings,$bad),'unverified fee policy blocks capture');
    $r=$store->captureReadOnly($market,$settings,qreport());
    qcheck($store->record($market)===$r,'read-only evidence persists across reads');
    $funded=array_replace(qreport(),['cryptocom_funding_verification'=>'category_totals_only','cryptocom_funding_identity_verified'=>false]);
    qcheck(QualificationStore::validReadOnly($funded),'documented category-total funding verification stays distinct from identity');
    $bad=qreport();$bad['cryptocom_history_coverage']['complete']=false;
    qrefuse(fn()=>$store->captureReadOnly($market,$settings,$bad),'bounded Crypto.com coverage required');
    $recordFile=glob($root.'/qualification/'.str_repeat('[a-f0-9]',64).'.json')[0];
    $bytes=file_get_contents($recordFile);$tampered=json_decode($bytes,true);
    $tampered['record']['final_review']=['reason'=>'forgery'];file_put_contents($recordFile,json_encode($tampered));
    qrefuse(fn()=>$store->current($market,$settings),'unreviewed file modification detected');
    file_put_contents($recordFile,$bytes);
    qrefuse(fn()=>$store->requireQualified($market,$settings),'read-only capture does not qualify');
    qrefuse(fn()=>$store->review($market,$settings,'final',$store->token($r,'review_final'),'fixture'),'final review requires controlled evidence');
    qrefuse(fn()=>$store->review($market,$settings,'read_only',$store->token($r,'revoke'),'fixture'),'approval token bound to action');
    qrefuse(fn()=>$store->review($market,$settings,'read_only',$store->token($r,'review_read_only'),''),'review reason required');
    $r=$store->review($market,$settings,'read_only',$store->token($r,'review_read_only'),'fixture review');
    qrefuse(fn()=>$store->requireQualified($market,$settings),'reviewed read-only remains unqualified');
    $other=array_replace($market,['symbol'=>'BTC/USD']);
    qrefuse(fn()=>$store->current($other,$settings),'exact pair binding');
    putenv('M5216_FAKE_KEY=changed-fixture-key');
    qrefuse(fn()=>$store->current($market,$settings),'changed credential invalidates record');
    putenv('M5216_FAKE_KEY=fixture-key');
    qrefuse(fn()=>(new QualificationStore($root,'other-build'))->current($market,$settings),'changed implementation invalidates evidence');
    $journal=new Journal($root.'/live');$trial=new ControlledLive($store,$settings,$journal,$guard,$clock);
    $venue=new QVenue($clock);$acct=new QAccounting($venue,$clock);
    $factory=static function(TrialPermit $permit)use($venue):QVenue {$venue->permit=$permit;return $venue;};
    qrefuse(fn()=>$trial->plan($market,$venue,'buy','10','9'),'quote cap enforced at minimum');
    $r=$trial->plan($market,$venue,'buy','10','11');
    qcheck($venue->writes===0&&$venue->cancels===0&&$r['trial']['order']['time_in_force']==='GTC','plan is read-only and exact minimum GTC');
    $token=$store->token($r,'execute_trial');
    qrefuse(fn()=>$trial->execute($market,'invalid',$factory,$acct,$proof),'wrong token blocks before factory');
    $now+=300001;
    qrefuse(fn()=>$trial->execute($market,$token,$factory,$acct,$proof),'expired plan cannot submit');
    $r=$trial->plan($market,$venue,'buy','10','11');$token=$store->token($r,'execute_trial');
    $r=$trial->execute($market,$token,$factory,$acct,$proof);
    qcheck($venue->writes===1&&$venue->cancels===1&&$r['controlled_evidence'][0]['cancel_verified']===true,'one controlled order cancelled and reconciled');
    qrefuse(fn()=>$trial->execute($market,$token,$factory,$acct,$proof),'consumed approval cannot resubmit');
    qrefuse(fn()=>$store->requireQualified($market,$settings),'cancellation is not fill evidence');
    $venue->fill=true;
    $r=$trial->plan($market,$venue,'buy','10','11');
    $r=$trial->execute($market,$store->token($r,'execute_trial'),$factory,$acct,$proof);
    qcheck($r['controlled_evidence'][1]['filled']===true,'actual fixture fill recorded after M3 proof');
    $r=$trial->plan($market,$venue,'sell','10','11');$acct->profitable=false;
    qrefuse(fn()=>$trial->execute($market,$store->token($r,'execute_trial'),$factory,$acct,$proof),'unprofitable SELL refused before write');
    qcheck($venue->writes===2,'unprofitable SELL made no write');
    $acct->profitable=true;
    $r=$trial->execute($market,$store->token($r,'execute_trial'),$factory,$acct,$proof);
    qcheck(QualificationStore::controlledPassed($r),'buy and sell fills plus verified cancellation satisfy controlled evidence');
    qrefuse(fn()=>$store->requireQualified($market,$settings),'controlled proof still requires independent final review');
    $r=$store->review($market,$settings,'final',$store->token($r,'review_final'),'offline fixture only');
    $store->requireQualified($market,$settings);qcheck(true,'complete reviewed evidence qualifies only exact scope');
    $provider=Qualification::durable($root,static fn():array=>$settings,true);
    $provider->requireQualified($market);qcheck(true,'production durable provider validates the same reviewed record');
    qrefuse(fn()=>(new Authorization())->requireWrite($market),'qualification cannot supply authorization');
    $store->revoke($market,$store->token($r,'revoke'),'fixture revocation');
    qrefuse(fn()=>$store->requireQualified($market,$settings),'revocation effective on next check');
    qrefuse(fn()=>$provider->requireQualified($market),'already constructed provider rechecks revocation');

    $permit=new TrialPermit($market,['side'=>'buy'],$guard,$guard);
    qrefuse(fn()=>$permit->check($other,'submit',['side'=>'buy'],true),'trial permit rejects another market');
    qrefuse(fn()=>$permit->check($market,'submit',['side'=>'sell'],true),'trial permit rejects altered intent');
    qrefuse(fn()=>$permit->check($market,'cancel','foreign-order',true),'trial cannot cancel unrelated order');
    $permit->check($market,'submit',['side'=>'buy'],true);$permit->accepted('actual-id');
    qrefuse(fn()=>$permit->check($market,'submit',['side'=>'buy'],true),'permit consumes its sole submit');
    qrefuse(fn()=>$permit->check($market,'cancel','foreign-order',true),'permit locks cancellation to accepted ID');
    $permit->check($market,'cancel','actual-id',true);
    qrefuse(fn()=>$permit->check($market,'cancel','actual-id',true),'permit consumes its sole cancel');

    $r=$store->captureReadOnly($market,$settings,qreport());
    $r=$store->review($market,$settings,'read_only',$store->token($r,'review_read_only'),'fixture');
    $venue->loseCancel=true;$venue->fill=false;
    $r=$trial->plan($market,$venue,'buy','10','11');
    qrefuse(fn()=>$trial->execute($market,$store->token($r,'execute_trial'),$factory,$acct,$proof),'lost cancellation response retains known order');
    $attempts=$venue->writes;$cancels=$venue->cancels;
    qrefuse(fn()=>$trial->observe($market,$venue,$acct,static fn():bool=>false),'missing M3 proof cannot complete known-order recovery');
    $r=$trial->observe($market,$venue,$acct,$proof);
    qcheck($r['trial']['state']==='verified'&&$venue->writes===$attempts&&$venue->cancels===$cancels,
        'known terminal identity can reconcile without another venue write');
    qcheck(!$r['controlled_evidence'][0]['cancel_verified'],'lost cancellation acknowledgement is not successful transport proof');
    $venue->loseCancel=false;

    // Fresh evidence chain: an accepted-but-unacknowledged order must never be retried.
    $r=$store->captureReadOnly($market,$settings,qreport());
    $r=$store->review($market,$settings,'read_only',$store->token($r,'review_read_only'),'fixture');
    $venue->loseAck=true;$venue->fill=false;
    $r=$trial->plan($market,$venue,'buy','10','11');$token=$store->token($r,'execute_trial');
    qrefuse(fn()=>$trial->execute($market,$token,$factory,$acct,$proof),'lost create acknowledgement fails closed');
    qcheck($store->record($market)['trial']['state']==='submitting'&&$journal->state($market)['phase']==='uncertain','unknown submission durably recorded');
    $writes=$venue->writes;
    qrefuse(fn()=>$trial->execute($market,$token,$factory,$acct,$proof),'lost acknowledgement prevents retry');
    qrefuse(fn()=>$trial->plan($market,$venue,'buy','10','11'),'unresolved trial prevents new plan');
    qrefuse(fn()=>$store->captureReadOnly($market,$settings,qreport()),'read-only recapture cannot erase uncertainty');
    qrefuse(fn()=>$trial->observe($market,$venue,$acct,$proof),'unknown identity cannot become a verified order');
    qcheck($venue->writes===$writes,'recovery never submits again');
    qcheck(!str_contains(json_encode($store->record($market)),'fixture-secret'),'private record contains no credential value');
    echo json_encode(['suite'=>'m5-qualification','status'=>'passed','checks'=>$checks,'network_requests'=>0,
        'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    putenv('M5216_FAKE_KEY');putenv('M5216_FAKE_SECRET');
    unset($factory,$venue,$acct,$trial,$journal);
    gc_collect_cycles();
    Backup::removeTree($root);
}
