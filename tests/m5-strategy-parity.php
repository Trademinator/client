<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\Reconciler;
use Trademinator\Client\M4\{Decimal as D,Engine,PaperConfig,Settings as PaperSettings};
use Trademinator\Client\M5\{AccountingPort,Authorization,Comptability,ExchangePort,Execution,Journal,PaperDecision,Qualification,ServerSignal,Strategy,StrategyLedger,StrategyProvider};

const PARITY_SUBSCRIPTION='00000000-0000-4000-8000-000000000014';

$checks=0;
function parityCheck(bool $value,string $name):void
{
    global $checks;
    if (!$value) { throw new RuntimeException('FAIL '.$name); }
    ++$checks;echo 'PASS '.$name.PHP_EOL;
}
function parityDecimal(string $actual,string $expected,string $name):void
{
    parityCheck(D::cmp($actual,$expected)===0,$name);
}
function parityRefuses(callable $work,string $name):void
{
    try { $work(); } catch (Throwable) { parityCheck(true,$name);return; }
    parityCheck(false,$name);
}
function parityRules(array $overrides=[]):array
{
    return array_replace(['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1',
        'highest_fee'=>'0.02','fee_asset'=>'quote','buy_gtd'=>false],$overrides);
}
function parityWallet(string $usd='1000',string $btc='0'):array
{
    return ['BTC'=>['free'=>$btc,'used'=>'0','total'=>$btc],'USD'=>['free'=>$usd,'used'=>'0','total'=>$usd]];
}
function parityContext(int $now=180000):array
{
    return ['now_ms'=>$now,'slot_ms'=>$now,'next_evaluation_ms'=>$now+60000,'expires_at_ms'=>$now+60000,'stale_ms'=>30000];
}
function parityEvidence(array $overrides=[]):array
{
    return array_replace(['book'=>['bids'=>[['98.73','10']],'asks'=>[['100.37','10']],'observed_at_ms'=>180000],
        'candles'=>[[0,'110','110','110','110','10'],[60000,'105','105','105','105','10'],[120000,'100','100','100','100','10']],
        'risk'=>['risk_factor'=>'0.25','algorithm_version'=>'questionnaire-risk-v1','source'=>'default'],
        'quote_markets'=>2,'campaign'=>null,'period_ms'=>60000,'volume_participation'=>'0.1','minimum_profit'=>'0','policy'=>'two_order'],$overrides);
}
function paritySignal(string $side='buy'):array
{
    $answer=['api_version'=>1,'market'=>['subscription_id'=>PARITY_SUBSCRIPTION,'active'=>true,
        'exchange'=>['class'=>'bitso'],'symbol'=>'BTC/USD','period'=>'1m','signal'=>[
            'id'=>'00000000-0000-4000-8000-000000000015','model_id'=>'00000000-0000-4000-8000-000000000016',
            'period'=>'1m','action'=>$side,'reason'=>'supported','evidence_status'=>'supported','is_current_model'=>true,
            'is_fresh'=>true,'decision_at_ms'=>180000,'recorded_at_ms'=>180000,'expires_at_ms'=>240000,'confidence'=>null]]];
    if ($side==='sell') {
        $source=&$answer['market']['signal'];
        $source['confidence']=0.60;
        $source['backup_context']=['supported'=>true,'context_id'=>'fixture','period_ms'=>30000,
            'server_atr'=>'1','local_atr'=>'1','candles'=>[[150000,'4','4.5','3.9','4','1']],
            'observed'=>[150000,'4','4.5','3.9','4','1'],'elapsed_ms'=>30000];
        $source['backup_answers']=[['comparable'=>true,'action'=>'sell','confidence'=>0.70,'model_id'=>$source['model_id'],
            'context_id'=>'fixture','projected_at_ms'=>210000,'price'=>'4.51']];
        unset($source);
    }
    $provider=new ServerSignal(PARITY_SUBSCRIPTION,'1m',static fn():array=>$answer,static fn():int=>180000);
    return $provider(['account_id'=>'offline-fixture','exchange'=>'bitso','symbol'=>'BTC/USD']);
}

/** Offline transport double. It has no CCXT object, credentials or networking. */
final class ParityVenue implements ExchangePort
{
    public array $orders=[],$submissions=[],$log=[];
    public string $mainResult='open';
    public function __construct(public array $wallet,public array $marketRules) {}
    public function rules(array $market):array { return $this->marketRules; }
    public function balances(array $market):array { return $this->wallet; }
    public function openOrders(array $market):array
    {
        return array_values(array_map(static fn(array $row):string=>$row['id'],array_filter($this->orders,
            static fn(array $row):bool=>$row['symbol']===$market['symbol']&&in_array($row['status'],['open','partially_filled'],true))));
    }
    public function order(array $market,string $id):array
    {
        return $this->orders[$id]??throw new RuntimeException('Unknown offline order.');
    }
    public function cancel(array $market,string $id):void
    {
        $order=$this->orders[$id];
        if ($order['side']==='BUY' && D::cmp($this->wallet['USD']['used'],'0')>0) {
            $released=D::mul($order['price'],D::sub($order['amount'],$order['filled']));
            $this->wallet['USD']['free']=D::value(D::add($this->wallet['USD']['free'],$released));
            $this->wallet['USD']['used']=D::value(D::sub($this->wallet['USD']['used'],$released));
        }
        $this->orders[$id]['status']='cancelled';$this->log[]='cancel';
    }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array
    {
        if ($beforeWrite===null) { throw new RuntimeException('Missing financial submission guard.'); }
        $beforeWrite();
        $id='fixture-exchange-'.(count($this->submissions)+1);
        $this->submissions[]=$order;$this->log[]='submit:'.$order['role'];
        $status=$order['role']==='main'&&$this->mainResult==='rejected'?'rejected':'open';
        $this->orders[$id]=['id'=>$id,'symbol'=>$market['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','status'=>$status,'amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
        if ($order['role']==='main'&&$this->mainResult==='uncertain') { throw new RuntimeException('Offline lost Main acknowledgement.'); }
        return ['id'=>$id];
    }
}

/** Each scenario owns a new fixture ledger. No user configuration or ledger is opened. */
function parityFixture(string $directory,array $wallet,array $rules,array $lots=[],array $history=[]):array
{
    static $sequence=0;++$sequence;
    $db=new Database($directory.'/fixture-'.$sequence.'.sqlite');$ledger=new Ledger($db);
    $id=$ledger->createAccount('bitso','offline-parity',null,
        $history['opening_balances']??['BTC'=>$wallet['BTC']['total'],'USD'=>$wallet['USD']['total']]);
    $mid=$ledger->registerMarket($id,'BTC/USD','BTC','USD',options:['opening_lots'=>$lots]);
    $other=$ledger->registerMarket($id,'ETH/USD','ETH','USD');
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE',subscription_id=? WHERE id=?")->execute([PARITY_SUBSCRIPTION,$mid]);
    $db->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$other]);
    $market=['account_id'=>$id,'exchange'=>'bitso','symbol'=>'BTC/USD'];
    $settings=['account_id'=>$id,'history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]];
    $venue=new ParityVenue($wallet,$rules);
    $snapshot=static fn():array=>['complete'=>true,'started_at_ms'=>180000,'at_ms'=>180000,
        'orders'=>$history['orders']??array_values($venue->orders),'trades'=>$history['trades']??[],
        'operations'=>[],'markets'=>[],'balances'=>$venue->wallet,'prices'=>[]];
    $accounting=new Comptability($db,$settings,$snapshot);
    $journal=new Journal($directory.'/journal-'.$sequence);
    $authorization=new Authorization(['enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>[$market]]);
    $qualification=new Qualification([$market+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);
    $execution=new Execution($journal,$venue,$accounting,$authorization,$qualification,static fn():int=>180000);
    return compact('db','ledger','market','accounting','venue','journal','execution','settings','snapshot');
}
function parityProvider(array $fixture,array $evidence,array $context):StrategyProvider
{
    return new StrategyProvider(new StrategyLedger($fixture['db']),$fixture['market'],PARITY_SUBSCRIPTION,'1m',
        static fn(string $kind):array=>match($kind) {
            'risk'=>['api_version'=>1,...$evidence['risk']],
            'candles'=>$evidence['candles'],
            'book'=>['bids'=>$evidence['book']['bids'],'asks'=>$evidence['book']['asks'],'timestamp'=>$evidence['book']['observed_at_ms']],
            default=>throw new RuntimeException('Unexpected offline strategy read.'),
        },static fn():int=>$context['now_ms'],[
            'policy'=>$evidence['policy'],'stale_ms'=>$context['stale_ms'],
            'volume_participation'=>$evidence['volume_participation'],'minimum_profit'=>$evidence['minimum_profit'],
        ],hypothetical:static fn(array $body)=>['comparable'=>true,'action'=>$evidence['fixture_action']??'sell','confidence'=>0.70,
            'model_id'=>$body['model_id'],'context_id'=>$body['context_id'],'projected_at_ms'=>$body['projected_at_ms'],
            'price'=>$body['candle'][4]]);
}
function parityPaper(array $fixture,array $signal,array $evidence,array $context):array
{
    $accounting=$fixture['accounting'];$market=$fixture['market'];
    return $accounting->withOwnership($market,function()use($fixture,$accounting,$market,$signal,$evidence,$context):array {
        $accounting->reconcile($market,[],$context['now_ms']);
        $before=$fixture['ledger']->accountSnapshot($market['account_id'],true);
        $provider=parityProvider($fixture,$evidence,$context);
        $provider($market,$signal,$fixture['venue']->marketRules,$fixture['venue']->wallet,
            array_intersect_key($context,array_flip(['slot_ms','next_evaluation_ms','expires_at_ms'])));
        $input=$provider->snapshot();
        $report=(new PaperDecision($accounting,new StrategyLedger($fixture['db'])))->replay($input);
        parityCheck($report['input_sha256']===$provider->report()['input_sha256'],'paper replay digest matches the actual provider snapshot');
        parityCheck($before===$fixture['ledger']->accountSnapshot($market['account_id'],true),'paper decision reads prepared M3 without changing financial state');
        parityCheck($fixture['venue']->submissions===[]&&$fixture['venue']->log===[],'paper decision never submits or cancels through the venue');
        return $report;
    });
}
function parityLive(array $fixture,array $signal,array $evidence,array $context):array
{
    return $fixture['execution']->evaluate($fixture['market'],$context['slot_ms'],$context['next_evaluation_ms'],
        static fn():array=>$signal,parityProvider($fixture,$evidence,$context));
}
function parityOrders(array $result):array
{
    return array_map(static fn(array $order):array=>array_diff_key($order,array_flip(['exchange_order_id','parent_id','status'])),$result['orders']);
}

$directory=sys_get_temp_dir().'/tm-m5214-parity-'.bin2hex(random_bytes(8));Backup::ensureDirectory($directory);
try {
    $context=parityContext();$signal=paritySignal();$evidence=parityEvidence();
    // Exercise the actual live coordinator, journal, M3 lease and profit gates offline.
    $pair=parityFixture($directory,parityWallet(),parityRules(['highest_fee'=>'0']));
    $pair['venue']->wallet['USD']=['free'=>'932','used'=>'68','total'=>'1000'];
    foreach (['main'=>['98','0.5'],'backup'=>['95','0.2']] as $role=>[$price,$amount]) {
        $pair['venue']->orders[$role]=['id'=>$role,'symbol'=>'BTC/USD','side'=>'BUY','type'=>'LIMIT',
            'status'=>'open','amount'=>$amount,'filled'=>'0','price'=>$price,'cost'=>'0','timestamp'=>1000,'client_order_id'=>null];
        $pair['journal']->remember($pair['market'],$role,compact('role','price')+['side'=>'buy'],$role==='backup'?'main':null,null,240000);
    }
    $pair['journal']->mark($pair['market'],170000,'awaiting_evaluation',['main','backup'],170000);
    $review=$signal;
    $review['evidence']['detail']['market']['signal']['confidence']=0.6;
    $review['evidence']['detail']['market']['signal']['backup_context']=['supported'=>true,'context_id'=>'fixture','period_ms'=>30000,
        'server_atr'=>'6','local_atr'=>'6','candles'=>[[150000,'100','101','95','100','1']],
        'observed'=>[150000,'100','101','95','100','1'],'elapsed_ms'=>30000];
    $result=parityLive($pair,$review,['fixture_action'=>'buy']+$evidence,$context);
    parityCheck($pair['venue']->log===['cancel','submit:main'] && ($result['retained']??[])===['backup']
        && $pair['journal']->identity($pair['market'],'backup')['parent_id']==='fixture-exchange-1'
        && D::cmp($result['orders'][0]['quantity'],'1.06')===0,'Main replacement preserves Backup and uses reconciled funds once');
    $buy=parityFixture($directory,parityWallet(),parityRules());
    $paper=parityPaper($buy,$signal,$evidence,$context);
    parityCheck($paper['version']==='m5-paper-decisions-v2'&&$paper['strategy_version']==='m5-strategy-v2'
        &&$paper['scope']==='decision_planning','paper decisions carry their separate strategy and decision contract versions');
    parityCheck($paper['legacy_engine_version']==='m4-paper-v1'&&!$paper['legacy_equivalence']
        &&count($paper['legacy_differences'])===2,'report identifies both deliberate differences from frozen M4');
    parityCheck(!$paper['fills_simulated']&&!$paper['profit_simulated']&&!$paper['live_execution_qualified']
        &&$paper['exchange_orders_submitted']===0&&$paper['exchange_orders_cancelled']===0,'decision parity cannot claim fill simulation, profit or live qualification');
    parityCheck(!$paper['main_acceptance_assumed']&&$paper['backup_prerequisite']==='verified_main_acceptance',
        'projected Backup discloses its Main acceptance prerequisite');
    parityCheck(count($paper['orders'])===1,'absence of comparable BUY inference preserves Main');
    parityDecimal($paper['orders'][0]['price'],'100','M5 BUY Main rounds the raw ask down');
    // Independent arithmetic: (1000 / 2 * .25) / (100 * 1.02), rounded down to .01.
    parityDecimal($paper['orders'][0]['quantity'],'1.22','BUY Main obeys independently calculated distributed risk quantity');
    parityDecimal($paper['orders'][0]['reserve_amount'],'124.44','BUY Main reserves its independently calculated quote fee');
    parityDecimal(D::sub('125',$paper['orders'][0]['reserve_amount']),'0.56','BUY capacity remaining below one tradable step');
    $buy['accounting']->withOwnership($buy['market'],function()use($buy,$signal,$evidence,$context,$paper):void {
        $buy['accounting']->reconcile($buy['market'],[],$context['now_ms']);
        $planner=new PaperDecision($buy['accounting'],new StrategyLedger($buy['db']));
        $provider=parityProvider($buy,$evidence,$context);
        $provider($buy['market'],$signal,$buy['venue']->marketRules,$buy['venue']->wallet,
            array_intersect_key($context,array_flip(['slot_ms','next_evaluation_ms','expires_at_ms'])));
        $capture=$provider->snapshot();
        foreach (['algorithm','revision','missing'] as $variant) {
            $oldProfit=$capture;
            if ($variant==='missing') { unset($oldProfit['profit']); }
            elseif ($variant==='algorithm') { $oldProfit['profit']['algorithm']='m4-paper-v1'; }
            else { $oldProfit['profit']['package']['reference']=str_repeat('0',40); }
            parityRefuses(fn()=>$planner->replay($oldProfit),'rejects incompatible profit capture: '.$variant);
        }
        parityRefuses(fn()=>(new PaperDecision($buy['accounting']))->replay($capture),
            'replay cannot substitute current accounting for the captured strategy ledger');
        $unscoped=new class implements AccountingPort {
            public bool $touched=false;
            public function withOwnership(array $market,callable $work):mixed { $this->touched=true;return $work(); }
            public function reconcile(array $market,array $exchangeIds,int $afterMs):array { $this->touched=true;return []; }
            public function invalidate(array $market):void { $this->touched=true; }
            public function assertCurrent(array $market):void { $this->touched=true; }
            public function sellCapacity(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase):string { $this->touched=true;return '0'; }
        };
        parityRefuses(fn()=>(new PaperDecision($unscoped,new StrategyLedger($buy['db'])))->replay($capture),
            'an accounting port without a ledger scope contract cannot replay captures');
        parityCheck(!$unscoped->touched,'missing ledger scope is rejected before any accounting work');
        $reordered=$capture;$reordered['evidence']=array_reverse($capture['evidence'],true);
        $same=$planner->replay($reordered);
        parityCheck($same['input_sha256']===$paper['input_sha256'],'evidence digest is stable across object key ordering');
        $changed=array_replace($capture['evidence'],['volume_participation'=>'0.05']);
        $different=$planner->plan($buy['market'],$signal,$buy['venue']->marketRules,$buy['venue']->wallet,$changed,$capture['context']);
        parityCheck($different['input_sha256']!==$paper['input_sha256'],'evidence digest binds the exact strategy inputs');
        $tampered=$capture;$tampered['evidence']=$changed;
        parityRefuses(fn()=>$planner->replay($tampered),'changed capture input cannot reuse its earlier digest');
        $future=$capture;$future['strategy_version']='m5-strategy-v999';
        parityRefuses(fn()=>$planner->replay($future),'an unsupported future strategy contract is not replayed');
        $legacy=$capture;$legacy['strategy_version']='m4-paper-v1';
        parityRefuses(fn()=>$planner->replay($legacy),'legacy paper strategy cannot be relabelled as a current capture');
        $incomplete=$capture;unset($incomplete['balances']);
        parityRefuses(fn()=>$planner->replay($incomplete),'a decision capture requires the complete wallet evidence');
        foreach (['quote_markets'=>1,'campaign'=>['side'=>'buy','quantity'=>'2','value'=>'196','last_price'=>'98'],'local_fingerprint'=>str_repeat('0',64)] as $field=>$value) {
            $mismatch=$capture;$mismatch['evidence'][$field]=$value;
            $hashInput=array_intersect_key($mismatch,array_flip(['profit','strategy_version','market','signal','rules','balances','evidence','context']));
            $mismatch['input_sha256']=PaperConfig::fingerprint($hashInput);
            parityRefuses(fn()=>$planner->replay($mismatch),'a matching digest cannot replace local '.$field.' provenance');
        }
        $subscriptionMismatch=$capture;$subscriptionMismatch['subscription']='00000000-0000-4000-8000-000000000099';
        parityRefuses(fn()=>$planner->replay($subscriptionMismatch),'capture subscription metadata must match the bound Server signal');
        $wrong=array_replace($buy['market'],['account_id'=>'another-account']);
        parityRefuses(fn()=>$planner->plan($wrong,$signal,$buy['venue']->marketRules,$buy['venue']->wallet,$evidence,$context),'a different account cannot borrow prepared accounting');
        parityRefuses(fn()=>$planner->plan($buy['market'],$signal,$buy['venue']->marketRules,$buy['venue']->wallet,['version'=>'m4-paper-v1','balances'=>[]],$context),'frozen M4 state cannot be relabelled as current strategy evidence');
        (new Reconciler($buy['db']))->invalidate($buy['market']['account_id']);
        parityRefuses(fn()=>$planner->replay($capture),'a matching capture digest cannot replace current financial evidence');
    });
    $live=parityLive($buy,$signal,$evidence,$context);
    parityCheck($paper['orders']===parityOrders($live),'real M5 coordinator matches paper prices quantities fees and reservations exactly');
    parityCheck($paper['input_sha256']===$live['strategy']['input_sha256'],
        'coordinator provenance matches the exact versioned paper decision evidence');
    parityCheck(count($buy['venue']->submissions)===1&&$buy['venue']->orders['fixture-exchange-1']['status']==='open',
        'M5 keeps accepted Main without comparable inference');
    parityCheck(array_column($live['orders'],'exchange_order_id')===['fixture-exchange-1'],
        'execution identity remains venue-issued while paper orders have no identity');
    parityCheck(!isset($paper['orders'][0]['exchange_order_id'])&&!isset($paper['orders'][1]['exchange_order_id']),
        'paper decision never fabricates exchange order identifiers');

    $revised=parityFixture($directory,parityWallet(),parityRules());
    $oldCapture=$revised['accounting']->withOwnership($revised['market'],function()use($revised,$signal,$evidence,$context):array {
        $revised['accounting']->reconcile($revised['market'],[],$context['now_ms']);
        $provider=parityProvider($revised,$evidence,$context);
        $provider($revised['market'],$signal,$revised['venue']->marketRules,$revised['venue']->wallet,
            array_intersect_key($context,array_flip(['slot_ms','next_evaluation_ms','expires_at_ms'])));
        return $provider->snapshot();
    });
    $oldCopy=new Database($directory.'/old-financial-copy.sqlite');
    (new Ledger($oldCopy))->restoreAccountSnapshot($revised['ledger']->accountSnapshot($revised['market']['account_id'],true));
    parityCheck((new StrategyLedger($oldCopy))->snapshot($revised['market'])['fingerprint']===$oldCapture['evidence']['local_fingerprint'],
        'isolated old copy retains the same account IDs and original capture fingerprint');
    $oldRevision=$revised['db']->revision($revised['market']['account_id']);
    $revised['db']->pdo()->prepare('UPDATE exchange_accounts SET revision=revision+1 WHERE id=?')->execute([$revised['market']['account_id']]);
    $newAccounting=new Comptability($revised['db'],$revised['settings'],$revised['snapshot']);
    $newAccounting->withOwnership($revised['market'],function()use($revised,$newAccounting,$oldCopy,$oldCapture,$oldRevision,$signal,$evidence,$context):void {
        $newAccounting->reconcile($revised['market'],[],$context['now_ms']);$newAccounting->assertCurrent($revised['market']);
        parityCheck($revised['db']->revision($revised['market']['account_id'])>$oldRevision,
            'new accounting is freshly reconciled at a later financial revision');
        parityRefuses(fn()=>(new PaperDecision($newAccounting,new StrategyLedger($revised['db'])))->replay($oldCapture),
            'an older capture cannot be replayed against a freshly reconciled later financial revision');
        $mixed=new PaperDecision($newAccounting,new StrategyLedger($oldCopy));
        parityRefuses(fn()=>$mixed->replay($oldCapture),
            'old-copy provenance cannot be combined with a different current accounting database');
        parityRefuses(fn()=>$mixed->plan($oldCapture['market'],$oldCapture['signal'],$oldCapture['rules'],$oldCapture['balances'],
            $oldCapture['evidence'],$oldCapture['context']),'direct planning with a supplied ledger also requires the same accounting database');
        $provider=parityProvider($revised,$evidence,$context);
        $provider($revised['market'],$signal,$revised['venue']->marketRules,$revised['venue']->wallet,
            array_intersect_key($context,array_flip(['slot_ms','next_evaluation_ms','expires_at_ms'])));
        $freshCapture=$provider->snapshot();
        $freshReport=(new PaperDecision($newAccounting,new StrategyLedger($revised['db'])))->replay($freshCapture);
        parityCheck($freshReport['capture_ledger_verified']&&$freshReport['input_sha256']===$freshCapture['input_sha256'],
            'fresh capture succeeds when provenance and accounting share the exact database');
    });

    $baseFee=parityFixture($directory,parityWallet(),parityRules(['fee_asset'=>'get']));
    $basePaper=parityPaper($baseFee,$signal,$evidence,$context);
    parityDecimal($basePaper['orders'][0]['quantity'],'1.25','received-base BUY fee does not inflate quote spend');
    parityCheck(count($basePaper['orders'])===1,'received-base Main exhausts the pair cap');
    parityCheck($basePaper['orders']===parityOrders(parityLive($baseFee,$signal,$evidence,$context)),'received-base fee convention has identical paper and execution decisions');

    $small=parityFixture($directory,parityWallet('5'),parityRules());
    $smallPaper=parityPaper($small,$signal,$evidence,$context);$smallLive=parityLive($small,$signal,$evidence,$context);
    parityCheck($smallPaper['orders']===[]&&$smallLive['orders']===[]&&$small['venue']->submissions===[],
        'exchange minimum cannot enlarge an underfunded risk quantity or release Backup');

    $mainOnly=parityFixture($directory,parityWallet(),parityRules());$mainEvidence=array_replace($evidence,['policy'=>'main_only']);
    $mainPaper=parityPaper($mainOnly,$signal,$mainEvidence,$context);
    parityCheck(count($mainPaper['orders'])===1&&$mainPaper['orders']===parityOrders(parityLive($mainOnly,$signal,$mainEvidence,$context)),
        'explicit Main-only policy yields the same single planned order');

    $priorOrder=['id'=>'prior-buy','symbol'=>'BTC/USD','side'=>'BUY','type'=>'LIMIT','status'=>'filled',
        'amount'=>'2','filled'=>'2','price'=>'98','cost'=>'196','timestamp'=>1000,'client_order_id'=>null];
    $priorTrade=['id'=>'prior-buy-fill','order'=>'prior-buy','symbol'=>'BTC/USD','side'=>'BUY','amount'=>'2',
        'price'=>'98','cost'=>'196','timestamp'=>1000,'fees'=>[]];
    $campaign=parityFixture($directory,parityWallet('1000','2'),parityRules(),[],
        ['opening_balances'=>['USD'=>'1196'],'orders'=>[$priorOrder],'trades'=>[$priorTrade]]);
    $campaignEvidence=array_replace($evidence,['campaign'=>['side'=>'buy','quantity'=>'2','value'=>'196','last_price'=>'98']]);
    $campaignPaper=parityPaper($campaign,$signal,$campaignEvidence,$context);
    parityCheck($campaignPaper['orders']===[]&&parityLive($campaign,$signal,$campaignEvidence,$context)['orders']===[],
        'same-side BUY averaging gate agrees with the existing campaign price');

    $lots=[['id'=>'older-cheaper','quantity'=>'5','unit_cost'=>'1','acquired_at'=>'2020-01-01T00:00:00Z'],
        ['id'=>'newer-expensive','quantity'=>'3','unit_cost'=>'3','acquired_at'=>'2021-01-01T00:00:00Z']];
    $sellRules=parityRules(['tick_size'=>'0.01','maximum_amount'=>'3']);
    $sellEvidence=parityEvidence(['book'=>['bids'=>[['4.001','10']],'asks'=>[['4.011','10']],'observed_at_ms'=>180000],
        'candles'=>[[0,'3','3','3','3','10'],[60000,'3.5','3.5','3.5','3.5','10'],[120000,'4','4','4','4','10']]]);
    $sellSignal=paritySignal('sell');$sell=parityFixture($directory,parityWallet('1000','8'),$sellRules,$lots);
    $sellPaper=parityPaper($sell,$sellSignal,$sellEvidence,$context);
    parityCheck(count($sellPaper['orders'])===2,'profitable M3 lots can support separate Main and Backup SELL reservations');
    parityDecimal($sellPaper['orders'][0]['price'],'4.01','M5 SELL Main rounds the raw bid up');
    parityDecimal($sellPaper['orders'][1]['price'],'4.51','SELL Backup passes projected confidence check');
    parityDecimal($sellPaper['orders'][0]['quantity'],'3','SELL Main is capped by the exchange maximum');
    parityDecimal($sellPaper['orders'][1]['quantity'],'3','SELL Backup consumes only M3 capacity after Main reservation');
    parityCheck($sellPaper['orders']===parityOrders(parityLive($sell,$sellSignal,$sellEvidence,$context)),
        'real M3 LIFO capacity produces identical paper and execution SELL plans');
    $baseSell=parityFixture($directory,parityWallet('1000','8'),array_replace($sellRules,['fee_asset'=>'base']),$lots);
    $baseSellPaper=parityPaper($baseSell,$sellSignal,$sellEvidence,$context);
    parityDecimal($baseSellPaper['orders'][0]['reserve_amount'],'3.06','SELL base fee is reserved with Main inventory');
    parityDecimal($baseSellPaper['orders'][1]['reserve_amount'],'3.06','SELL base fee is reserved separately with Backup inventory');
    parityCheck($baseSellPaper['orders']===parityOrders(parityLive($baseSell,$sellSignal,$sellEvidence,$context)),
        'base-fee SELL preserves the same M3 inventory reservation decisions');
    $loss=parityFixture($directory,parityWallet('1000','8'),$sellRules,$lots);
    $lossEvidence=array_replace($sellEvidence,['book'=>['bids'=>[['2.001','10']],'asks'=>[['2.011','10']],'observed_at_ms'=>180000]]);
    $lossPaper=parityPaper($loss,$sellSignal,$lossEvidence,$context);
    parityCheck($lossPaper['orders']===[]&&parityLive($loss,$sellSignal,$lossEvidence,$context)['orders']===[],
        'both paths refuse to skip an unprofitable newest LIFO lot');

    foreach (['rejected','uncertain'] as $mode) {
        $failed=parityFixture($directory,parityWallet(),parityRules());$failed['venue']->mainResult=$mode;
        $projection=parityPaper($failed,$signal,$evidence,$context);
        parityCheck(count($projection['orders'])===1&&!$projection['main_acceptance_assumed'],
            'only Main is eligible before '.$mode.' Main result');
        if ($mode==='uncertain') {
            parityRefuses(fn()=>parityLive($failed,$signal,$evidence,$context),'uncertain Main acceptance stops the real coordinator');
            parityCheck($failed['journal']->state($failed['market'])['phase']==='uncertain','uncertain Main keeps the durable recovery fence');
        } else {
            parityCheck(parityLive($failed,$signal,$evidence,$context)['orders']===[],'rejected Main yields no accepted execution plan');
        }
        parityCheck(count($failed['venue']->submissions)===1&&!in_array('submit:backup',$failed['venue']->log,true),
            $mode.' Main cannot turn the projected Backup into an exchange submission');
    }

    // The existing simulator remains a separate historical version. Its
    // observable behavior is intentionally different at rounding and fill gates.
    $legacyMarket=['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1',
        'maker_fee'=>'0.01','taker_fee'=>'0.02','risk_factor'=>'0.25','volume_participation'=>'0.1','period_ms'=>60000,'evaluation_ms'=>60000];
    $legacy=new Engine(PaperSettings::validate(['account'=>'legacy-fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso',
        'reporting_currency'=>'USD','balances'=>['USD'=>'1000','BTC'=>'0'],'opening_lots'=>[],
        'submission_delay_ms'=>100,'cancellation_delay_ms'=>100,'stale_ms'=>100000,
        'markets'=>['BTC/USD'=>$legacyMarket,'ETH/USD'=>$legacyMarket]]));
    foreach ($evidence['candles'] as $row) {
        $legacy->apply(['type'=>'candle','time_ms'=>$row[0]+60000,'symbol'=>'BTC/USD','ohlcv'=>$row]);
    }
    $legacy->apply(['type'=>'book','time_ms'=>180000,'symbol'=>'BTC/USD','bids'=>[['98.73','0']],'asks'=>[['100.37','0.5']]]);
    $legacy->apply(['type'=>'evaluate','time_ms'=>180000,'symbol'=>'BTC/USD','action'=>'buy','expires_at_ms'=>240000]);
    parityCheck(Engine::VERSION==='m4-paper-v1'&&$legacy->state['version']==='m4-paper-v1','frozen M4 simulator retains its original version');
    parityDecimal($legacy->state['orders']['order-1']['price'],'101','legacy Main retains its historical aggressive tick rounding');
    $legacy->apply(['type'=>'clock','time_ms'=>180100]);
    $legacy->apply(['type'=>'trade','time_ms'=>180300,'symbol'=>'BTC/USD','price'=>'95','quantity'=>'0.1','side'=>'sell']);
    parityCheck(D::cmp($legacy->state['orders']['order-1']['remaining'],'0')>0,'legacy fixture leaves Main partially filled');
    parityDecimal($legacy->state['orders']['order-2']['filled'],'0','legacy Backup still waits for a complete Main fill');
    $frozenState=$legacy->state;
    $fresh=parityFixture($directory,parityWallet(),parityRules());
    parityPaper($fresh,$signal,$evidence,$context);
    parityCheck($legacy->state===$frozenState,'new decision planning does not reinterpret frozen M4 state');
    $fresh['accounting']->withOwnership($fresh['market'],function()use($fresh,$legacy,$signal,$context):void {
        $fresh['accounting']->reconcile($fresh['market'],[],180000);
        parityRefuses(fn()=>(new PaperDecision($fresh['accounting']))->plan($fresh['market'],$signal,$fresh['venue']->marketRules,
            $fresh['venue']->wallet,$legacy->state,$context),'real frozen engine state is refused as versioned decision input');
    });

    echo json_encode(['suite'=>'m5-strategy-parity','status'=>'passed','checks'=>$checks,'scope'=>'decision_planning',
        'strategy_version'=>Strategy::VERSION,'paper_decision_version'=>PaperDecision::VERSION,
        'legacy_engine_version'=>Engine::VERSION,'legacy_equivalence'=>false,'network_requests'=>0,
        'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unset($buy,$revised,$oldCopy,$newAccounting,$baseFee,$small,$mainOnly,$campaign,$sell,$baseSell,$loss,$failed,$fresh);
    gc_collect_cycles();
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) { $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()); }
    rmdir($directory);
}
