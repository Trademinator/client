<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,Reconciler,Runtime,Settings};
use function React\Promise\resolve;

final class NdaxHistoryFixture
{
    public array $has = ['fetchDeposits'=>true,'fetchWithdrawals'=>true,'fetchOrderTrades'=>true];
    public int $lists=0, $details=0, $fills=0, $balances=0, $funding=0;
    public ?React\Promise\Deferred $pending = null;
    public ?bool $marketsLoading=false, $reloadingMarkets=false;
    public function __construct(public string $mode, public Closure $interrupt) {}
    public function load_markets():object {
        return resolve(['BTC/CAD'=>['symbol'=>'BTC/CAD','spot'=>true]]);
    }
    public function fetch_balance():object {
        ++$this->balances;
        $units=$this->mode==='wallet' && $this->balances>1?'2':'1';
        return resolve(['free'=>['BTC'=>$units],'used'=>['BTC'=>'0'],'total'=>['BTC'=>$units]]);
    }
    private function trade():array {
        return ['id'=>'T','order'=>'O','symbol'=>'BTC/CAD','side'=>'buy','amount'=>'1','price'=>'10',
            'cost'=>'10','timestamp'=>1700000000000];
    }
    public function fetch_my_trades():object {
        ++$this->lists;
        $trade=$this->trade();
        if ($this->lists>1 && $this->mode==='fee') { $trade['fee']=['currency'=>'BTC','cost'=>'0.001']; }
        if ($this->lists>1 && $this->mode==='during_scan') { ($this->interrupt)('foreign'); }
        return resolve([$trade]);
    }
    public function fetch_open_orders():object {
        return resolve($this->lists>1 && $this->mode==='open'
            ? [['id'=>'new','filled'=>'0','status'=>'open']+$this->trade()] : []);
    }
    public function fetch_order():object {
        ++$this->details;
        return resolve(['id'=>'O','filled'=>'1','status'=>'closed']+$this->trade());
    }
    public function fetch_order_trades():object {
        ++$this->fills;
        if ($this->mode==='async') {
            $this->pending=new React\Promise\Deferred();
            return $this->pending->promise()->then(fn()=>[$this->trade()]);
        }
        if (!in_array($this->mode,['clean','late','persistent','late_local'],true)) {
            ($this->interrupt)($this->mode);
        }
        return resolve([$this->trade()]);
    }
    public function fetch_ledger():object { return resolve([]); }
    public function fetch_deposits():object {
        ++$this->funding;
        $stale=$this->mode==='late' && $this->funding===1;
        return resolve([['id'=>$stale?'discard':'D','status'=>'ok','currency'=>'CAD',
            'amount'=>$stale?'99':'10','timestamp'=>1699999990000]]);
    }
    public function fetch_withdrawals():object {
        if (($this->mode==='late' && $this->funding===1) || $this->mode==='persistent') {
            ($this->interrupt)('foreign');
        }
        if ($this->mode==='unavailable') { throw new ccxt\ExchangeNotAvailable('ndax HTTP 404 Not Found'); }
        if ($this->mode==='late_local') { ($this->interrupt)('local'); }
        return resolve([]);
    }
    public function close():void {}
}

foreach (['published','superseded','async','unavailable','clean','foreign','during_scan','late','persistent','local','late_local','revision','membership','fee','open','wallet'] as $mode) {
    $db=new Database(':memory:');
    $ledger=new Ledger($db);
    $id=$ledger->createAccount('ndax','Target');
    $a=$ledger->createAccount('kraken','Other');
    $b=$ledger->createAccount('fixture','Another');
    $settings=Settings::validate(['accounts'=>[['account_id'=>$id,'valuation_quote'=>'CAD','history_since_ms'=>0,
        'api_key_env'=>'UNUSED_NDAX_KEY','secret_env'=>'UNUSED_NDAX_SECRET']]]);
    $reader=new NdaxHistoryFixture($mode,static function(string $reason) use ($id,$db,$ledger,$a,$b,&$runtime) {
        if (in_array($reason,['published','superseded'],true)) {
            (new Accounting($db))->touch($a);
            $snapshot=\Trademinator\Client\M3\FinancialGeneration::snapshot($db);
            (new ReflectionProperty(Runtime::class,'published'))->setValue($runtime,[$a=>$snapshot[$a]]);
            if ($reason==='superseded') { (new Accounting($db))->touch($a); }
            return;
        }
        if ($reason==='membership') { $ledger->createAccount('fixture','New'); return; }
        if ($reason==='revision') { (new Accounting($db))->touch($a); return; }
        $guard=new Reconciler($db);
        if ($reason==='local') { $guard->invalidate($id); return; }
        $guard->invalidate($a);
        $guard->invalidate($b);
    });
    $updates=0;
    $client=new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
    $runtime=new Runtime($db,$settings,fn()=>$client,onWalletReview:static function() use (&$updates){ ++$updates; });
    $runtime->tick();
    if ($mode==='async') {
        ($reader->interrupt)('foreign');
        if ($updates || !$runtime->status()['accounts'][$id]['sync']['in_progress']) {
            throw new RuntimeException('Published a wallet during the order scan');
        }
        $reader->pending->resolve(null);
    }
    $state=$runtime->status()['accounts'][$id];
    $ok=in_array($mode,['published','async','clean','foreign','during_scan','late'],true);
    $ops=(new Accounting($db))->rows('SELECT exchange_operation_id FROM operations');
    if ($state['rest_ok']!==$ok || ($state['state']==='READY')!==$ok || $updates!==(int)$ok
        || $reader->details!==1 || $reader->fills!==1 || $ledger->accountState($id)['reconciled']!==$ok
        || array_column($ops,'exchange_operation_id')!==($ok?['deposit:D']:[])
        || ($ok && $reader->lists!==($mode==='clean'?1:2))
        || ($mode==='unavailable' && ($state['last_error']['http_status']??null)!==404)
        || ($mode==='late' && $reader->funding!==2)
        || ($mode==='persistent' && $reader->funding!==3)
        || (in_array($mode,['superseded','persistent','local','late_local','revision','membership'],true)
            && ($state['warning']!=='snapshot_superseded' || $state['failures']!==0))) {
        throw new RuntimeException("FAIL $mode ".json_encode([$state['warning'],$state['last_error']??null,$ops,$updates,$reader]));
    }
    $runtime->close();
    if ($mode === 'clean') {
        foreach (['clean', 'fee'] as $restart) {
            $reader->mode = $restart;
            $client = new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
            $runtime = new Runtime($db,$settings,fn()=>$client);
            $runtime->tick();
            $state = $runtime->status()['accounts'][$id];
            $expected = $restart === 'clean' ? 1 : 2;
            if ($reader->details !== $expected || $reader->fills !== $expected
                || $state['rest_ok'] !== ($restart === 'clean') || $reader->lists < 2) {
                throw new RuntimeException("FAIL restart $restart ".json_encode([$state['last_error']??null,$reader]));
            }
            $runtime->close();
        }
        $reconciler=new Reconciler($db);
        $row=(new Accounting($db))->rows("SELECT * FROM orders WHERE exchange_order_id='O'")[0];
        $fills=array_values(json_decode($row['metadata_json'],true)['m3']['fills']);
        $order=$reconciler->matchingFill($id,'O','BTC/CAD',$fills);
        $order['status']='cancelled';$order['amount']='2';
        $db->pdo()->exec("UPDATE orders SET status='cancelled',quantity='2' WHERE exchange_order_id='O'");
        if (!$reconciler->cancelledFillsMatch($id,$order,$fills)) { throw new RuntimeException('Exact partial cancellation'); }
        foreach (['status'=>'open','amount'=>'1','cost'=>'11','timestamp'=>1,'filled'=>'0','id'=>'different'] as $key=>$value) {
            if ($reconciler->cancelledFillsMatch($id,[$key=>$value]+$order,$fills)) { throw new RuntimeException('Unsafe status reuse '.$key); }
        }
        foreach ([[],array_merge($fills,$fills),[['fees'=>['BTC'=>'0.001']]+$fills[0]]] as $changed) {
            if ($reconciler->cancelledFillsMatch($id,$order,$changed)) { throw new RuntimeException('Unsafe fill reuse'); }
        }
        echo "PASS cancellation reuse rejects changed status, quantity, cost, time, identity, coverage and fees\n";
        echo "PASS unchanged restart skips both detail calls and changed fees force verification\n";
    }
    echo "PASS NDAX reconciliation $mode\n";
}

// NDAX returns the entire account before CCXT applies a local symbol/limit filter.
$reader=new class {
    public array $calls=[],$rows=[],$has=['fetchDeposits'=>true,'fetchWithdrawals'=>true];
    public function load_markets():object {
        return resolve(array_fill_keys(['BTC/CAD','ETH/CAD','SOL/CAD'],[]));
    }
    public function fetch_balance():object { return resolve(['free'=>['CAD'=>'1'],'used'=>['CAD'=>'0'],'total'=>['CAD'=>'1']]); }
    public function fetch_ledger():object { return resolve([]); }
    public function fetch_deposits():object { return resolve([]); }
    public function fetch_withdrawals():object { return resolve([]); }
    public function fetch_my_trades($symbol):object { $this->calls[]=$symbol; return resolve([]); }
    public function fetch_open_orders($symbol,$since,$limit,$params):object {
        if ([$symbol,$since,$limit,$params]!==[null,null,null,[]]) { throw new RuntimeException('Filtered open orders'); }
        $this->calls[]='all';
        return resolve($this->rows);
    }
};
$client=new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
$symbols=['BTC/CAD','ETH/CAD','SOL/CAD'];
$scan=fn()=>React\Async\await($client->snapshot(['symbols'=>$symbols,'since_ms'=>0,'known_orders'=>[]]))['orders'];
for ($i=0;$i<=$settings['history_limit'];++$i) {
    $reader->rows[]=['id'=>'O'.$i,'symbol'=>$symbols[$i%3],'status'=>'open','side'=>'buy',
        'filled'=>'0','amount'=>'1','price'=>'10','timestamp'=>1700000000000];
}
$orders=$scan();
if (count($orders)!==count($reader->rows) || $reader->calls!==[...$symbols,'all']) {
    throw new RuntimeException('Incomplete account-wide list or missing per-symbol trade scan');
}
$row=$reader->rows[0];
$reader->rows=[];
if ($scan()!==[]) { throw new RuntimeException('Reused stale orders'); }
foreach ([[$row,$row],[['symbol'=>'UNKNOWN/CAD']+$row],[['status'=>'canceled']+$row]] as $invalid) {
    $reader->rows=$invalid;
    try { $scan(); }
    catch (RuntimeException $e) { if ($e->getMessage()==='Invalid NDAX open-order identity or status.') { continue; } throw $e; }
    throw new RuntimeException('Invalid NDAX open order accepted');
}
echo "PASS Fresh untruncated NDAX open orders once per scan and all symbol trade histories\n";

// Use the real scheduler and two simultaneous account leases. A successful peer
// rotates its nonce even when it publishes exactly the same financial state.
foreach (['unchanged','intervening','after','revision','denied','mismatch',
    'early','quiet','late','verified','external_before','external_after','second_event','changed_retry'] as $scenario) {
    $db=new Database(':memory:');
    $ledger=new Ledger($db);
    $id=$ledger->createAccount('ndax','Waiting');
    $peer=$ledger->createAccount('kraken','Peer');
    $settings=Settings::validate(['accounts'=>array_map(fn($account)=>[
        'account_id'=>$account,'valuation_quote'=>'CAD','history_since_ms'=>0,
        'api_key_env'=>'UNUSED_KEY','secret_env'=>'UNUSED_SECRET'],[$id,$peer])]);
    $reader=new NdaxHistoryFixture('async',static function(){});
    $target=new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
    $withStream=in_array($scenario,['early','quiet','late','verified','external_before','external_after','second_event','changed_retry'],true);
    $other=new class($withStream) {
        public function __construct(private bool $stream) {}
        public React\Promise\Deferred $notice;
        public function watch($channel,$symbol):object { return ($this->notice=new React\Promise\Deferred())->promise(); }
        public React\Promise\Deferred $pending;
        public function wsCapabilities():array { return $this->stream?['balance']:[]; }
        public function snapshot(array $context):object { return ($this->pending=new React\Promise\Deferred())->promise(); }
        public function resetRest():void {}
        public function close():void {}
    };
    $logs=[];
    $runtime=new Runtime($db,$settings,fn($exchange)=>$exchange==='ndax'?$target:$other,
        static function($level,$event,$context)use(&$logs) {
            if ($event==='exchange_readiness_invalidated') { $logs['events'][]=$context; }
            if ($event==='exchange_sync_completed') { $logs[$context['account_id']]=$context; }
        });
    $now=(int)(microtime(true)*1000);
    $runtime->tick($now);
    if ($withStream) {
        if (!isset($other->notice) || $reader->lists) { throw new RuntimeException('Private subscription must precede REST'); }
        if ($scenario==='early') { $other->notice->resolve([]); }
        $runtime->tick($now+1999);
        if ($reader->lists!==($scenario==='early'?1:0)) { throw new RuntimeException('Incorrect first message deadline'); }
        $runtime->tick($now+2000);
        if ($reader->lists!==1) { throw new RuntimeException('Quiet stream starved capture'); }
        if ($scenario==='external_before') { (new Reconciler($db))->invalidate($peer); }
        if (!in_array($scenario,['early','quiet'],true)) { $other->notice->resolve([]); }
        if ($scenario==='external_after') { (new Reconciler($db))->invalidate($peer); }
        if ($scenario==='second_event') {
            $runtime->tick($now+2200);
            $other->notice->resolve([]);
        }
    }
    $batch=['at_ms'=>$now,'since_ms'=>0,'complete'=>true,'orders'=>[],'trades'=>[],'operations'=>[],
        'prices'=>[],'balances'=>[],'markets'=>[]];
    if ($scenario==='mismatch') { $batch['balances']=['CAD'=>['total'=>'1','free'=>'1','used'=>'0']]; }
    if ($scenario==='revision') {
        $batch['operations'][]=['id'=>'deposit:new','kind'=>'deposit','currency'=>'CAD','amount'=>'1',
            'fees'=>[],'timestamp'=>$now-5000,'address'=>null,'network'=>null,'tag'=>null,'txid'=>null];
        $batch['balances']=['CAD'=>['total'=>'1','free'=>'1','used'=>'0']];
    }
    if ($scenario==='denied') { $other->pending->reject(new ccxt\PermissionDenied('fixture')); }
    else { $other->pending->resolve($batch); }
    if (in_array($scenario,['verified','external_before','external_after','second_event','changed_retry'],true)) {
        $runtime->tick($now+5000);
        if ($scenario==='changed_retry') {
            $batch['operations'][]=['id'=>'deposit:new','kind'=>'deposit','currency'=>'CAD','amount'=>'1',
                'fees'=>[],'timestamp'=>$now-5000,'address'=>null,'network'=>null,'tag'=>null,'txid'=>null];
            $batch['balances']=['CAD'=>['total'=>'1','free'=>'1','used'=>'0']];
        }
        $other->pending->resolve($batch);
    }
    if ($scenario==='intervening') { (new Reconciler($db))->invalidate($peer); }
    if (in_array($scenario,['unchanged','intervening'],true)) {
        $runtime->tick($now+120000);
        $other->pending->resolve($batch);
    }
    if ($scenario==='after') { (new Reconciler($db))->invalidate($peer); }
    $reader->pending->resolve(null);
    $states=$runtime->status()['accounts'];
    // Only broken provenance or an unreconciled publication requires a fresh history guard.
    $expected=in_array($scenario,['intervening','after','external_before','external_after','mismatch'],true)?1:0;
    if ($scenario==='late' && ($logs[$id]['isolated_peer_events']['local']??0)<2) {
        throw new RuntimeException('Outstanding peer retry must remain isolated');
    }
    if ($scenario==='verified' && (($logs[$id]['verified_startup_peers']??0)!==1
        || !in_array('private_event',array_column($logs['events'],'reason'),true)
        || !in_array('balance',array_column($logs['events'],'channel'),true)
        || preg_match('/[a-f0-9]{64}/',json_encode($logs['events'])))) {
        throw new RuntimeException('Verified peer proof or redacted diagnostics missing.');
    }
    if (!$states[$id]['rest_ok'] || $reader->lists!==1+$expected || ($logs[$id]['history_rechecks']??null)!==$expected
        || ($scenario==='unchanged' && $logs[$id]['unchanged_peer_refreshes']!==2)
        || ($scenario==='denied' && $states[$peer]['state']!=='AUTH_BLOCKED')
        || ($scenario==='mismatch' && $states[$peer]['rest_ok'])) {
        throw new RuntimeException("Peer guard $scenario failed ".json_encode([$reader->lists,$logs,$states[$id]['warning']]));
    }
    $runtime->close();
    echo "PASS NDAX peer refresh $scenario\n";
}

// Deliver a real watcher callback during the peer's opening balance.
foreach (['stale','permission'] as $case) {
    $db=new Database(':memory:');
    $ledger=new Ledger($db);
    $id=$ledger->createAccount('ndax','History');
    $peer=$ledger->createAccount('kraken','Peer');
    $settings=Settings::validate(['accounts'=>array_map(fn($account)=>[
        'account_id'=>$account,'valuation_quote'=>'CAD','history_since_ms'=>0,
        'api_key_env'=>'UNUSED_KEY','secret_env'=>'UNUSED_SECRET'],[$id,$peer])]);
    $reader=new NdaxHistoryFixture('async',static function(){});
    $target=new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
    $stream=new class {
        public array $has=['watchBalance'=>true];
        public React\Promise\Deferred $notice;
        public function watch_balance():object { return ($this->notice=new React\Promise\Deferred())->promise(); }
        public function close():void {}
    };
    $rest=new class($stream,$case) {
        public int $lists=0;
        public array $has=['fetchLedger'=>true];
        public function __construct(private object $stream,private string $case) {}
        public function load_markets():object { return resolve(['BTC/CAD'=>['symbol'=>'BTC/CAD','spot'=>true]]); }
        public function fetch_balance():object {
            $this->stream->notice->resolve([]);
            if ($this->case==='permission') { throw new ccxt\PermissionDenied('fixture'); }
            return resolve(['total'=>[],'free'=>[],'used'=>[]]);
        }
        public function fetch_my_trades(...$args):object { ++$this->lists;return resolve([]); }
        public function close():void {}
    };
    $other=new CcxtAccount('kraken',$settings,$settings['accounts'][1],$rest,$stream);
    $events=[];
    $runtime=new Runtime($db,$settings,fn($exchange)=>$exchange==='ndax'?$target:$other,
        static function($level,$event)use(&$events){$events[]=$event;});
    $now=(int)(microtime(true)*1000);
    $runtime->tick($now);
    $runtime->tick($now+2000);
    $state=$runtime->status()['accounts'][$peer];
    if ($rest->lists!==0 || $state['rest_ok'] || ($case==='permission' ? $state['state']!=='AUTH_BLOCKED'
        : !in_array('exchange_snapshot_superseded',$events,true))) {
        throw new RuntimeException('Startup guard failed '.json_encode([$case,$events,$state['warning']]));
    }
    $runtime->close();
    echo "PASS Peer opening balance guard $case\n";
}

// Learn wall time including retries, excluding scheduler queue time.
$timingDir=sys_get_temp_dir().'/startup-schedule-'.bin2hex(random_bytes(8));
mkdir($timingDir,0700);
try {
    $ids=['first','last'];
    $plan=new \Trademinator\Client\M3\StartupSchedule($ids,$timingDir,0);
    $plan->begin(1000);
    foreach ($ids as $key) { $plan->start($key,1000); }
    $plan->complete('first',1500);
    $plan->start('last',1700);
    $stats=$plan->complete('last',2000);
    $next=new \Trademinator\Client\M3\StartupSchedule($ids,$timingDir,5000);
    $next->begin(1000);
    if ($stats['startup_retries']!==1 || $stats['startup_execution_ms']!==1000
        || $next->waiting('last',1000) || !$next->waiting('first',5999)
        || $next->waiting('first',6000) || $next->start('first',6000)['queue_ms']!==5000) {
        throw new RuntimeException('Adaptive startup deadline');
    }
    file_put_contents($timingDir.'/startup-durations.json','{');
    $fallback=new \Trademinator\Client\M3\StartupSchedule($ids,$timingDir,5000);
    $fallback->begin(1000);
    if ($fallback->waiting('first',1000)) { throw new RuntimeException('Invalid timing hint blocked recovery'); }
    echo "PASS startup scheduling learns cost, reports retries and tolerates corrupt hints\n";
} finally { \Trademinator\Client\M1\Backup::removeTree($timingDir); }

// Use the installed adapter's actual pagination, normalization and timestamp
// filtering. Only the network endpoints are replaced with deterministic data.
final class NdaxPagesFixture extends \Trademinator\Client\M3\NdaxReadClient
{
    public string $scenario='normal';
    public array $queries=[];
    public int $lists=0;
    public function load_accounts(bool $reload=false,$params=[]) { return resolve([['id'=>1]]); }
    public function fetch_open_orders(?string $symbol=null,?int $since=null,?int $limit=null,$params=[]):React\Promise\PromiseInterface
    {
        ++$this->lists;
        return resolve([]);
    }
    public function fetch_deposits(?string $code=null,?int $since=null,?int $limit=null,$params=[]):React\Promise\PromiseInterface
    {
        return resolve([]);
    }
    public function fetch_withdrawals(?string $code=null,?int $since=null,?int $limit=null,$params=[]):React\Promise\PromiseInterface
    {
        return resolve([]);
    }
    public function privateGetGetAccountTransactions($params=[]):React\Promise\PromiseInterface
    {
        if (($params['Depth']??null)!==10000) { throw new RuntimeException('Unexpected NDAX ledger depth'); }
        return resolve(array_fill(0,10000,['AccountId'=>1]));
    }
    public function privateGetGetTradesHistory($params=[]):React\Promise\PromiseInterface
    {
        $instrument=$params['InstrumentId']??null;
        $this->queries[]=[$instrument,$params['StartIndex'],$params['Depth']];
        if (!$instrument && $this->scenario==='denied') { throw new ccxt\PermissionDenied('fixture'); }
        if (!$instrument && $this->scenario==='unsupported') { throw new ccxt\NotSupported('fixture'); }
        $rows=[];
        for ($i=204;$i>=1;--$i) {
            $market=1+($i%2);
            if ($instrument!==null && (int)$instrument!==$market) { continue; }
            if (!$instrument && $this->scenario==='short' && $market===2) { continue; }
            $rows[]=['AccountId'=>1,'InstrumentId'=>$market,'TradeId'=>intdiv($i-1,2)+1,
                'TradeTimeMS'=>1700000000000+intdiv($i-1,2),'OrderId'=>$i,'Side'=>'Buy',
                'Price'=>'1','Value'=>'1','Quantity'=>'1','FeeProductId'=>3,
                'Fee'=>(!$instrument && $this->scenario==='fee')?'0.2':'0.1'];
        }
        if ($this->scenario==='duplicate') { $rows[1]=$rows[0]; }
        return resolve(array_slice($rows,$params['StartIndex'],$params['Depth']));
    }
}
function verifyNdax(bool $ok,string $label):void {
    if (!$ok) { throw new RuntimeException($label); }
    echo 'PASS NDAX '.$label.PHP_EOL;
}
$dir=sys_get_temp_dir().'/ndax-proof-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $venue=new NdaxPagesFixture(['number'=>'strval','options'=>['accountId'=>1]]);
    $venue->accounts=[['id'=>1]];
    $venue->markets=$venue->markets_by_id=[];
    foreach ([1=>'BTC',2=>'ADA'] as $number=>$currency) {
        $market=['id'=>(string)$number,'base'=>$currency,'quote'=>'CAD','spot'=>true,'symbol'=>$currency.'/CAD','type'=>'spot'];
        $venue->markets[$market['symbol']]=$market;
        $venue->markets_by_id[$number]=[$market];
    }
    $venue->currencies_by_id=[3=>['code'=>'CAD','id'=>'3']];
    $scan=new ReflectionMethod(CcxtAccount::class,'scanTradesAndOpenOrders');
    $make=static function()use($venue,$dir):CcxtAccount {
        $reader=new CcxtAccount('ndax',Settings::validate([]),['account_id'=>'fixture'],$venue);
        $reader->historyDirectory($dir);
        (new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($reader,['requests_started'=>0,'requests_finished'=>0]);
        return $reader;
    };
    $run=static function($reader,int $since=0)use($venue,$scan):array {
        $venue->queries=[];
        return $scan->invoke($reader,array_keys($venue->markets),$since)[0];
    };
    $reader=$make();
    $saturated=false;
    try { (new ReflectionMethod(CcxtAccount::class,'readTransfers'))->invoke($reader,0); }
    catch (ccxt\ExchangeError $e) { $saturated=str_contains($e->getMessage(),'reached Depth'); }
    verifyNdax($saturated,'ledger rejects 10000 entries before filtering');
    $fills=$run($reader);
    verifyNdax(count($fills)===204 && count($venue->queries)===7 && $venue->queries[2]===[null,200,100],
        'one native traversal per source, including equal timestamps and shared trade IDs');
    verifyNdax($run($reader)===$fills && count($venue->queries)===3 && $venue->lists===2,
        'fresh account-wide recheck and fresh open orders');
    $another=$make();
    $run($another);
    verifyNdax(count($venue->queries)===7,'unaccepted proof cannot authorize a shortcut');
    $reader->acceptCapture(['complete'=>true,'capture_identity'=>$reader->historyIdentity(),'started_at_ms'=>0]);
    $warm=$make();
    verifyNdax($run($warm)===$fills && count($venue->queries)===3,'persisted equivalence still reads all pages');
    verifyNdax(count($run($warm,1700000000100))===4,'inclusive overlap applied after full proof verification');
    $venue->scenario='short';
    verifyNdax($run($warm)===$fills && count($venue->queries)===6,'incomplete account-wide list falls back to per-market history');
    $venue->scenario='normal';
    $run($make());
    verifyNdax(count($venue->queries)===7,'changed coverage retires the previously accepted digest');
    $venue->scenario='unsupported';
    verifyNdax($run($warm)===$fills && count($venue->queries)===5,'unsupported wide scope falls back to native per-market history');
    foreach (['denied'=>ccxt\PermissionDenied::class,'fee'=>RuntimeException::class,'duplicate'=>ccxt\ExchangeError::class] as $mode=>$class) {
        $venue->scenario=$mode;
        $exception=null;
        try { $run($warm); } catch (Throwable $e) { $exception=$e; }
        verifyNdax($exception instanceof $class && ($mode!=='denied' || count($venue->queries)===1),$mode.' blocks history acceptance');
    }
    $venue->scenario='normal';
    $writer=$make();
    $run($writer);
    $writer->acceptCapture(['complete'=>true,'capture_identity'=>$writer->historyIdentity(),'started_at_ms'=>0]);
    unset($writer);
    file_put_contents(glob($dir.'/ndax-coverage-*.json')[0],'{}');
    $run($make());
    verifyNdax(count($venue->queries)===7,'modified proof requires fresh qualification');
} finally {
    unset($reader,$another,$warm);
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    rmdir($dir);
}
