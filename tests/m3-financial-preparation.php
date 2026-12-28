<?php

declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use React\Promise\Deferred;
use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\{Accounting,HardPoints,FinancialGeneration,FinancialLease,FinancialPreparation,
    FinancialPreparationBusy,MovementDecisions,Numbers,Reconciler,Runtime,Settings};
use function React\Async\await;
use function React\Promise\resolve;

$checks=0;
function check(bool $ok,string $message):void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
function refuses(Closure $call,string $message,?string $contains=null):void {
    try { $call(); } catch (Throwable $error) {
        if ($contains!==null && !str_contains($error->getMessage(),$contains)) { throw $error; }
        check(true,$message);return;
    }
    check(false,$message);
}
function policy(string $id,string $quote='USD'):array {
    return ['account_id'=>$id,'valuation_quote'=>$quote,'history_since_ms'=>0,
        'api_key_env'=>'UNUSED_PREPARATION_KEY','secret_env'=>'UNUSED_PREPARATION_SECRET'];
}
function operation(string $id,string $kind,string $currency,string $amount,int $at,?string $hash=null,array $fees=[]):array {
    return ['id'=>$kind.':'.$id,'kind'=>$kind,'currency'=>$currency,'amount'=>$amount,'timestamp'=>$at,
        'txid'=>$hash,'address'=>null,'tag'=>null,'network'=>null,'fees'=>$fees];
}
function batch(array $ops,array $totals,int $at,array $trades=[]):array {
    $balances=[];$orders=[];
    foreach ($totals as $currency=>$total) { $balances[$currency]=['total'=>$total,'free'=>$total,'used'=>'0']; }
    ksort($balances);
    foreach ($trades as $trade) {
        $orders[]=['id'=>$trade['order'],'symbol'=>$trade['symbol'],'side'=>$trade['side'],
            'type'=>'LIMIT','status'=>'filled','amount'=>$trade['amount'],'filled'=>$trade['amount'],
            'price'=>$trade['price'],'cost'=>$trade['cost'],'timestamp'=>$trade['timestamp'],'client_order_id'=>null];
    }
    return ['complete'=>true,'since_ms'=>0,'started_at_ms'=>$at,'at_ms'=>$at,
        'orders'=>$orders,'trades'=>$trades,'operations'=>$ops,'balances'=>$balances,'prices'=>[],'markets'=>[]];
}
final class PreparationPrices
{
    public string $id='fixture';
    public array $has=['fetchOHLCV'=>true];
    public array $timeframes=['1m'=>'1m'];
    public array $markets=[];
    public array $calls=[];
    public int $closes=0;
    public ?Deferred $pending=null;
    public function __construct(public array $rates=[]) {
        foreach (array_keys($rates) as $symbol) { $this->markets[$symbol]=['symbol'=>$symbol]; }
    }
    public function load_markets():object { return resolve($this->markets); }
    public function fetch_ohlcv(string $symbol,string $period,int $since,int $limit):object {
        $this->calls[]=[$symbol,$since];
        if ($this->pending!==null) { return $this->pending->promise(); }
        $rate=$this->rates[$symbol]??null;
        if (is_array($rate)) { $rate=$rate[$since]??null; }
        return resolve($rate===null?[]:[[$since,$rate,$rate,$rate,$rate,'1']]);
    }
    public function close():void { ++$this->closes; }
}

$time=1700000000000;
// A deposit may already be behind a hard point when a sender first connects.
$root=sys_get_temp_dir().'/late-fx-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($root);
try {
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $target=$ledger->createAccount('fixture','Archived target');
    $market=$ledger->registerMarket($target,'BTC/USD','BTC','USD');
    $source=$ledger->createAccount('fixture','Late CAD sender',null,['BTC'=>'1']);
    $ledger->registerMarket($source,'BTC/CAD','BTC','CAD',null,['opening_lots'=>[
        ['id'=>'origin','quantity'=>'1','unit_cost'=>'100','acquired_at'=>'2020-01-01T00:00:00Z']]]);
    $settings=Settings::validate(['accounts'=>[policy($source,'CAD'),policy($target)]]);
    [$sp,$tp]=$settings['accounts'];
    $initial=batch([operation('old','deposit','BTC','1',$time,'late-hash')],['BTC'=>'1'],$time+1000);
    $initial['prices']['deposit:old']=['price'=>'99','source'=>'fixture','quote'=>'USD'];
    $r=new Reconciler($db);
    $r->apply($target,$initial,$tp);
    $hard=new HardPoints($db,$root);
    $point=$hard->capture($target);
    $initial['at_ms']=$point['cutoff_ms']+1;
    $hard->verifyPending($target,$initial);
    $hard->promote($target,$point['token']);
    $file=$root.'/hard-points/'.$target.'/'.$point['id'].'/hard.json';
    $hash=hash_file('sha256',$file);
    $r->apply($source,batch([operation('late','withdrawal','BTC','1',$time-500,'late-hash')],[],$time+2000),$sp);
    $service=new FinancialPreparation($db,$settings,$root);
    $suffix=batch([],['BTC'=>'1'],$point['cutoff_ms']+2000);
    $suffix['since_ms']=$point['cutoff_ms']+1;
    $prices=new PreparationPrices(['CAD/USD'=>'0.75']);
    $prepared=await($service->prepare($target,$suffix,$tp,$prices));
    $result=$service->apply($target,$prepared,$tp);
    check($result['reconciled'] && $ledger->marketLots($market)[0]['unit_cost']==='75'
        && hash_file('sha256',$file)===$hash,'late FX restores exact archived transfer cost without rewriting the hard point');
    $service->close();
} finally { Backup::removeTree($root); }

$db=new Database(':memory:');$ledger=new Ledger($db);$sql=new Accounting($db);
$source=$ledger->createAccount('fixture','Sender',null,['CAD'=>'500']);
$sourceMarket=$ledger->registerMarket($source,'BTC/CAD','BTC','CAD');
$target=$ledger->createAccount('fixture','Receiver');
$targetMarket=$ledger->registerMarket($target,'BTC/USD','BTC','USD');
$settings=Settings::validate(['accounts'=>[policy($source,'CAD'),policy($target)]]);
[$sourcePolicy,$targetPolicy]=$settings['accounts'];
$service=new FinancialPreparation($db,$settings);
$fills=[];
foreach ([['1','100','1'],['2','110','2']] as $index=>[$amount,$price,$fee]) {
    $fills[]=['id'=>'fill-'.$index,'order'=>'buy-'.$index,'symbol'=>'BTC/CAD','side'=>'BUY',
        'amount'=>$amount,'price'=>$price,'cost'=>Numbers::decimal(bcmul($amount,$price,24)),
        'fees'=>[['currency'=>'CAD','cost'=>$fee]],'timestamp'=>$time+$index*1000];
}
$out=operation('out','withdrawal','BTC','2.5',$time+3000,'shared-transfer',[['currency'=>'BTC','cost'=>'0.1']]);
$sent=batch([$out],['BTC'=>'0.4','CAD'=>'177'],$time+4000,$fills);
$sent=await($service->prepare($source,$sent,$sourcePolicy,null));
$early=batch([operation('in','deposit','BTC','2.5',$time+3500,'shared-transfer')],['BTC'=>'2.5'],$time+5000);
$beforeSender=await($service->prepare($target,$early,$targetPolicy,new PreparationPrices(['BTC/USD'=>'999'])));
check(!$service->planChanged($target,$beforeSender) && empty($beforeSender['transfer_rates']),
    'unmatched deposit needs no transfer quote');
check($service->apply($source,$sent,$sourcePolicy)['reconciled'],'shared preparation ingests actual BUY fees and the separate withdrawal expense');
check($service->planChanged($target,$beforeSender),
    'newly published matching withdrawal requires repricing even when original quote set was empty');
$in=operation('in','deposit','BTC','2.5',$time+3500,'shared-transfer');
$received=batch([$in],['BTC'=>'2.5'],$time+5000);
$prices=new PreparationPrices(['BTC/USD'=>'999','CAD/USD'=>'0.75']);$progress=[];
$prepared=await($service->prepare($target,$received,$targetPolicy,$prices,
    function(array $entry)use(&$progress):void { $progress[]=$entry; }));
check($prepared['prices'][$in['id']]['price']==='999'
    && $prepared['transfer_rates'][$in['id']]['CAD']['price']==='0.75',
    'funded preparation obtains historical deposit and source-quote evidence');
// A changed source receipt must invalidate only the tentative pricing work.
try {
    $db->transaction(function() use($db,$service,$target,$prepared,$targetPolicy) {
        $db->pdo()->exec("UPDATE operations SET lot_consumptions_json='{}' WHERE kind='withdrawal'");
        $service->apply($target,$prepared,$targetPolicy);
        throw new RuntimeException('Stale transfer plan accepted');
    });
} catch (RuntimeException $error) {
    check($error->getMessage()==='Transfer pricing dependencies changed during preparation.',
        'changed withdrawal consumption rejects prepared FX before attribution');
}
$result=$service->apply($target,$prepared,$targetPolicy);
check($result['reconciled'] && $ledger->accountState($target)['reconciled']
    && $result['prepared_revision']===$db->revision($target),
    'transfer attribution finishes before the target wallet and final revision are published');
$lots=$ledger->marketLots($targetMarket);
$costs=array_column($lots,'quantity','unit_cost');
check(($costs['83.25']??null)==='2' && ($costs['75.75']??null)==='0.5',
    'LIFO transfer lots preserve actual originating BUY costs with the audited historical FX rate');
check(count($result['transfer_links'])===1 && $result['transfer_links'][0]['linked']
    && $result['transfer_candidates']===[] && $result['transfer_blocks']===[],
    'the shared apply path performs unique managed-transfer matching');
check(in_array($source,$result['affected_accounts'],true) && in_array($target,$result['affected_accounts'],true)
    && !$ledger->accountState($source)['reconciled'],
    'the affected source remains invalidated pending its own fresh wallet capture');
check($sql->rows("SELECT id FROM orders WHERE side='SELL'")===[]
    && count($sql->rows('SELECT id FROM operations'))===2 && $prices->closes===0,
    'preparation adds no fake sale, duplicated fee or extra operation and leaves the shared reader open');
check(!str_contains(Numbers::json($progress),'deposit:in')
    && end($progress)['pricing']['deposits_finished']===1,
    'historical preparation progress keeps raw operation IDs private');
$revision=$db->revision($target);$calls=count($prices->calls);
$repeat=await($service->prepare($target,$received,$targetPolicy,$prices));
$again=$service->apply($target,$repeat,$targetPolicy);
check($again['reconciled'] && $again['transfer_links']===[] && $again['affected_accounts']===[]
    && $db->revision($target)===$revision && count($prices->calls)===$calls,
    'repeating the prepared transfer preserves basis and financial revision without new price requests');
check($service->apply($source,$sent,$sourcePolicy)['reconciled'] && $ledger->accountState($target)['reconciled'],
    'a fresh sender replay restores only its own readiness without disturbing the receiver');
$service->close();

// Receiving a managed transfer must not turn an unknown original basis into the
// receiver's convenient historical market estimate.
$db=new Database(':memory:');$ledger=new Ledger($db);
$source=$ledger->createAccount('fixture','Unknown sender',null,['BTC'=>'1']);
$ledger->registerMarket($source,'BTC/USD','BTC','USD',null,['opening_lots'=>[
    ['id'=>'unknown-origin','quantity'=>'1','unit_cost'=>null,'acquired_at'=>'2020-01-01T00:00:00Z']]]);
$target=$ledger->createAccount('fixture','Unknown receiver');$market=$ledger->registerMarket($target,'BTC/USD','BTC','USD');
$settings=Settings::validate(['accounts'=>[policy($source),policy($target)]]);[$sp,$tp]=$settings['accounts'];
$service=new FinancialPreparation($db,$settings);
$sent=batch([operation('unknown-out','withdrawal','BTC','1',$time,'unknown-hash')],[],$time+1000);
$service->apply($source,$sent,$sp);
$incoming=batch([operation('unknown-in','deposit','BTC','1',$time+10,'unknown-hash')],['BTC'=>'1'],$time+1001);
$incoming=await($service->prepare($target,$incoming,$tp,new PreparationPrices(['BTC/USD'=>'999'])));
$result=$service->apply($target,$incoming,$tp);
check($result['reconciled'] && !$ledger->marketState($market)['acquisition_cost_known']
    && $ledger->marketLots($market)[0]['unit_cost']===null,
    'unknown originating transfer cost remains unknown after an otherwise reconciled replay');
$service->close();

// Income keeps its receipt-time valuation and can retry an unavailable first
// value. It never requests a source-wallet FX rate or rewrites a known basis.
$db=new Database(':memory:');$ledger=new Ledger($db);
$id=$ledger->createAccount('kraken','Staking');$other=$ledger->createAccount('fixture','Other valuation');
$market=$ledger->registerMarket($id,'ETH/USD','ETH','USD');
$settings=Settings::validate(['accounts'=>[policy($id),policy($other,'CAD')]]);$account=$settings['accounts'][0];
$reward=operation('kraken-income:reward','deposit','ETH','1',$time,null,[['currency'=>'ETH','cost'=>'0.01']]);
$reward['income']=['kind'=>'staking_reward','source'=>'kraken_ledger','ledger_id'=>'reward',
    'ledger_type'=>'staking','ledger_subtype'=>'','asset'=>'XETH','basis_policy'=>'market_value_at_receipt'];
$income=batch([$reward],['ETH'=>'0.99'],$time+1000);$service=new FinancialPreparation($db,$settings);
$missing=new PreparationPrices(['ETH/USD'=>null,'CAD/USD'=>'0.75']);
$unpriced=await($service->prepare($id,$income,$account,$missing));
check($service->apply($id,$unpriced,$account)['reconciled'] && !$ledger->marketState($market)['acquisition_cost_known'],
    'missing historical income value remains unknown while exact wallet arithmetic is retained');
$priced=new PreparationPrices(['ETH/USD'=>'10','CAD/USD'=>'0.75']);
$retry=await($service->prepare($id,$income,$account,$priced));$service->apply($id,$retry,$account);
check($retry['prices'][$reward['id']]['at_ms']===$time && $ledger->marketLots($market)[0]['unit_cost']==='10'
    && $ledger->marketLots($market)[0]['quantity']==='0.99',
    'a later receipt-time estimate fills the missing income basis using net credited quantity');
check(array_column($priced->calls,0)===['ETH/USD'] && !isset($retry['transfer_rates']),
    'income preparation never asks for unrelated managed-wallet FX evidence');
$revision=$db->revision($id);$priced->rates['ETH/USD']='99';
$service->apply($id,await($service->prepare($id,$income,$account,$priced)),$account);
check($ledger->marketLots($market)[0]['unit_cost']==='10' && $db->revision($id)===$revision
    && count($priced->calls)===1,'known income basis is stable across repeat synchronization');
$service->close();

// The generic confirmed conversion uses the disposed asset at debit time,
// retaining its actual proceeds without pricing the received asset instead.
$db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Reviewed conversion');
$settings=Settings::validate(['accounts'=>[policy($id)]]);$account=$settings['accounts'][0];
$fund=operation('fund','deposit','BSV','1',$time);
$conversion=batch([$fund],['BTC'=>'0.02'],$time+200000);
$reference=hash('sha256','shared-conversion');$reviews=[];
foreach ([['BSV','1','out',$time+120000],['BTC','0.02','in',$time+120001]] as $n=>[$currency,$amount,$direction,$at]) {
    $reviews[]=['source_ref'=>hash('sha256','conversion-leg-'.$n),'kind'=>'transfer',
        'currency'=>$currency,'amount'=>$amount,'direction'=>$direction,'timestamp'=>$at,
        'ledger_type'=>'transfer','ledger_subtype'=>'','asset'=>$currency,'reference_hash'=>$reference,
        'reference_group'=>substr($reference,0,16),'reference_group_size'=>2,'fee_present'=>false,
        'reason'=>'transfer_origin_unresolved'];
}
$conversion['unclassified_movements']=$reviews;
$conversion['movement_scope']=['account'=>$id,'exchange'=>'fixture','since_ms'=>0];
$decisions=new MovementDecisions($db);$service=new FinancialPreparation($db,$settings);
$quotes=new PreparationPrices(['BSV/USD'=>[intdiv($time,60000)*60000=>'5',intdiv($time+120000,60000)*60000=>'8'],'BTC/USD'=>'999']);
refuses(fn()=>await($service->prepare($id,$conversion,$account,$quotes)),
    'unconfirmed conversion blocks shared preparation before historical pricing');
check($quotes->calls===[] && (new Accounting($db))->rows('SELECT id FROM operations')===[],
    'a movement proposal cannot create partial financial history');
$private=$decisions->prepare($id,$conversion,true);
$decisions->decide($id,$conversion,'confirm',$private['movement_proposals'][0]['confirm_token'],'Offline confirmed shared-reference fixture');
$prepared=await($service->prepare($id,$conversion,$account,$quotes));$result=$service->apply($id,$prepared,$account);
$market=(new Accounting($db))->rows("SELECT id FROM markets WHERE account_id=? AND symbol='BTC/USD'",[$id])[0]['id'];
$rate=array_values($prepared['movement_rates'])[0];
check($rate['at_ms']===$time+120000 && $rate['asset']==='BSV' && $rate['price']==='8'
    && $ledger->marketLots($market)[0]['unit_cost']==='400',
    'confirmed conversion values the debit at its own timestamp per actual net received unit');
check($result['reconciled'] && $ledger->expectedBalances($id)===['BTC'=>'0.02']
    && array_column($quotes->calls,0)===['BSV/USD','BSV/USD'],
    'conversion preparation retains actual proceeds and never substitutes their current market value');
$service->close();

// Interruptions and dependency changes while public reads are pending cannot
// authorize a snapshot, including changes that do not advance financial revision.
foreach (['revision','invalidation','close'] as $mode) {
    $db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Pending');
    $other=$ledger->createAccount('fixture','Dependency');
    $settings=Settings::validate(['accounts'=>[policy($id),policy($other)]]);$account=$settings['accounts'][0];
    $service=new FinancialPreparation($db,$settings);$reader=new PreparationPrices(['BTC/USD'=>'5']);
    $reader->pending=new Deferred();$input=batch([operation('pending','deposit','BTC','1',$time)],['BTC'=>'1'],$time+1000);
    $error=null;$completed=false;
    $promise=$service->prepare($id,$input,$account,$reader);
    $promise->then(function()use(&$completed):void {$completed=true;},function(Throwable $e)use(&$error):void {$error=$e;});
    if ($mode==='revision') { (new Accounting($db))->touch($other); }
    elseif ($mode==='invalidation') { (new Reconciler($db))->invalidate($other); }
    else { $service->close(); }
    $since=intdiv($time,60000)*60000;
    $reader->pending->resolve([[$since,'5','5','5','5','1']]);
    check(!$completed && $error instanceof RuntimeException
        && (new Accounting($db))->rows('SELECT id FROM operations')===[],
        $mode.' during historical preparation prevents a financial handoff');
    $service->close();
}

final class WaitingSnapshot
{
    public int $calls=0,$resets=0;
    public Deferred $pending;
    public bool $throwOnClose=false;
    public function __construct() { $this->pending=new Deferred(); }
    public function wsCapabilities():array { return []; }
    public function snapshot(array $context):object { ++$this->calls;return $this->pending->promise(); }
    public function resetRest():void { ++$this->resets; }
    public function close():void { if ($this->throwOnClose) { throw new RuntimeException('Fixture close failure'); } }
}
$db=new Database(':memory:');$ledger=new Ledger($db);$id=$ledger->createAccount('fixture','Runtime lease');
$settings=Settings::validate(['accounts'=>[policy($id)]]);$reader=new WaitingSnapshot();
$runtime=new Runtime($db,$settings,fn()=>$reader);$now=(int)floor(microtime(true)*1000);
$generation=FinancialGeneration::current($db,$id);$lease=FinancialLease::acquire($db);
$runtime->tick($now);
check($reader->calls===0 && FinancialGeneration::current($db,$id)===$generation,
    'busy financial ownership defers M3 capture without invalidating its current owner');
$lease->close();$runtime->tick($now+251);
refuses(fn()=>FinancialLease::acquire($db),'M3 retains financial ownership throughout an asynchronous capture');
refuses(fn()=>$runtime->command('deposit-basis',['operation'=>'unused']),
    'financial adjustment commands cannot interleave with a pending capture');
$reader->pending->resolve(batch([],[],$now+252));
$lease=FinancialLease::acquire($db);
check($reader->calls===1 && $runtime->status()['accounts'][$id]['rest_ok'],
    'completed M3 preparation releases ownership and publishes its reconciled state');
$lease->close();$runtime->close();
check($db->integrityCheck()['ok'],'shared preparation preserves ledger integrity');

foreach (['setup','snapshot'] as $phase) {
    $reader=new WaitingSnapshot();$heldDuringFailure=false;
    $runtime=new Runtime($db,$settings,fn()=>$reader,
        function(string $level,string $event)use($db,$phase,&$heldDuringFailure):void {
            if ($phase==='setup' && $event==='exchange_sync_started') { throw new RuntimeException('Fixture notification failure'); }
            if ($event==='exchange_sync_failed') {
                try { $probe=FinancialLease::acquire($db);$probe->close(); }
                catch (FinancialPreparationBusy) { $heldDuringFailure=true; }
            }
        });
    $runtime->tick($now);
    if ($phase==='snapshot') { $reader->pending->reject(new RuntimeException('Fixture snapshot failure')); }
    $lease=FinancialLease::acquire($db);
    check($heldDuringFailure && !$runtime->status()['accounts'][$id]['sync']['in_progress'],
        $phase.' failure invalidates under the same owner and then releases the lease');
    $lease->close();$runtime->close();
}
$reader=new WaitingSnapshot();$reader->throwOnClose=true;
$runtime=new Runtime($db,$settings,fn()=>$reader);$runtime->tick($now);
refuses(fn()=>$runtime->close(),'a failing transport close cannot prevent ownership cleanup','Fixture close failure');
$lease=FinancialLease::acquire($db);$reader->pending->resolve(batch([],[],$now+1));
check(!$runtime->status()['accounts'][$id]['sync']['in_progress'] && !$ledger->accountState($id)['reconciled'],
    'shutdown releases the lease and a late snapshot cannot restore readiness');
$lease->close();

// A stale REST capture is discarded before importing any history or delivering a wallet.
$db=new Database(':memory:');$ledger=new Ledger($db);
$id=$ledger->createAccount('fixture','Snapshot under review');
$other=$ledger->createAccount('fixture','Transfer dependency');
$settings=Settings::validate(['accounts'=>[policy($id)]]);
$reader=new WaitingSnapshot();$walletUpdates=0;
$runtime=new Runtime($db,$settings,fn()=>$reader,onWalletReview:static function()use(&$walletUpdates){ ++$walletUpdates; });
foreach ([$other,$id,$other] as $i=>$changed) {
    $reader->pending=new Deferred();
    $runtime->tick($now+100000*($i+1));
    (new Reconciler($db))->invalidate($changed);
    $reader->pending->resolve(batch([operation('discard','deposit','BTC','1',$time)],['BTC'=>'1'],$now+1000));
    $state=$runtime->status()['accounts'][$id];
    check(!$state['rest_ok'] && $state['state']==='RECONCILING' && $state['failures']===0
        && $state['snapshot_retries']===$i+1 && $state['snapshot_changes']===[$changed=>'invalidation']
        && $state['warning']===($i===2?'repeated_snapshot_changes':'snapshot_superseded')
        && !$reader->resets && !$walletUpdates && !$ledger->accountState($id)['reconciled']
        && (new Accounting($db))->rows('SELECT id FROM operations')===[],
        'Interrupted capture '.($i+1).' preserves the guard, identifies the change and avoids a REST reset');
}
$reader->pending=new Deferred();$runtime->tick($now+400000);
$reader->pending->resolve(batch([],[],$now+400000));
$state=$runtime->status()['accounts'][$id];
check($state['rest_ok'] && !$state['warning'] && !isset($state['snapshot_retries']) && $walletUpdates===1,
    'Only a fresh consistent retry clears the conflict and publishes a wallet');
$runtime->close();

// Matching cached source evidence does not repair that account's credentials.
$db=new Database(':memory:');$ledger=new Ledger($db);
$source=$ledger->createAccount('fixture','Auth blocked sender',null,['BTC'=>'1']);
$ledger->registerMarket($source,'BTC/USD','BTC','USD',null,['opening_lots'=>[
    ['id'=>'known-origin','quantity'=>'1','unit_cost'=>'7','acquired_at'=>'2020-01-01T00:00:00Z']]]);
$target=$ledger->createAccount('fixture','Connected receiver');$market=$ledger->registerMarket($target,'BTC/USD','BTC','USD');
$settings=Settings::validate(['accounts'=>[policy($source),policy($target)]]);
(new Reconciler($db))->apply($source,batch([
    operation('blocked-out','withdrawal','BTC','1',$time,'blocked-source-hash')],[],$time+1000),$settings['accounts'][0]);
$reader=new WaitingSnapshot();
$runtime=new Runtime($db,$settings,function($exchange,$all,$account)use($source,$reader) {
    if ($account['account_id']===$source) { throw new ccxt\AuthenticationError('Fixture unavailable credentials'); }
    return $reader;
});
$runtime->tick($now);
$reader->pending->resolve(batch([operation('blocked-in','deposit','BTC','1',$time+10,'blocked-source-hash')],['BTC'=>'1'],$now));
$runtime->tick($now+1000);
$state=$runtime->status()['accounts'];
check($state[$source]['state']==='AUTH_BLOCKED' && !$state[$source]['rest_ok']
    && $state[$target]['rest_ok'] && $ledger->marketLots($market)[0]['unit_cost']==='7',
    'post-transfer rescheduling preserves authentication blocks on affected source accounts');
$runtime->close();

$db=new Database(':memory:');$ledger=new Ledger($db);
$first=$ledger->createAccount('fixture','Noisy first account');
$second=$ledger->createAccount('fixture','Second account');
$settings=Settings::validate(['accounts'=>[policy($first),policy($second)]]);
$readers=[$first=>new WaitingSnapshot(),$second=>new WaitingSnapshot()];
$runtime=new Runtime($db,$settings,fn($exchange,$all,$account)=>$readers[$account['account_id']]);
$runtime->tick($now);
(new Reconciler($db))->invalidate($first);
$readers[$first]->pending->resolve(batch([],[],$now+1));
$readers[$first]->pending=new Deferred();
$runtime->command('exchange-refresh',['account'=>$first]);
$runtime->tick($now+2000);
check($readers[$first]->calls===2 && $readers[$second]->calls===1
    && $runtime->status()['accounts'][$second]['sync']['in_progress'],
    'independent owners keep the second capture running through a first-account retry');
$readers[$second]->pending->resolve(batch([],[],$now+2001));
$runtime->close();

// Queue only the first capture. The first reader stays active as the second starts.
$oldGap=getenv('TRADEMINATOR_STARTUP_GAP_MS');
try {
    putenv('TRADEMINATOR_STARTUP_GAP_MS=5000');
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $a=$ledger->createAccount('fixture','A');$b=$ledger->createAccount('fixture','B');
    $settings=Settings::validate(['accounts'=>[policy($a),policy($b)]]);
    $readers=[$a=>new WaitingSnapshot(),$b=>new WaitingSnapshot()];
    $runtime=new Runtime($db,$settings,fn($exchange,$all,$account)=>$readers[$account['account_id']]);
    $runtime->tick($now);$runtime->tick($now+4999);
    check($readers[$a]->calls===1 && !$readers[$b]->calls,'startup deadline gates only queued REST work');
    $runtime->tick($now+5000);
    check($readers[$b]->calls===1 && $runtime->status()['accounts'][$a]['sync']['in_progress'],
        'staggered captures still overlap');
    $runtime->close();
} finally { putenv('TRADEMINATOR_STARTUP_GAP_MS'.($oldGap===false?'':'='.$oldGap)); }

// The slow capture must survive repeated failures of an independent peer.
foreach ([false,true] as $changeRevision) {
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $first=$ledger->createAccount('fixture','Slow');
    $second=$ledger->createAccount('fixture','Retrying');
    $settings=Settings::validate(['accounts'=>[policy($first),policy($second)]]);
    $readers=[$first=>new WaitingSnapshot(),$second=>new WaitingSnapshot()];
    $runtime=new Runtime($db,$settings,fn($exchange,$all,$account)=>$readers[$account['account_id']]);
    $runtime->tick($now);
    if ($changeRevision) { (new Accounting($db))->touch($second); }
    $readers[$second]->pending->reject(new RuntimeException('peer failed'));
    $readers[$first]->pending->resolve(batch([],[],$now+1));
    $states=$runtime->status()['accounts'];
    check(!$states[$second]['rest_ok'] && $states[$first]['rest_ok']===!$changeRevision,
        $changeRevision?'Peer failure cannot mask a changed financial revision':'Unrelated local failure cannot starve a slow capture');
    $runtime->close();
}
require_once __DIR__.'/movement-fixture.php';
foreach ([false,true] as $foreignWrite) {
    $db=new Database(':memory:'); $ledger=new Ledger($db);
    $slow=$ledger->createAccount('bitso','Slow'); $peer=$ledger->createAccount('kraken','Review');
    $settings=Settings::validate(['accounts'=>[policy($slow),policy($peer)]]);
    $readers=[$slow=>new WaitingSnapshot(),$peer=>new WaitingSnapshot()];
    $runtime=new Runtime($db,$settings,fn($exchange,$all,$account)=>$readers[$account['account_id']]);
    $runtime->tick($now);
    $readers[$peer]->pending->resolve(rawBatch($peer));
    $items=$runtime->reviews('reviews.account',['account'=>$peer])['items'];
    $ticket=array_values(array_filter($items,fn($i)=>isset($i['confirm'])))[0]['confirm'];
    $runtime->reviews('reviews.action',['account'=>$peer,'action'=>'confirm','confirm'=>true,
        'reason'=>'Fixture review','ticket'=>$ticket]);
    $readers[$peer]->pending=new Deferred();
    $rev=$db->revision($peer);
    $runtime->tick($now+10000);
    $readers[$peer]->pending->resolve(rawBatch($peer));
    check($db->revision($peer)===$rev+1,'One review annotation committed');
    if ($foreignWrite) { (new Accounting($db))->touch($peer); }
    $readers[$slow]->pending->resolve(batch([],[],$now+11000));
    check($runtime->status()['accounts'][$slow]['rest_ok']===!$foreignWrite,
        $foreignWrite?'Review cannot hide another financial write':'Independent review preserves slow snapshot');
    $runtime->close();
}
echo json_encode(['suite'=>'m3-financial-preparation','status'=>'passed','checks'=>$checks,
    'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
