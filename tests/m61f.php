<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
require_once __DIR__.'/movement-fixture.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Runtime,Settings,InventoryEvidenceError,MovementReviews,MovementDecisions,ReviewDesk,TransferReviews};
use function React\Promise\resolve;

$checks=0;
function reviewCheck(bool $ok,string $name):void {
    global $checks;
    if (!$ok) { throw new RuntimeException($name); }
    ++$checks;echo "PASS $name\n";
}
function denyReview(Closure $attempt,string $expected):void {
    try { $attempt(); } catch (RuntimeException $error) {
        reviewCheck($error->getMessage()===$expected,'Refused '.$expected);
        return;
    }
    throw new RuntimeException('Expected '.$expected);
}
$db=new Database(':memory:');
$ledger=new Ledger($db);
$id=$ledger->createAccount('kraken','test');
$other=$ledger->createAccount('kraken','other');
$settings=Settings::validate(['accounts'=>[['exchange'=>'kraken','account_id'=>$id,'history_since_ms'=>0,
    'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]]);
$fixture=new class($id) {
    public bool $bad=false;
    public ?React\Promise\Deferred $hold=null;
    public int $reads=0;
    public function __construct(public string $id) {}
    public function wsCapabilities():array { return []; }
    public function snapshot(array $ctx):object {
        ++$this->reads;
        if ($this->hold) { return $this->hold->promise(); }
        $batch=rawBatch($this->id);
        if ($this->bad) { $batch['balances']['BTC']['total']='100'; }
        return resolve($batch);
    }
    public function resetRest():void {}
    public function resetWebSocket():void {}
    public function close():void {}
};
$runtime=new Runtime($db,$settings,fn()=>$fixture);
$view=fn()=>$runtime->reviews('reviews.account',['account'=>$id]);
$decide=fn($action,$ticket,$reason='Test confirmation')=>$runtime->reviews('reviews.action',[
    'account'=>$id,'action'=>$action,'ticket'=>$ticket,'reason'=>$reason,'confirm'=>true]);
$props=fn()=>array_column(array_filter($view()['items'],fn($row)=>$row['type']==='proposal'),null,'kind');
$runtime->tick();
$initial=$view();
reviewCheck($initial['pending']===3 && count($props())===3,'Five Kraken postings grouped into three independent proposals');
reviewCheck(!preg_match('/confirm_token|reject_token|synthetic-|reference_hash|source_ref|adjustment_token/',json_encode($initial)),'No raw private evidence or CLI approval tokens in the browser');
reviewCheck($props()['hard_fork']['postings'][0]['amount']==='0.12345678','Exact amounts visible on demand');
denyReview(fn()=>$runtime->reviews('reviews.account',['account'=>$other]),'review_unavailable');
denyReview(fn()=>$runtime->reviews('reviews.action',['account'=>$id,'action'=>'refresh']),'confirmation_required');
$pair=$props()['conversion'];
denyReview(fn()=>$decide('reject',$pair['confirm']),'review_stale');
denyReview(fn()=>$decide('confirm',$pair['confirm'],' '),'invalid_arguments');
reviewCheck($decide('reject',$pair['reject'])['outcome']==='review_queued','Decision waits for a new account read');
denyReview(fn()=>$decide('reject',$pair['reject']),'review_busy');
reviewCheck(!(new MovementDecisions($db))->history($id),'Queued request is not a saved decision');
$runtime->tick();
reviewCheck($view()['outcome']==='review_rejected' && $props()['conversion']['status']==='rejected','Fresh evidence allows rejection');
denyReview(fn()=>$decide('confirm',$pair['confirm']),'review_stale');
foreach (['conversion','hard_fork'] as $kind) {
    $decide('confirm',$props()[$kind]['confirm']);$runtime->tick();
    reviewCheck($view()['outcome']==='review_confirmed','Confirmed '.$kind.' after revalidation');
}
$history=(new MovementDecisions($db))->history($id,true);
reviewCheck($history[0]['audit'][0]['actor']==='local_web' && $history[0]['audit'][0]['reason']==='Test confirmation','Web actor and reason retained in local history');
reviewCheck(!$ledger->accountSnapshot($id)['operations'],'Partial classifications do not import operations');
reviewCheck(!str_contains(json_encode($view()),'Test confirmation'),'Private notes excluded from WebUI history');
$fixture->bad=true;
$decide('confirm',$props()['liquidation']['confirm']);$runtime->tick();
reviewCheck($view()['outcome']==='review_failed' && count((new MovementDecisions($db))->history($id))===2,'Failed wallet replay preserves the last unresolved proposal');
$fixture->bad=false;
$decide('refresh','');$runtime->tick();
$decide('confirm',$props()['liquidation']['confirm']);$runtime->tick();
reviewCheck($view()['outcome']==='review_confirmed' && count((new MovementDecisions($db))->history($id))===3,'Final decision passes isolated replay');
reviewCheck(!str_contains(json_encode($runtime->status()),'Test confirmation'),'Operator notes stay out of exchange status');
$runtime->close();

// Exercise a whole selection, including a submission during an older account read.
$id=$ledger->createAccount('kraken','batch');
$settings['accounts'][0]['account_id']=$fixture->id=$id;
$runtime=new Runtime($db,$settings,fn()=>$fixture);
$view=fn()=>$runtime->reviews('reviews.account',['account'=>$id]);
$props=fn()=>array_column(array_filter($view()['items'],fn($row)=>$row['type']==='proposal'),null,'kind');
$submit=fn(array $tickets)=>$runtime->reviews('reviews.action',['account'=>$id,'action'=>'confirm',
    'tickets'=>$tickets,'reason'=>'Verified selection','confirm'=>true]);
$history=fn()=>(new MovementDecisions($db))->history($id,true);
$runtime->tick();
$rev=$db->revision($id);
$tickets=array_values(array_column($props(),'confirm'));
denyReview(fn()=>$submit([]),'invalid_arguments');
denyReview(fn()=>$submit([$tickets[0],$tickets[0]]),'review_stale');
denyReview(fn()=>$submit([$tickets[0],$pair['confirm']]),'review_stale');
denyReview(fn()=>$submit([$tickets[0],$props()['conversion']['reject']]),'review_stale');
$fixture->hold=new React\Promise\Deferred();
$submit($tickets);
$runtime->tick();
$changed=rawBatch($id);
$changed['unclassified_movements'][0]['source_ref']=hash('sha256','replaced-posting');
$fixture->hold->resolve($changed);
$fixture->hold=null;
reviewCheck($view()['outcome']==='review_failed' && !$history() && $db->revision($id)===$rev,
    'One changed posting in fresh evidence invalidates the entire selection');
$runtime->command('exchange-refresh',['account'=>$id]);
$runtime->tick();
$fixture->bad=true;
$submit($tickets);
$runtime->tick();
reviewCheck($view()['outcome']==='review_failed' && !$history() && $db->revision($id)===$rev,
    'A wallet mismatch cancels the entire batch without changing the revision');
$fixture->bad=false;
$runtime->command('exchange-refresh',['account'=>$id]);
$runtime->tick();
$fork=$props()['hard_fork']['confirm'];
$liquidation=$props()['liquidation']['confirm'];
$fixture->hold=new React\Promise\Deferred();
$runtime->command('exchange-refresh',['account'=>$id]);
$runtime->tick();
$reads=$fixture->reads;
reviewCheck($view()['sync']['in_progress'] && $submit([$fork,$liquidation])['outcome']==='review_queued',
    'Selection queues while another read is in flight');
denyReview(fn()=>$submit([$fork]),'review_busy');
$fixture->hold->resolve(rawBatch($id));
$fixture->hold=null;
reviewCheck(!$history() && $view()['outcome']==='review_queued','An older capture cannot approve the selection');
$runtime->tick();
$records=$history();
reviewCheck($fixture->reads===$reads+1 && $db->revision($id)===$rev+1 && count($records)===2
    && array_keys($props())===['conversion'] && !$ledger->accountSnapshot($id)['operations'],
    'Two selected events use one new snapshot and one revision, leaving the third untouched');
foreach ($records as $record) {
    reviewCheck($record['status']==='confirmed' && count($record['audit'])===1
        && $record['audit'][0]['actor']==='local_web' && $record['audit'][0]['reason']==='Verified selection',
        'Each selected event has its own audit');
}
denyReview(fn()=>$submit([$fork,$props()['conversion']['confirm']]),'review_stale');
$runtime->close();

$id=$ledger->createAccount('kraken','all');
$settings['accounts'][0]['account_id']=$fixture->id=$id;
$runtime=new Runtime($db,$settings,fn()=>$fixture);
$runtime->tick();
$all=fn()=>array_column($runtime->reviews('reviews.account',['account'=>$id])['items'],'confirm');
$submit=fn()=>$runtime->reviews('reviews.action',['account'=>$id,'action'=>'confirm',
    'tickets'=>$all(),'reason'=>'Verified all events','confirm'=>true]);
$submit();
(new Trademinator\Client\M3\Accounting($db))->touch($id);
$runtime->tick();
reviewCheck($runtime->reviews('reviews.account',['account'=>$id])['outcome']==='review_stale'
    && !(new MovementDecisions($db))->history($id),'A revision change invalidates all queued approvals');
$submit();
$runtime->tick();
reviewCheck(count((new MovementDecisions($db))->history($id))===3 && !$all()
    && $ledger->accountState($id)['reconciled'],'Complete batch passes isolated replay and reconciliation');
$runtime->close();

$ndax=$ledger->createAccount('ndax','receipt');
$desk=new ReviewDesk($db);
$bitso=$ledger->createAccount('bitso','gap');
$error=new InventoryEvidenceError(['currency'=>'USD','kind'=>'quote_spend','at'=>'2022-07-14T14:53:51.000000Z',
    'sequence'=>1,'row'=>['account_id'=>$bitso,'exchange_order_id'=>'example']],'185','185',[],[]);
(new MovementReviews($db))->observeInventoryGap($bitso,$error);
$gap=$desk->view($bitso,['state'=>'REVIEW_REQUIRED'],0)['items'][0];
reviewCheck($gap['type']==='gap' && $gap['amount']==='185' && $gap['currency']==='USD'
    && !array_intersect(['confirm','reject','acknowledge'],array_keys($gap)),'Bitso funding gap remains informational');
$desk->capture($other,'kraken',['history_since_ms'=>0],rawBatch($other));
$ticket=$desk->view($other,['state'=>'RECOVERING'],0)['items'][0]['confirm'];
$desk->capture($other,'kraken',[],['complete'=>true,'unclassified_movements'=>[]]);
denyReview(fn()=>$desk->request($other,'confirm',$ticket,'old posting'),'review_stale');
$op=['id'=>'deposit:ndax-transfer:fixture','kind'=>'deposit','currency'=>'CAD','amount'=>'5','timestamp'=>1700000000000,'fees'=>[]];
$label=['label'=>'user_deposit','reason'=>'ndax_transfer_reference','status'=>'pending_confirmation',
    'evidence'=>['exchange_supports_user_transfers'=>true,'internal_flag'=>false,'peer_route'=>false,'counterparty_present'=>false,'external_evidence_present'=>false]];
(new TransferReviews($db))->observe($ndax,['complete'=>true,'operations'=>[$op],'transfer_labels'=>[$op['id']=>$label]]);
$item=$desk->view($ndax,['state'=>'READY'],0)['items'][0];
denyReview(fn()=>$desk->request($other,'acknowledge',$item['acknowledge'],''),'review_stale');
$desk->request($ndax,'acknowledge',$item['acknowledge'],'');
reviewCheck((new TransferReviews($db))->pending($ndax)['count']===0 && !$ledger->accountSnapshot($ndax)['operations'],'NDAX receipt acknowledgment creates no financial entries');
denyReview(fn()=>$desk->request($ndax,'acknowledge',$item['acknowledge'],''),'review_stale');
echo json_encode(['suite'=>'m61f','checks'=>$checks,'status'=>'passed','exchange_orders_submitted'=>0,'network_requests'=>0])."\n";
