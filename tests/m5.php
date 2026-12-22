<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
require_once __DIR__.'/fixtures/ccxt-offline-transport.php';

use Trademinator\Client\M1\{Database,Ledger,Backup};
use Trademinator\Client\M3\{Accounting,Reconciler};
use Trademinator\Client\M4\Decimal as D;
use Trademinator\Client\M5\{Authorization,Qualification,Journal,Execution,ExchangePort,AccountingPort,
    Comptability,Rules,Planner,CcxtExchange,ServerSignal,ReadOnlyQualification,ExchangeInformation,ExchangeInformationUnavailable,MarketRulesUnavailable,CcxtSnapshot,FinancialQualification,QualificationLedger};

$checks=0;
function ok(bool $value,string $label):void {
    global $checks;
    if (!$value) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;echo 'PASS '.$label.PHP_EOL;
}
function refuses(callable $fn,string $label):void {
    try { $fn(); } catch (Throwable $e) { ok(true,$label);return; }
    ok(false,$label);
}
function market(string $symbol='XRP/USD'):array { return ['account_id'=>'fixture-account','exchange'=>'bitso','symbol'=>$symbol]; }
function rules(bool $gtd=false):array {
    return ['tick_size'=>'0.01','amount_step'=>'0.1','minimum_amount'=>'0.1','minimum_cost'=>'10',
        'highest_fee'=>'0.02','fee_asset'=>'quote','buy_gtd'=>$gtd];
}
function wallet(string $usd='100',string $xrp='10'):array {
    return ['USD'=>['free'=>$usd,'used'=>'0','total'=>$usd],'XRP'=>['free'=>$xrp,'used'=>'0','total'=>$xrp]];
}
final class FakeExchange implements ExchangePort
{
    public array $log=[],$orders=[],$submitted=[],$wallet,$rulesOverride=[];
    public bool $formatWallet=false;
    public bool $loseSubmit=false,$loseCancel=false,$gtd=false,$unverifiable=false;
    public int $sequence=0;
    public function __construct() { $this->wallet=wallet(); }
    public function rules(array $market):array { $this->log[]='rules';return array_replace(rules($this->gtd),$this->rulesOverride); }
    public function openOrders(array $market):array {
        $this->log[]='open';
        return array_values(array_map(fn($o)=>$o['id'],array_filter($this->orders,
            fn($o)=>$o['symbol']===$market['symbol']&&in_array($o['status'],['open','partially_filled'],true))));
    }
    public function order(array $market,string $id):array {
        $this->log[]='order:'.$id;
        if ($this->unverifiable) { throw new RuntimeException('order lookup lost'); }
        return $this->orders[$id]??throw new RuntimeException('unknown order');
    }
    public function cancel(array $market,string $id):void {
        $this->log[]='cancel:'.$id;
        if ($this->loseCancel) { throw new RuntimeException('cancel lost'); }
        $this->orders[$id]['status']='cancelled';
    }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array {
        if ($beforeWrite===null) { throw new RuntimeException('Missing offline financial handoff guard.'); }
        $beforeWrite();
        $this->log[]='submit:'.$order['role'];
        $id='exchange-'.(++$this->sequence);
        $this->submitted[]=$order;
        $this->orders[$id]=['id'=>$id,'symbol'=>$market['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','status'=>'open','amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
        if ($this->loseSubmit) { $this->loseSubmit=false;throw new RuntimeException('ack lost after accepting order'); }
        return ['id'=>$id];
    }
    public function balances(array $market):array {
        $this->log[]='wallet';if(!$this->formatWallet){return $this->wallet;}
        $out=array_reverse($this->wallet,true);foreach($out as &$row){$row=array_reverse($row,true);foreach($row as &$value){$value=bcadd($value,'0',24);}unset($value);}unset($row);return $out;
    }
    public function manual(string $id,string $symbol='XRP/USD'):void {
        $this->orders[$id]=['id'=>$id,'symbol'=>$symbol,'side'=>'BUY','type'=>'LIMIT','status'=>'partially_filled',
            'amount'=>'10','filled'=>'2','price'=>'2'];
    }
}
final class FakeAccounting implements AccountingPort
{
    public bool $complete=true,$changed=false;
    public array $observed=[];
    public function __construct(private FakeExchange $exchange,private Closure $clock) {}
    public function withOwnership(array $market,callable $work):mixed { return $work(); }
    public function reconcile(array $m,array $ids,int $afterMs):array {
        $this->exchange->log[]='comptability';$this->observed=$ids;
        return ['reconciled'=>$this->complete,'balances'=>$this->exchange->wallet,'at_ms'=>($this->clock)()];
    }
    public function invalidate(array $market):void { $this->exchange->log[]='invalidate'; }
    public function assertCurrent(array $market):void { if ($this->changed) { throw new RuntimeException('revision changed'); } }
    public function sellCapacity(array $m,string $price,array $r,string $profit,string $reserved):string {
        return D::max('0',D::sub('6',$reserved));
    }
}
function approved(array $markets):array {
    return [new Authorization(['enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>$markets]),
        new Qualification(array_map(fn($m)=>$m+['offline'=>true,'read_only'=>true,'controlled_live'=>true],$markets))];
}
function candidate(string $price):array { return ['price'=>$price,'risk_factor'=>'0.5','quote_markets'=>1,'liquidity_cap'=>'100','minimum_profit'=>'0']; }
$root=sys_get_temp_dir().'/tm-m52-'.bin2hex(random_bytes(8));Backup::ensureDirectory($root);
$writeGuard=static function():void {};
try {
    $now=1000000;$clock=static function()use(&$now):int{return $now;};
    $m=market();$other=market('BTC/USD');$independent=market('ETH/CAD');[$auth,$qual]=approved([$m,$other,$independent]);
    $journal=new Journal($root.'/journal');$venue=new FakeExchange();$acct=new FakeAccounting($venue,$clock);
    $consult=static function(array $m)use($venue,&$now):array{$venue->log[]='server';return ['eligible'=>true,'action'=>'buy','expires_at_ms'=>$now+60000];};
    $strategy=static fn()=>['main'=>['liquidity_cap'=>'15']+candidate('2.009'),'backup'=>candidate('1.999')];
    $off=new Execution($journal,$venue,$acct,clock:$clock);
    refuses(fn()=>$off->evaluate($m,$now,$now+60000,$consult,$strategy),'live execution denied by default before exchange calls');
    ok($venue->log===[],'no exchange traffic when not authorized');
    $notQualified=new Execution($journal,$venue,$acct,$auth,clock:$clock);
    refuses(fn()=>$notQualified->evaluate($m,$now,$now+60000,$consult,$strategy),'qualification required separately from authorization');
    $commercialVenue = new FakeExchange(); $commercialAccounting = new FakeAccounting($commercialVenue, $clock);
    $commercialJournal = new Journal($root.'/commercial-journal'); $paidPermission = false;
    $commercial = static function(array $market, bool $refresh) use (&$paidPermission): bool { return $paidPermission; };
    $commercialExecution = new Execution($commercialJournal, $commercialVenue, $commercialAccounting, $auth, $qual, $clock, commercial: $commercial);
    $commercialConsult = static function()use(&$now):array { return ['eligible'=>true,'action'=>'buy','expires_at_ms'=>$now+60000]; };
    $commercialVenue->manual('existing');
    $denied = $commercialExecution->evaluate($m, $now, $now+60000, static function(): never { throw new RuntimeException('Free must not pull live intelligence.'); }, $strategy);
    ok($denied['status']==='blocked_commercial' && $commercialVenue->submitted===[], 'Free blocks new live orders despite existing local authorization');
    ok($commercialVenue->orders['existing']['status']==='cancelled' && in_array('comptability',$commercialVenue->log,true), 'Commercial denial preserves cancellation and reconciliation');
    $paidPermission = true; $now++;
    $restoredPaid = $commercialExecution->evaluate($m, $now, $now+60000, $commercialConsult, $strategy);
    ok(count($restoredPaid['orders'])===2, 'Replenishment resumes previously authorized execution without a new authorization');
    $now++; $paidPermission = false;
    $commercialJournal->mark($m,$now,'uncertain',['exchange-1','exchange-2'],$now);
    ok($commercialExecution->recover($m)['status']==='recovered', 'Zero credits do not prevent uncertain-order recovery');
    $expiryChecks=0; $now++;
    $expiring = new Execution($commercialJournal,$commercialVenue,$commercialAccounting,$auth,$qual,$clock,
        commercial: static function(array $market,bool $refresh)use(&$expiryChecks):bool{return ++$expiryChecks<=2;});
    $writesBeforeExpiry=count($commercialVenue->submitted);
    refuses(fn()=>$expiring->evaluate($m,$now,$now+60000,$commercialConsult,$strategy),'Commercial authority is rechecked inside the exchange write callback');
    ok(count($commercialVenue->submitted)===$writesBeforeExpiry,'Expiry before the actual write submits no order');
    $service=new Execution($journal,$venue,$acct,$auth,$qual,$clock);
    $venue->formatWallet=true; // Exchange representation differs from reconciled snapshot throughout this execution.
    $venue->manual('manual');$venue->manual('foreign-pair','BTC/USD');
    $result=$service->evaluate($m,$now,$now+60000,$consult,$strategy);
    ok(count($result['orders'])===2,'Main and Backup accepted in one evaluation');
    ok($venue->orders['exchange-1']['status']==='open','Backup does not wait for Main fill');
    ok($venue->orders['manual']['status']==='cancelled'&&$venue->orders['foreign-pair']['status']==='partially_filled','manual order cancelled only within evaluated market');
    ok(array_search('cancel:manual',$venue->log)<array_search('comptability',$venue->log)
        && array_search('comptability',$venue->log)<array_search('server',$venue->log)
        && array_search('server',$venue->log)<array_search('submit:main',$venue->log),'cancel -> Comptability -> signal -> submit sequence');
    ok($acct->observed===['manual'],'manual partial fills included by exchange ID in reconciliation');
    ok($result['orders'][0]['time_in_force']==='GTC'&&$result['orders'][1]['time_in_force']==='GTC','BUY GTC fallback chosen before writes');
    ok(D::cmp($result['orders'][0]['price'],'2')===0&&D::cmp($result['orders'][1]['price'],'1.99')===0,'BUY prices rounded down, backup improves price');
    ok(D::cmp(D::add($result['orders'][0]['reserve_amount'],$result['orders'][1]['reserve_amount']),'50')<=0,'Main and Backup share the fee-inclusive market cap');
    ok($journal->state($m)['exchange_ids']===['exchange-1','exchange-2'],'journal uses only exchange-issued identities');
    ok($service->evaluate($m,$now,$now+60000,$consult,$strategy)['status']==='duplicate_or_expired_slot','same slot cannot issue another signal or write');
    ok($service->recover($m)['status']==='nothing_to_recover','recovery leaves accepted orders untouched between evaluations');

    $now+=60000;$venue->loseCancel=true;$venue->log=[];
    refuses(fn()=>$service->evaluate($m,$now,$now+60000,$consult,$strategy),'failed cancellation suspends the market');
    ok(!in_array('server',$venue->log,true)&&$journal->state($m)['phase']==='uncertain','unconfirmed cancellation never requests signal');
    $venue->loseCancel=false;
    ok($service->recover($m)['status']==='recovered','recovery cancels and reconciles without signal');
    ok(!in_array('server',$venue->log,true),'recovery never consults Server');
    $now+=60000;$venue->loseSubmit=true;$venue->log=[];
    $writes=count($venue->submitted);
    refuses(fn()=>$service->evaluate($m,$now,$now+60000,$consult,$strategy),'accepted order with lost ACK remains uncertain');
    ok(count($venue->submitted)===$writes+1&&!in_array('submit:backup',$venue->log,true),'no Backup after uncertain Main acceptance');
    ok($journal->state($m)['exchange_ids']===[]&&$journal->state($m)['phase']==='uncertain','uncertain submission persisted without invented ID');
    $reopened=new Journal($root.'/journal');
    $restored=new Execution($reopened,$venue,$acct,$auth,$qual,$clock);
    ok($restored->evaluate($m,$now,$now+60000,$consult,$strategy)['status']==='duplicate_or_expired_slot','restart cannot retry uncertain submission in same slot');
    $venue->log=[];
    ok($restored->evaluate($other,$now,$now+60000,$consult,$strategy)['status']==='blocked_shared_currency','uncertain shared USD exposure blocks another market');
    ok(!in_array('server',$venue->log,true),'shared-currency uncertainty prevents signal');
    $venue->log=[];$hold=static function()use($venue){$venue->log[]='server';return ['action'=>'hold'];};
    ok($restored->evaluate($independent,$now,$now+60000,$hold,$strategy)['status']==='hold','unrelated currencies continue operating');
    $venue->log=[];
    ok($restored->recover($m)['status']==='recovered'&&!in_array('server',$venue->log,true),'unknown order discovered and cancelled through market recovery after restart');
    ok(count($venue->submitted)===$writes+1,'no retransmission during recovery');
    $restored->recover($other);
    $now+=60000;$venue->gtd=true;
    $gtd=$restored->evaluate($m,$now,$now+60000,$consult,$strategy);
    ok(count($gtd['orders'])===2&&$gtd['orders'][0]['time_in_force']==='GTD'&&$gtd['orders'][0]['expires_at_ms']===$now+60000,'GTD used if adapter has verified support');
    $now+=60000;$venue->log=[];$acct->complete=false;
    refuses(fn()=>$restored->evaluate($m,$now,$now+60000,$consult,$strategy),'incomplete Comptability blocks evaluation');
    ok(!in_array('server',$venue->log,true),'no signal on unreconciled balances');
    $acct->complete=true;$restored->recover($m);
    $now+=60000;
    $sell=static fn()=>['eligible'=>true,'action'=>'sell','expires_at_ms'=>PHP_INT_MAX];
    $s=$restored->evaluate($m,$now,$now+60000,$sell,static fn()=>['main'=>candidate('3.001'),'backup'=>candidate('3.1')]);
    ok(count($s['orders'])===1&&$s['orders'][0]['time_in_force']==='GTC'&&D::cmp($s['orders'][0]['price'],'3.01')===0,'SELL GTC, rounding up, quantity delegated to Comptability');
    ok(D::cmp($s['orders'][0]['quantity'],'6')===0,'SELL quantity never increased independently');
    ok(Planner::make($m,rules(),candidate('2'),'buy','main',$now+100,['USD'=>'9'],$acct)===null,'BUY impossible below exchange minimum is skipped');
    ok(Planner::make($m,rules(),candidate('2'),'sell','main',$now+100,['XRP'=>'4'],$acct)===null,'SELL below minimum is not raised by execution layer');

    $nested=new Journal($root.'/journal');
    $journal->locked($m,function()use($nested,$other):void {
        refuses(fn()=>$nested->locked($other,fn()=>null),'account lock serializes even different pairs sharing funds');
    });
    $venue->log=[];
    $probe=new ReadOnlyQualification($venue,static function($account,$context)use($venue):array {
        $stamp=(int)floor(microtime(true)*1000);
        return ['complete'=>true,'started_at_ms'=>$stamp,'at_ms'=>$stamp,
            'orders'=>array_values($venue->orders),'trades'=>[],'balances'=>$venue->wallet];
    });
    $reported=$probe->check($m,['known_orders'=>[]]);
    ok($reported['read_only_snapshot_verified']&&!$reported['live_execution_qualified'],'read-only qualification cannot enable writes');
    ok(!in_array('submit:main',$venue->log,true)&&!in_array('submit:backup',$venue->log,true)
        && !array_filter($venue->log,fn($e)=>str_starts_with($e,'cancel:')),'qualification probe has no write calls');

    // Real M3 financial authority: fixtures only; no private exchange calls.
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);$a=$ledger->createAccount('bitso','fixture',null,['USD'=>'100','XRP'=>'8']);
    $mid=$ledger->registerMarket($a,'XRP/USD','XRP','USD',options:['opening_lots'=>[
        ['id'=>'old','quantity'=>'5','unit_cost'=>'1','acquired_at'=>'2020-01-01T00:00:00Z'],
        ['id'=>'new','quantity'=>'3','unit_cost'=>'3','acquired_at'=>'2021-01-01T00:00:00Z'],
    ]]);
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE' WHERE id=?")->execute([$mid]);
    $math=new Accounting($db);$realMarket=['account_id'=>$a,'exchange'=>'bitso','symbol'=>'XRP/USD'];
    ok($math->profitableSellCapacity($a,$mid,'2','0.02','quote','0')==='0','Comptability does not skip an unprofitable newer LIFO lot');
    ok($math->profitableSellCapacity($a,$mid,'4','0.02','quote','0')==='8','Comptability eligible LIFO prefix');
    ok($math->profitableSellCapacity($a,$mid,'4','0.02','quote','0','3')==='5','Main reservation deducted from Backup lot capacity');
    $settings=['account_id'=>$a,'history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]];
    $snapshot=static function($account,$context)use(&$now):array {
        return ['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'orders'=>[],'trades'=>[],'operations'=>[],
            'markets'=>[],'balances'=>wallet('100','8'),'prices'=>[]];
    };
    $bridge=new Comptability($db,$settings,$snapshot);
    ok($bridge->reconcile($realMarket,[],$now)['reconciled']===true,'M5 bridge uses actual M3 Reconciler and M1 ledger');
    ok($bridge->sellCapacity($realMarket,'4',rules(),'0','3')==='5','actual Comptability is authoritative');
    refuses(fn()=>$bridge->reconcile($realMarket,['unknown-exchange-id'],$now),'M3 bridge requires terminal evidence for known exchange ID');
    refuses(fn()=>$bridge->reconcile($realMarket,[],$now+1),'M3 bridge rejects stale financial snapshot');

    // Cancelled partial order with actual quote fee: M3 owns fill accounting.
    $filledSnapshot=static function($account,$context)use(&$now):array {
        $trade=['id'=>'trade-real-id','order'=>'manual-order-id','symbol'=>'XRP/USD','side'=>'BUY',
            'timestamp'=>$now-100,'amount'=>'1','price'=>'2','cost'=>'2','fees'=>[['currency'=>'USD','cost'=>'0.02']]];
        $order=['id'=>'manual-order-id','symbol'=>'XRP/USD','side'=>'BUY','type'=>'LIMIT','status'=>'cancelled',
            'amount'=>'2','filled'=>'1','price'=>'2','cost'=>'2','timestamp'=>$now-100,'client_order_id'=>null];
        return ['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'orders'=>[$order],'trades'=>[$trade],
            'operations'=>[],'markets'=>[],'balances'=>wallet('97.98','9'),'prices'=>[]];
    };
    $partialBridge=new Comptability($db,$settings,$filledSnapshot);
    ok($partialBridge->reconcile($realMarket,['manual-order-id'],$now)['reconciled']===true,'actual M3 reconciles cancelled partial fill with actual fee');
    $lots=$ledger->marketLots($mid);
    ok(count($lots)===3&&in_array('2.02',array_column($lots,'unit_cost'),true),'actual execution fee enters Comptability acquisition cost');
    $rev=$db->revision($a);$partialBridge->reconcile($realMarket,['manual-order-id'],$now);
    ok($db->revision($a)===$rev,'exchange trade ID deduplicated by M3');

    // M5.2.9: actual M3 replay on a consistent SQLite copy; no production writes.
    $sourceBefore=$ledger->accountSnapshot($a,true);
    $copy=new QualificationLedger($db->path());
    $copyPath=$copy->database()->path();
    try {
        $probeVenue=new FakeExchange();
        $probeVenue->wallet=wallet('97.98','9');
        $seenContext=null;
        $qualification=new FinancialQualification($copy,$probeVenue,
            static function($id,$context)use($filledSnapshot,&$seenContext):array {
                $seenContext=$context;
                $batch=$filledSnapshot($id,$context);
                $batch['started_at_ms']=$batch['at_ms']=(int)floor(microtime(true)*1000);
                return $batch;
            });
        $report=$qualification->check($realMarket,$settings);
        ok($report['status']==='read_only_evidence_passed'&&$report['m3_wallet_reconciled']&&$report['m3_inventory_balanced']
            &&$report['partial_order_count']===1&&$report['market_acquisition_cost_known'],
            'isolated financial qualification replays actual partial fill and fee via M3');
        ok($seenContext['transfer_since_ms']===$seenContext['since_ms']&&in_array('XRP/USD',$seenContext['symbols'],true),
            'qualification uses authoritative M3 history boundary and exact market');
        ok($report['live_execution_qualified']===false&&$report['exchange_orders_submitted']===0
            &&$report['exchange_orders_cancelled']===0&&$report['production_financial_preparation']==='not_qualified',
            'isolated financial evidence never enables writes or claims production preparation');
        ok($sourceBefore===$ledger->accountSnapshot($a,true),'qualification leaves source account, reviews and financial rows unchanged');
        $badVenue=new FakeExchange();$badVenue->wallet=wallet('97.98','9');
        $unstable=new FinancialQualification($copy,$badVenue,static function($id,$context)use($filledSnapshot,$badVenue):array {
            $batch=$filledSnapshot($id,$context);
            $batch['started_at_ms']=$batch['at_ms']=(int)floor(microtime(true)*1000);
            $badVenue->wallet=wallet('98','9');
            return $batch;
        });
        refuses(fn()=>$unstable->check($realMarket,$settings),'wallet change after history capture fails read-only qualification');
        $mismatchVenue=new FakeExchange();$mismatchVenue->wallet=wallet('98','9');
        $mismatch=new FinancialQualification($copy,$mismatchVenue,static function($id,$context)use($filledSnapshot,$mismatchVenue):array {
            $batch=$filledSnapshot($id,$context);
            $batch['started_at_ms']=$batch['at_ms']=(int)floor(microtime(true)*1000);
            $batch['balances']=$mismatchVenue->wallet;
            return $batch;
        });
        $mismatchReport=$mismatch->check($realMarket,$settings);
        ok($mismatchReport['read_only_snapshot_verified']&&$mismatchReport['status']==='needs_review'
            &&!$mismatchReport['m3_wallet_reconciled']&&$mismatchReport['wallet_discrepancy_count']===1,
            'complete API history is not a pass when the M3 replay differs from actual wallet');
        ok($sourceBefore===$ledger->accountSnapshot($a,true),'failed isolated reconciliation leaves source financial evidence intact');
        unset($qualification,$unstable,$mismatch);
    } finally { $copy->close(); }
    ok(!file_exists($copyPath)&&!is_dir(dirname($copyPath)),'disposable qualification database and directory removed');
    refuses(fn()=>new QualificationLedger($root.'/missing.sqlite'),'qualification refuses missing source ledger');
    // Kraken's full-ledger audit must disclose unresolved entries without
    // replaying a partial financial history, even on the disposable copy.
    $krakenDb=new Database($root.'/kraken-qualification.sqlite');$krakenLedger=new Ledger($krakenDb);
    $krakenId=$krakenLedger->createAccount('kraken','fixture');
    $krakenMarketReview=['account_id'=>$krakenId,'exchange'=>'kraken','symbol'=>'XRP/USD'];
    $krakenPolicy=array_replace($settings,['account_id'=>$krakenId]);
    $krakenSource=$krakenLedger->accountSnapshot($krakenId,true);
    $krakenCopy=new QualificationLedger($krakenDb->path());
    try {
        $krakenVenue=new FakeExchange();$krakenVenue->wallet=wallet('0','0');
        foreach (['BTC','BCH','BSV','ETHW'] as $asset) {
            $krakenVenue->wallet[$asset]=['free'=>'6.125','used'=>'0','total'=>'6.125'];
        }
        $krakenReview=new FinancialQualification($krakenCopy,$krakenVenue,
            static function($id,$context)use($krakenVenue):array {
                $now=(int)floor(microtime(true)*1000);
                $entries=[];
                foreach (['BTC'=>1480000000000,'BCH'=>1501594500000,'BSV'=>1542584500000,'ETHW'=>1663372900000] as $asset=>$at) {
                    $entries[]=['id'=>'hidden-ledger-'.$asset,'referenceId'=>'hidden-ref-'.$asset,'currency'=>$asset,
                        'amount'=>'6.125','fee'=>'0','timestamp'=>$at,'direction'=>'in','asset'=>$asset,
                        'type'=>$asset==='BTC'?'deposit':'transfer','subtype'=>'','balance_after'=>'6.125'];
                }
                $funding=['deposit:hidden-ref-BTC'=>['id'=>'deposit:hidden-ref-BTC','kind'=>'deposit',
                    'currency'=>'BTC','amount'=>'6.125','fees'=>[],'timestamp'=>1480000000000]];
                $audit=\Trademinator\Client\M3\KrakenMovements::audit($entries,$funding,$krakenVenue->wallet,0);
                return $audit['report']+['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'orders'=>[],'trades'=>[],
                    'operations'=>array_values($funding+$audit['credits']),'balances'=>$krakenVenue->wallet,
                    'unclassified_movements'=>$audit['reviews'],'kraken_fork_fingerprints'=>$audit['fork_fingerprints'],
                    'kraken_trade_ledger_verified'=>true,'kraken_funding_ledger_verified'=>true,
                    'kraken_transfer_history_verified'=>false,'kraken_ledger_entry_count'=>$audit['entry_count'],
                    'kraken_ledger_summary'=>$audit['summary'],'kraken_income_credit_count'=>count($audit['credits']),
                    'kraken_ledger_review_count'=>count($audit['reviews']),'kraken_ledger_reviews'=>array_map(
                        \Trademinator\Client\M3\KrakenMovements::project(...),$audit['reviews'])];
            });
        $krakenReport=$krakenReview->check($krakenMarketReview,$krakenPolicy);
        ok($krakenReport['status']==='needs_review' && $krakenReport['stage']==='kraken_ledger_review'
            && $krakenReport['read_only_snapshot_verified'] && $krakenReport['pending_movement_reviews']===1
            && !$krakenReport['isolated_replay'] && $krakenReport['m3_inventory_balanced']===null
            && $krakenReport['kraken_ledger_reviews'][0]['reason']==='transfer_origin_unresolved',
            'Kraken qualification reports all unresolved postings without partially replaying money');
        ok(!isset($krakenReport['kraken_ledger_reviews'][0]['amount'])
            && $krakenSource===$krakenLedger->accountSnapshot($krakenId,true)
            && $krakenReport['exchange_orders_submitted']===0,'Kraken review preserves source ledger and redacts actual amounts');
        ok($krakenReport['kraken_posting_discrepancy_count']===0 && $krakenReport['kraken_fork_credit_count']===2
            && $krakenReport['kraken_fork_checks']['BCH']['recognized'] && $krakenReport['kraken_fork_checks']['BSV']['recognized']
            && !$krakenReport['kraken_fork_checks']['ETHW']['recognized'] && $krakenReport['transfer_evidence_count']===1
            && !$krakenReport['m3_wallet_reconciled'] && !$krakenReport['live_execution_qualified']
            && !$krakenReport['transfer_history_verified'],'matching ledger quantities do not authorize financial replay or live orders');
        ok(!preg_match('/hidden-ledger|hidden-ref|6\.125|parent_quantity|reference_hash|fork_fingerprints/',json_encode($krakenReport)),
            'M5 exposes only bounded fork checks without private identifiers or financial proofs');
        unset($krakenReview);
    } finally { $krakenCopy->close(); }
    unset($krakenCopy,$krakenLedger,$krakenDb);
    // Real CCXT factory creates no requests until the snapshot is invoked.
    putenv('M5_READER_KEY=fixture-only');putenv('M5_READER_SECRET=fixture-only');
    $readerAccount=['account_id'=>'fixture','exchange'=>'bitso','history_since_ms'=>0,
        'api_key_env'=>'M5_READER_KEY','secret_env'=>'M5_READER_SECRET'];
    $readerSettings=\Trademinator\Client\M3\Settings::validate(['accounts'=>[$readerAccount]]);
    $reader=CcxtSnapshot::create('bitso',$readerSettings,$readerAccount);
    ok($reader->readerClass()===\Trademinator\Client\M3\BitsoReadClient::class,
        'M5 Bitso factory uses existing CCXT-backed M3 account-wide reader');
    refuses(fn()=>$reader('wrong-account',[]),'M5 snapshot refuses a different account before requests');
    $reader->close();
    putenv('M5_READER_KEY');putenv('M5_READER_SECRET');

    // M5.2.11: actual stock CCXT NDAX API-key credential initialization.
    $ndaxLogin=$root.'/ndax.login';
    file_put_contents($ndaxLogin,"fixture-ndax-login@example.invalid\n");chmod($ndaxLogin,0600);
    $ndaxEnv=['M5_NDAX_KEY'=>'fixture-ndax-key','M5_NDAX_SECRET'=>'fixture-ndax-secret','M5_NDAX_UID'=>'987654321',
        'M5_NDAX_LOGIN'=>'fixture-ndax-login@example.invalid','M5_NDAX_SERVER_FIXTURE'=>'fixture-only-server-key'];
    foreach ($ndaxEnv as $key=>$value) { putenv($key.'='.$value); }
    try {
        $ndaxAccount=['account_id'=>'ndax-fixture','exchange'=>'ndax','api_key_env'=>'M5_NDAX_KEY',
            'secret_env'=>'M5_NDAX_SECRET','uid_env'=>'M5_NDAX_UID','login_file'=>'ndax.login','history_since_ms'=>0,
            // Old password references must not be read by the NDAX API-key path.
            'password_file'=>$root.'/nonexistent-personal-password'];
        $ndaxSettings=\Trademinator\Client\M3\Settings::validate(['accounts'=>[$ndaxAccount]],$root);
        $ndaxAccount=$ndaxSettings['accounts'][0];
        ok($ndaxAccount['login_file']===\Trademinator\Client\M1\Paths::absolute($ndaxLogin),'NDAX login file is accepted and resolved relative to config');
        $credentialOptions=\Trademinator\Client\M3\Settings::ccxtCredentials('ndax',$ndaxAccount);
        ok($credentialOptions['login']===$ndaxEnv['M5_NDAX_LOGIN']&&$credentialOptions['uid']===$ndaxEnv['M5_NDAX_UID']
            &&!isset($credentialOptions['password'])&&$credentialOptions['requiredCredentials']===['password'=>false],
            'NDAX loads API credentials and login without reading personal password');
        $envAccount=$ndaxAccount;unset($envAccount['login_file']);$envAccount['login_env']='M5_NDAX_LOGIN';
        ok(\Trademinator\Client\M3\Settings::ccxtCredentials('ndax',$envAccount)===$credentialOptions,
            'NDAX login environment reference uses same private credential loader');
        ok(\Trademinator\Client\M1\EventRecord::safeText($ndaxEnv['M5_NDAX_LOGIN'])==='[REDACTED]',
            'NDAX login value is redacted from event text');
        foreach (['login','uid'] as $field) {
            $missing=$ndaxAccount;unset($missing[$field.'_file'],$missing[$field.'_env']);
            try {
                \Trademinator\Client\M3\Settings::ccxtCredentials('ndax',$missing);
                ok(false,'NDAX missing credential must be rejected');
            } catch (\Trademinator\Client\M3\CredentialError $e) {
                ok($e->diagnostic['reason']==='credential_reference_missing'&&$e->diagnostic['credential_field']===$field,
                    'NDAX missing '.$field.' has a local account-scoped diagnostic');
            }
        }
        putenv('M5_NDAX_UID=invalid-fixture-uid');
        refuses(fn()=>\Trademinator\Client\M3\Settings::ccxtCredentials('ndax',$ndaxAccount),'NDAX rejects nonnumeric UID before network');
        putenv('M5_NDAX_UID='.$ndaxEnv['M5_NDAX_UID']);
        if (PHP_OS_FAMILY!=='Windows') {
            chmod($ndaxLogin,0644);
            try {
                \Trademinator\Client\M3\Settings::ccxtCredentials('ndax',$ndaxAccount);
                ok(false,'NDAX insecure login file must be rejected');
            } catch (\Trademinator\Client\M3\CredentialError $e) {
                ok($e->diagnostic['reason']==='credential_file_permissions'&&$e->diagnostic['credential_field']==='login',
                    'NDAX login file enforces existing owner-only permissions');
            }
            chmod($ndaxLogin,0600);
        }
        $otherAccount=$envAccount;unset($otherAccount['password_file']);
        $otherOptions=\Trademinator\Client\M3\Settings::ccxtCredentials('kraken',$otherAccount);
        ok(!isset($otherOptions['requiredCredentials'])&&$otherOptions===\Trademinator\Client\M3\Settings::credentials($otherAccount),
            'other exchanges retain normal credential handling');

        // Exercise real CCXT fetch_accounts, with only the transport intercepted.
        $sync=new class($credentialOptions+['enableRateLimit'=>false]) extends \ccxt\ndax {
            public int $reads=0;
            public function fetch($url,$method='GET',$headers=null,$body=null) {
                if ($method!=='GET' || !str_ends_with(parse_url($url,PHP_URL_PATH),'/GetUserAccounts') || $body!==null) {
                    throw new RuntimeException('Unexpected NDAX fixture request.');
                }
                parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
                if (($query['UserId']??null)!==$this->uid || ($query['UserName']??null)!==$this->login
                    || ($headers['APIKey']??null)!==$this->apiKey || ($headers['UserId']??null)!==$this->uid
                    || !isset($headers['Nonce'],$headers['Signature']) || isset($headers['Authorization']) || isset($headers['APToken'])
                    || $headers['Signature']!==hash_hmac('sha256',$headers['Nonce'].$this->uid.$this->apiKey,$this->secret)) {
                    throw new RuntimeException('Incorrect NDAX API-key signed request.');
                }
                ++$this->reads;
                return [449];
            }
        };
        ok($sync->check_required_credentials(false)&&($sync->requiredCredentials['password']??true)===false
            &&$sync->requiredCredentials['apiKey']&&$sync->requiredCredentials['secret']&&$sync->requiredCredentials['uid']&&$sync->requiredCredentials['login'],
            'CCXT merges password override while retaining all required API credentials');
        ok($sync->fetch_accounts()[0]['id']==='449'&&$sync->reads===1,
            'real synchronous CCXT account discovery signs API-key GET without password');
        $async=new class($credentialOptions+['enableRateLimit'=>false]) extends \ccxt\async\ndax {
            use CcxtOfflineTransport;
            public int $reads=0;
            public function fetch($url,$method='GET',$headers=null,$body=null) {
                if ($method!=='GET' || !str_ends_with(parse_url($url,PHP_URL_PATH),'/GetUserAccounts') || $body!==null) {
                    throw new RuntimeException('Unexpected NDAX async fixture request.');
                }
                parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
                if (($query['UserId']??null)!==$this->uid || ($query['UserName']??null)!==$this->login
                    || ($headers['APIKey']??null)!==$this->apiKey || ($headers['UserId']??null)!==$this->uid
                    || !isset($headers['Nonce'],$headers['Signature']) || isset($headers['Authorization']) || isset($headers['APToken'])
                    || $headers['Signature']!==hash_hmac('sha256',$headers['Nonce'].$this->uid.$this->apiKey,$this->secret)) {
                    throw new RuntimeException('Incorrect NDAX async API-key signed request.');
                }
                ++$this->reads;
                return \React\Promise\resolve([449]);
            }
        };
        ok(\React\Async\await($async->fetch_accounts())[0]['id']==='449'&&$async->reads===1,
            'real asynchronous CCXT account discovery signs API-key GET without password');
        $async->close();
        $m3Reader=new \Trademinator\Client\M3\CcxtAccount('ndax',$ndaxSettings,$ndaxAccount);
        ok($m3Reader->publicClient()->check_required_credentials(false)&&$m3Reader->publicClient()->password===null,
            'M3 actual factory initializes NDAX API-key transport without password');
        $m3Reader->close();
        $m5Reader=CcxtSnapshot::create('ndax',$ndaxSettings,$ndaxAccount);
        $m5ReaderInner=(new ReflectionProperty(CcxtSnapshot::class,'reader'))->getValue($m5Reader);
        ok($m5ReaderInner->publicClient()->check_required_credentials(false)&&$m5ReaderInner->publicClient()->password===null,
            'M5 snapshot factory initializes NDAX API-key transport without password');
        $m5Reader->close();
        $ndaxConfig=new \Trademinator\Client\M1\Config(['data_dir'=>$root.'/ndax-server','server_url'=>'https://example.invalid','server_api_key_env'=>'M5_NDAX_SERVER_FIXTURE']);
        $m5Adapter=CcxtExchange::create($ndaxAccount,15000,new Authorization(),new Qualification(),new \Trademinator\Client\M4\Server($ndaxConfig));
        $m5Inner=(new ReflectionProperty(CcxtExchange::class,'ccxt'))->getValue($m5Adapter);
        ok($m5Inner->check_required_credentials(false)&&$m5Inner->password===null,'M5 execution factory initializes NDAX API-key transport without password');
        refuses(fn()=>$m5Adapter->submit(['account_id'=>'ndax-fixture','exchange'=>'ndax','symbol'=>'BTC/CAD'],
            ['side'=>'buy','price'=>'50000','quantity'=>'0.001','time_in_force'=>'GTC'],$writeGuard),
            'NDAX authentication compatibility does not grant execution authorization');
    } finally {
        foreach (array_keys($ndaxEnv) as $key) { putenv($key); }
        @unlink($ndaxLogin);
    }

    // Simulated CCXT boundary. These doubles never call a real network.
    $ccxt=new class {
        public string $id='bitso';public int $precisionMode=\ccxt\TICK_SIZE;
        public array $has=['createOrder'=>true,'cancelOrder'=>true,'fetchOpenOrders'=>true,'fetchOrder'=>true,'fetchMyTrades'=>true,'fetchBalance'=>true,'fetchTradingFees'=>true,'fetchOrderBook'=>true];
        public array $fees=['trading'=>['feeSide'=>'quote','percentage'=>true]],$calls=[],$marketOverrides=[];
        public ?Closure $bookHook=null;
        public array $accountFees=['XRP/USD'=>['maker'=>'0.03','taker'=>'0.02']],
            $openRows=[['id'=>'manual-id','symbol'=>'XRP/USD','status'=>'open']],$openRequests=[],$bookRequests=[],
            $book=['symbol'=>'XRP/USD','bids'=>[['2','1']],'asks'=>[['2.01','1']]];
        public function load_markets(bool $reload=false):array {return [];}
        public function market(string $symbol):array {return $this->marketOverrides[$symbol]??['symbol'=>$symbol,'spot'=>true,'active'=>true,
            'precision'=>['price'=>'0.01','amount'=>'0.1'],'limits'=>['amount'=>['min'=>'0.1'],'cost'=>['min'=>'10']]];}
        public function fetch_trading_fees():array{return $this->accountFees;}
        public function feature_value(...$args):bool{return false;}
        public function fetch_open_orders($symbol,$since=null,$limit=null,$params=[]):array{
            $this->openRequests[]=[$symbol,$since,$limit,$params];return $this->openRows;
        }
        public function fetch_order_book($symbol):array{$this->bookRequests[]=$symbol;$this->bookHook?->__invoke();return $this->book;}
        public function amount_to_precision($s,$n):string{return (string)$n;}
        public function price_to_precision($s,$p):string{return (string)$p;}
        public ?Throwable $submissionError=null;
        public array $last_response_headers=['Retry-After'=>'73'];
        public function create_order(...$args):array{
            if ($this->submissionError) { throw $this->submissionError; }
            $this->calls[]=$args;return ['id'=>'venue-order'];
        }
        public function cancel_order(...$args):array{$this->calls[]=$args;return [];}
    };
    $adapter=new CcxtExchange($ccxt,$m,$auth,$qual);
    $r=$adapter->rules($m);
    ok($r['highest_fee']==='0.03','highest account fee used even when maker is more expensive');
    ok($adapter->openOrders($m)===['manual-id']&&end($ccxt->openRequests)===['XRP/USD',null,500,['source'=>'all']],
        'Bitso CCXT requires exact pair and includes all order origins');
    ok($adapter->submit($m,['side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTC'],$writeGuard)===['id'=>'venue-order'],'CCXT returns exchange ID only');
    ok($ccxt->calls[0][1]==='limit'&&$ccxt->calls[0][5]===[],'Bitso CCXT limit GTC, no generated clientOrderId');
    $adapter->cancel($m,'manual-id');
    ok($ccxt->calls[1]===['manual-id','XRP/USD'],'cancel uses actual exchange ID and exact symbol');
    $backupRequest=['role'=>'backup','side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTC'];
    $ccxt->submissionError=new \ccxt\InvalidOrder('Only one open order per symbol');
    ok($adapter->submit($m,$backupRequest,$writeGuard)===['backup_result'=>'single_order'],'Confirmed single-order restriction is scoped to Backup');
    $ccxt->submissionError=new \ccxt\RateLimitExceeded('429');
    ok($adapter->submit($m,$backupRequest,$writeGuard)===['backup_result'=>'rate_limit','retry_after_ms'=>73000],'CCXT retry time crosses the adapter');
    $ccxt->submissionError=new \ccxt\InsufficientFunds('private account detail');
    ok($adapter->submit($m,$backupRequest,$writeGuard)===['backup_result'=>'funds'],'Financial rejection exposes no exchange detail');
    foreach ([new \ccxt\DuplicateOrderId('duplicate'),new \ccxt\RequestTimeout('timeout')] as $error) {
        $ccxt->submissionError=$error;
        refuses(fn()=>$adapter->submit($m,$backupRequest,$writeGuard),'Ambiguous Backup acknowledgement must reach recovery');
    }
    $ccxt->submissionError=null;
    $trialCcxt=clone $ccxt;$trialCcxt->calls=[];
    $trialOrder=['side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTC'];
    $beforeTrial=[];
    $trialPermit=new \Trademinator\Client\M5\TrialPermit($m,$trialOrder,$writeGuard,
        static function(string $action)use(&$beforeTrial):void { $beforeTrial[]=$action; });
    $trialAdapter=new CcxtExchange($trialCcxt,$m,trial:$trialPermit);
    refuses(fn()=>$trialAdapter->submit($m,array_replace($trialOrder,['quantity'=>'6']),$writeGuard),'trial adapter rejects altered order');
    $ack=$trialAdapter->submit($m,$trialOrder,$writeGuard);$trialPermit->accepted($ack['id']);
    refuses(fn()=>$trialAdapter->submit($m,$trialOrder,$writeGuard),'trial adapter refuses duplicate submit');
    refuses(fn()=>$trialAdapter->cancel($m,'manual-id'),'trial adapter refuses unrelated cancellation');
    $trialAdapter->cancel($m,$ack['id']);
    ok($beforeTrial===['submit','cancel']&&count($trialCcxt->calls)===2,'trial transport consumes durable callbacks before its two permitted writes');
    refuses(fn()=>(new CcxtExchange($ccxt,$m))->submit($m,['side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTC'],$writeGuard),'CCXT adapter independently enforces authorization');
    refuses(fn()=>$adapter->submit($m,['side'=>'buy','price'=>'2.001','quantity'=>'5','time_in_force'=>'GTC'],$writeGuard),'CCXT adapter rejects unrounded price');
    refuses(fn()=>$adapter->submit($m,['side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTD'],$writeGuard),'unverified GTD never silently retries as GTC');
    $ccxt->has['fetchOrder']=false;
    refuses(fn()=>(new CcxtExchange($ccxt,$m,$auth,$qual))->rules($m),'unsupported mandatory CCXT capability fails qualification');
    $ccxt->has['fetchOrder']=true;
    // Exercise the exact Server exchange-information v1 contract without network traffic.
    $seconds=strtotime('2026-12-12T12:00:00Z');$feeClock=static function()use(&$seconds):int{return $seconds;};
    $published=['api_version'=>1,'exchanges'=>[
        ['class'=>'ndax','name'=>'NDAX','fees'=>['scope'=>'spot','percentage'=>true,
            'published_taker_ceiling'=>'0.002','published_maker_ceiling'=>'0.002','fee_side'=>'quote',
            'fee_side_quote_currencies'=>['CAD'],'reviewed_at'=>'2026-12-12','source'=>'https://ndax.io/en/fees']],
        ['class'=>'bitso','name'=>'Bitso','fees'=>null],
    ]];
    $serverCalls=0;$serverDown=false;
    $info=new ExchangeInformation(static function()use(&$serverCalls,&$serverDown,&$published):array {
        ++$serverCalls;if ($serverDown) { throw new \Trademinator\Client\M4\ServerRequestFailed(503); }
        return $published;
    },$feeClock);
    ok((new CcxtExchange($ccxt,$m,$auth,$qual,$info))->rules($m)['fee_source']==='ccxt_authenticated'
        && $serverCalls===0,'complete authenticated CCXT fee evidence never requests the Server');
    $ndax=clone $ccxt;$ndax->id='ndax';$ndax->has['fetchTradingFees']=false;
    $ndax->fees=['trading'=>['percentage'=>true,'maker'=>'0.002','taker'=>'0.0025']];
    $cad=['account_id'=>'ndax-fixture','exchange'=>'ndax','symbol'=>'BTC/CAD'];
    $cad2=array_replace($cad,['symbol'=>'ETH/CAD']);
    [$ndaxAuth,$ndaxQual]=approved([$cad,$cad2]);
    $warnings=[];
    $warn=static function(...$event)use(&$warnings):void{$warnings[]=$event;};
    $fallback=new CcxtExchange($ndax,$cad,$ndaxAuth,$ndaxQual,$info,$warn,$feeClock);
    $fees=$fallback->rules($cad);
    ok($fees['highest_fee']==='0.0025'&&$fees['fee_asset']==='quote'
        &&$fees['fee_source']==='server_published_fallback','NDAX published evidence fills the CCXT gap and retains higher CCXT rate');
    $seconds+=250;
    ok($serverCalls===1&&$fallback->rules($cad2)['highest_fee']==='0.0025'&&$serverCalls===1,'Server metadata cache shared across markets');
    ok($warnings===[],'successful fallback does not block or warn');
    $seconds+=51;$serverDown=true;
    refuses(fn()=>$fallback->rules($cad2),'expired Server cache cannot authorize trading during outage');
    ok(count($warnings)===1&&$warnings[0][0]==='warning'&&$warnings[0][1]==='exchange_information_unavailable'
        &&$warnings[0][2]['server_reason']==='http_503'&&str_contains($warnings[0][2]['action'],'config/exchange_fees.php'),
        'both unavailable sources produce a sysadmin warning with cause and remediation');
    $before=$serverCalls;
    refuses(fn()=>$fallback->rules($cad2),'missing fee evidence blocks all markets on this exchange account');
    ok(count($warnings)===1&&$before===$serverCalls,'blocked account retries are throttled and warnings are deduplicated');
    refuses(fn()=>$fallback->submit($cad,['side'=>'buy','price'=>'2','quantity'=>'5','time_in_force'=>'GTC'],$writeGuard),
        'blocked exchange cannot submit a new order');
    $fallback->cancel($cad,'existing-venue-id');
    ok(end($ndax->calls)===['existing-venue-id','BTC/CAD'],'safe cancellation remains available while new submissions are blocked');
    $serverDown=false;$seconds+=301;
    ok($fallback->rules($cad)['highest_fee']==='0.0025','valid evidence after cooldown restores rules without restart');
    $nonCad=array_replace($cad,['symbol'=>'BTC/USD']);
    $badScope=new CcxtExchange($ndax,$cad,$ndaxAuth,$ndaxQual,$info,$warn,$feeClock);
    refuses(fn()=>$badScope->rules($nonCad),'CAD denomination evidence is not guessed for another quote currency');
    $seconds+=301;$published['exchanges'][0]['fees']['published_maker_ceiling']=null;
    $incomplete=new CcxtExchange($ndax,$cad,$ndaxAuth,$ndaxQual,$info,$warn,$feeClock);
    refuses(fn()=>$incomplete->rules($cad),'taker-only training ceiling cannot stand in for an undocumented maker bound');
    $seconds+=301;$published['exchanges'][0]['fees']['published_maker_ceiling']='0.004';
    $higher=new CcxtExchange($ndax,$cad,$ndaxAuth,$ndaxQual,$info,$warn,$feeClock);
    ok($higher->rules($cad)['highest_fee']==='0.004','higher published maker bound wins over lower static CCXT rate');
    // Transport uses the existing authenticated Server gate and exact GET resource.
    putenv('M5_INFO_FIXTURE_KEY=fixture-only');
    $config=new \Trademinator\Client\M1\Config(['data_dir'=>$root.'/server','server_url'=>'https://example.invalid','server_api_key_env'=>'M5_INFO_FIXTURE_KEY']);
    $calls=[];
    $transport=new \Trademinator\Client\M4\Server($config,static function(...$args)use(&$calls,&$published):array {$calls[]=$args;return $published;});
    $transportInfo=ExchangeInformation::fromServer($transport);
    ok($transportInfo->fees('ndax','BTC/CAD')['maker']==='0.004'&&$calls===[['','exchanges',null,[]]],'Server fallback requests only the authenticated exchanges GET resource');
    putenv('M5_INFO_FIXTURE_KEY');

    // M5.2.7: captured live NDAX metadata (public CCXT 4.5.57).
    $captured=json_decode(file_get_contents(__DIR__.'/fixtures/m5-ndax-market-rules.json'),true,512,JSON_THROW_ON_ERROR);
    $ndaxMarkets=array_column($captured['markets'],null,'symbol');
    $expected=[
        'BTC/CAD'=>['0.01','0.00000001','0.00001','25000'],
        'ETH/CAD'=>['0.01','0.000001','0.0001','0.001'],
        'XRP/CAD'=>['0.0001','0.001','0.1','0.001'],
        'DOGE/CAD'=>['0.00001','0.01','1','0.001'],
    ];
    foreach ($ndaxMarkets as $symbol=>$definition) {
        $normalized=Rules::inspect($definition,\ccxt\TICK_SIZE);
        ok([$normalized['tick_size'],$normalized['amount_step'],$normalized['minimum_amount'],$normalized['minimum_price']]===$expected[$symbol],
            $symbol.' padded CCXT market limits normalize without rounding');
        ok($normalized['minimum_amount_status']==='published'&&$normalized['minimum_cost']===null
            &&$normalized['minimum_cost_status']==='unknown'&&$normalized['missing_minimums']===['minimum_cost'],
            $symbol.' preserves unknown minimum notional separately from known quantity');
        refuses(fn()=>Rules::minimum($normalized,'100000'),$symbol.' unresolved rule cannot size an order');
    }
    $btc=$ndaxMarkets['BTC/CAD'];
    $btc['limits']['cost']['min']='0.0000000000000000000000000000';
    $feeFixture=['maker'=>'0.002','taker'=>'0.0025','percentage'=>true,'feeSide'=>'quote'];
    $quantityOnly=Rules::from($btc,\ccxt\TICK_SIZE,$feeFixture);
    ok($quantityOnly['minimum_model']==='quantity'&&$quantityOnly['minimum_cost_status']==='explicit_zero'
        &&D::cmp(Rules::minimum($quantityOnly,'100000'),'0.00001')===0,
        'explicit zero notional permits quantity-only sizing, unlike unknown notional');
    ok(Rules::valid($quantityOnly,'buy','100000','0.00001')
        &&!Rules::valid($quantityOnly,'buy','100000','0.00000999')
        &&!Rules::valid($quantityOnly,'buy','24999.99','0.00001'),
        'known minimum quantity, precision and minimum price are enforced');
    $btc['limits']['amount']['min']='0';
    $btc['limits']['cost']['min']='5.0000000000000000000000000000';
    $costOnly=Rules::from($btc,\ccxt\TICK_SIZE,$feeFixture);
    ok($costOnly['minimum_model']==='notional'&&D::cmp(Rules::minimum($costOnly,'100000'),'0.00005')===0,
        'explicit zero quantity minimum uses amount increment and positive notional');
    $btc['limits']['amount']['min']='0.0001';
    $both=Rules::from($btc,\ccxt\TICK_SIZE,$feeFixture);
    ok($both['minimum_model']==='quantity_and_notional'&&D::cmp(Rules::minimum($both,'100000'),'0.0001')===0,
        'when both restrictions exist sizing respects the stricter minimum');
    $btc['limits']['amount']['min']=null;
    refuses(fn()=>Rules::from($btc,\ccxt\TICK_SIZE,$feeFixture),'unknown quantity minimum is not inferred from known cost');
    $btc['limits']['amount']['min']='0';
    $btc['limits']['cost']['min']='0';
    $incrementOnly=Rules::from($btc,\ccxt\TICK_SIZE,$feeFixture);
    ok($incrementOnly['minimum_model']==='increment_only'&&D::cmp(Rules::minimum($incrementOnly,'100000'),'0.00000001')===0,
        'explicit zero minimums preserve the nonzero quantity increment');

    // Keep the M1 internal strict type/scale invariant; normalize only the external boundary.
    $number=\Trademinator\Client\M3\Numbers::class;
    ok($number::decimal('0.1234567890123456789012340000')==='0.123456789012345678901234',
        '24 significant fractional places with extra zeros preserved exactly');
    ok($number::decimal('0.0000000000000000000000000000')==='0'
        &&$number::decimal('1.0000000000000000000000000000e-8')==='0.00000001',
        'all-zero and scientific notation padding normalize exactly');
    refuses(fn()=>$number::decimal('0.0000000000000000000000001000'),'25 significant fractional places still rejected');
    refuses(fn()=>$number::decimal('1.0.0000000000000000000000000000'),'malformed decimal is not repaired');
    refuses(fn()=>$number::decimal('-0.0000000000000000000000000000'),'negative padded value remains invalid');
    refuses(fn()=>Ledger::decimal('0.0100000000000000000000000000'),'internal Ledger decimal scale contract unchanged');

    // The actual adapter emits normalized limits and the successful fee fallback
    // in the warning without converting unknown minimum notional to zero.
    $ndax->marketOverrides=$ndaxMarkets;
    $published['exchanges'][0]['fees']['published_maker_ceiling']='0.002';
    $seconds+=301;
    $diagnostic=new CcxtExchange($ndax,$cad,$ndaxAuth,$ndaxQual,$info,$warn,$feeClock);
    try {
        $diagnostic->rules($cad);
        ok(false,'NDAX unknown minimum must block new orders');
    } catch (ExchangeInformationUnavailable $e) {
        $context=$e->context;
        ok($context['reason']==='market_rules_incomplete'&&$context['missing_minimums']===['minimum_cost']
            &&$context['market_rules']['minimum_amount']==='0.00001'
            &&$context['market_rules']['minimum_cost']===null
            &&$context['market_rules']['highest_fee']==='0.0025'
            &&$context['market_rules']['fee_source']==='server_published_fallback',
            'NDAX diagnostic exposes successful fee fallback and exact remaining limitation');
    }
    $writesBefore=count($ndax->calls);
    refuses(fn()=>$diagnostic->submit($cad,['side'=>'buy','price'=>'100000','quantity'=>'0.00001','time_in_force'=>'GTC'],$writeGuard),
        'unresolved NDAX minimum prevents submission even when authorized fixture is qualified');
    ok(count($ndax->calls)===$writesBefore,'blocked metadata never sends an exchange order');
    // M5.2.8 — actual Bitso metadata, authenticated fee evidence and exact-pair convention.
    $bitsoFixture=json_decode(file_get_contents(__DIR__.'/fixtures/m5-bitso-market-rules.json'),true,512,JSON_THROW_ON_ERROR);
    $bitso=clone $ccxt;
    $bitso->marketOverrides=['XRP/USD'=>$bitsoFixture['market']];
    $bitso->accountFees=['XRP/USD'=>$bitsoFixture['account_fees']];
    $bitso->fees=['trading'=>['percentage'=>null,'maker'=>null,'taker'=>null]];
    $bitso->book=$bitsoFixture['order_book'];$bitso->openRows=[];
    $bitsoPublished=['api_version'=>1,'exchanges'=>[$bitsoFixture['server_entry']]];
    $bitsoInfo=new ExchangeInformation(static function()use(&$bitsoPublished):array{return $bitsoPublished;},$feeClock);
    $bitsoAdapter=new CcxtExchange($bitso,$m,information:$bitsoInfo,warning:$warn,clock:$feeClock);
    $convention=$bitsoInfo->fees('bitso','XRP/USD');
    ok($convention===['percentage'=>true,'feeSide'=>'get','fee_side_evidence'=>'documented_examples'],
        'Server convention alone provides denomination but never invents a rate');
    refuses(fn()=>$bitsoInfo->fees('bitso','BTC/USD'),'Bitso convention is not extrapolated to other USD pairs');
    $bitsoRules=$bitsoAdapter->rules($m);
    ok($bitsoRules['highest_fee']==='0.0036'&&$bitsoRules['fee_asset']==='get'
        &&$bitsoRules['fee_source']==='server_published_fallback'&&$bitsoRules['fee_side_evidence']==='documented_examples',
        'Bitso combines actual account fees with reviewed denomination evidence');
    ok(Rules::feeAsset($bitsoRules,'buy')==='base'&&Rules::feeAsset($bitsoRules,'sell')==='quote',
        'Bitso provisional received-currency fees are side-specific');
    ok($bitsoRules['market_status']==='provisional_order_book'&&end($bitso->bookRequests)==='XRP/USD'
        &&$bitsoRules['minimum_amount']==='0.03'&&$bitsoRules['minimum_cost']==='0.5',
        'unknown Bitso active status is provisional only after exact valid order book and limits');
    ok($bitsoAdapter->openOrders($m)===[],'zero Bitso open orders accepted as complete below cap');
    $bitso->openRows=array_map(static fn($i)=>['id'=>'bitso-'.$i,'symbol'=>'XRP/USD','status'=>'open'],range(1,499));
    ok(count($bitsoAdapter->openOrders($m))===499,'Bitso list below documented cap is complete');
    $bitso->openRows[]=['id'=>'bitso-500','symbol'=>'XRP/USD','status'=>'open'];
    refuses(fn()=>$bitsoAdapter->openOrders($m),'Bitso capped open-order list cannot prove cancellation completeness');
    $bitso->openRows=[['id'=>'unexpected','symbol'=>'BTC/USD','status'=>'open']];
    refuses(fn()=>$bitsoAdapter->openOrders($m),'Bitso rejects mismatched market in filtered open-order result');
    $bitso->openRows=[['id'=>'unexpected','symbol'=>'XRP/USD','status'=>'closed']];
    refuses(fn()=>$bitsoAdapter->openOrders($m),'Bitso rejects non-open status in open-order result');
    $bitso->openRows=[['id'=>'duplicate','symbol'=>'XRP/USD','status'=>'open'],['id'=>'duplicate','symbol'=>'XRP/USD','status'=>'open']];
    refuses(fn()=>$bitsoAdapter->openOrders($m),'Bitso rejects duplicate exchange order IDs');
    $writesBefore=count($bitso->calls);
    refuses(fn()=>$bitsoAdapter->submit($m,['side'=>'buy','price'=>'0.78','quantity'=>'1','time_in_force'=>'GTC'],$writeGuard),
        'provisional market and fee evidence do not authorize live orders');
    $unqualifiedBitso=new CcxtExchange($bitso,$m,$auth,information:$bitsoInfo,warning:$warn,clock:$feeClock);
    refuses(fn()=>$unqualifiedBitso->submit($m,['side'=>'buy','price'=>'0.78','quantity'=>'1','time_in_force'=>'GTC'],$writeGuard),
        'explicit authorization without controlled qualification still blocks Bitso');
    ok(count($bitso->calls)===$writesBefore,'no Bitso exchange write during provisional qualification');

    $inactive=clone $bitso;$inactive->marketOverrides['XRP/USD']['active']=false;$n=count($inactive->bookRequests);
    refuses(fn()=>(new CcxtExchange($inactive,$m,information:$bitsoInfo,warning:$warn,clock:$feeClock))->rules($m),
        'explicitly inactive Bitso market is always blocked');
    ok(count($inactive->bookRequests)===$n,'inactive status cannot be overridden by an order book');
    foreach ([
        ['symbol'=>'BTC/USD','bids'=>[['1','1']],'asks'=>[['2','1']]],
        ['symbol'=>'XRP/USD','bids'=>[],'asks'=>[['2','1']]],
        ['symbol'=>'XRP/USD','bids'=>[['3','1']],'asks'=>[['2','1']]],
        ['symbol'=>'XRP/USD','bids'=>[['1','0']],'asks'=>[['2','1']]],
    ] as $badBook) {
        $bad=clone $bitso;$bad->book=$badBook;
        refuses(fn()=>(new CcxtExchange($bad,$m,information:$bitsoInfo,warning:$warn,clock:$feeClock))->rules($m),
            'invalid provisional Bitso book cannot establish market availability');
    }
    $noLimits=clone $bitso;$noLimits->marketOverrides['XRP/USD']['limits']['cost']['min']=null;
    refuses(fn()=>(new CcxtExchange($noLimits,$m,information:$bitsoInfo,warning:$warn,clock:$feeClock))->rules($m),
        'valid Bitso book cannot replace unknown mandatory minimums');
    $noRates=clone $bitso;$noRates->accountFees=[];
    refuses(fn()=>(new CcxtExchange($noRates,$m,information:$bitsoInfo,warning:$warn,clock:$feeClock))->rules($m),
        'Bitso denomination-only fallback cannot replace missing authenticated fee rates');
    $bitsoPublished['exchanges'][0]['spot_fee_convention']['symbols']=['*'];$seconds+=301;
    refuses(fn()=>$bitsoInfo->fees('bitso','XRP/USD'),'malformed wildcard fee convention is rejected');
    $bitsoPublished['exchanges'][0]=$bitsoFixture['server_entry'];$seconds+=301;
    $bitsoPublished['exchanges'][0]['spot_fee_convention']['reviewed_at']='2099-01-01';
    refuses(fn()=>$bitsoInfo->fees('bitso','XRP/USD'),'future reviewed fee convention is rejected');
    $bitsoPublished['exchanges'][0]=$bitsoFixture['server_entry'];$seconds+=301;

    // M5.2.10: documented Crypto.com USD spot limit-order minimums.
    $cryptoFixture=json_decode(file_get_contents(__DIR__.'/fixtures/m5-cryptocom-market-rules.json'),true,512,JSON_THROW_ON_ERROR);
    $cryptoMarkets=array_column($cryptoFixture['markets'],null,'symbol');
    $cryptoFees=['maker'=>'0.0025','taker'=>'0.005','percentage'=>true,'feeSide'=>'quote'];
    $asks=['BTC/USD'=>'50000','ETH/USD'=>'2000','XRP/USD'=>'0.8'];
    foreach ($cryptoMarkets as $symbol=>$definition) {
        $r=Rules::cryptoComUsd($definition,\ccxt\TICK_SIZE,$cryptoFees,$asks[$symbol]);
        ok($r['minimum_amount']===$definition['precision']['amount']&&$r['minimum_cost']==='1'
            &&$r['minimum_cost_status']==='documented_usd_notional'&&$r['minimum_amount_status']==='documented_quantity_tick'
            &&$r['missing_minimums']===[]&&$r['minimum_policy_source']===$cryptoFixture['policy_source'],
            $symbol.' documented USD minimum and quantity tick replace unknown CCXT minimums');
    }
    $r=Rules::cryptoComUsd($cryptoMarkets['ETH/USD'],\ccxt\TICK_SIZE,$cryptoFees,'2000');
    ok(D::cmp(Rules::minimum($r,'3000','buy'),'0.0005')===0
        &&D::cmp(Rules::minimum($r,'3000','sell'),'0.0004')===0
        &&D::cmp(Rules::minimum($r,'1000','buy'),'0.001')===0,
        'Crypto.com buy minimum uses the lower of limit and ask; sell uses limit, rounded up');
    ok(!Rules::valid($r,'buy','3000','0.0004')&&Rules::valid($r,'sell','3000','0.0004')
        &&Rules::valid($r,'buy','3000','0.0005'),'effective-price minimum is enforced in order validation');
    refuses(fn()=>Rules::minimum($r,'3000'),'Crypto.com requires explicit order side for minimum calculation');
    $higher=$cryptoMarkets['ETH/USD'];$higher['limits']['cost']['min']='2';$higher['limits']['amount']['min']='0.002';
    $strict=Rules::cryptoComUsd($higher,\ccxt\TICK_SIZE,$cryptoFees,'2000');
    ok($strict['minimum_cost']==='2'&&$strict['minimum_amount']==='0.002'
        &&D::cmp(Rules::minimum($strict,'3000','buy'),'0.002')===0,'stricter CCXT minimums are retained');
    $other=$cryptoMarkets['ETH/USD'];$other['symbol']='ETH/BTC';
    refuses(fn()=>Rules::cryptoComUsd($other,\ccxt\TICK_SIZE,$cryptoFees,'0.03'),'non-USD Crypto.com pair requires verified quote index conversion');
    $inactive=$cryptoMarkets['ETH/USD'];$inactive['active']=false;
    refuses(fn()=>Rules::cryptoComUsd($inactive,\ccxt\TICK_SIZE,$cryptoFees,'2000'),'documented policy does not override inactive market');
    $zero=$cryptoMarkets['ETH/USD'];$zero['precision']['amount']='0';
    refuses(fn()=>Rules::cryptoComUsd($zero,\ccxt\TICK_SIZE,$cryptoFees,'2000'),'documented policy cannot invent missing quantity precision');

    $crypto=clone $ccxt;$crypto->id='cryptocom';$crypto->marketOverrides=$cryptoMarkets;
    $crypto->accountFees=['ETH/USD'=>$cryptoFees];$crypto->fees=['trading'=>[]];
    $crypto->book=['symbol'=>'ETH/USD','bids'=>[['1999','1']],'asks'=>[['2000','1']]];
    $cm=['account_id'=>'crypto-fixture','exchange'=>'cryptocom','symbol'=>'ETH/USD'];
    [$ca,$cq]=approved([$cm]);
    $adapterCrypto=new CcxtExchange($crypto,$cm,$ca,$cq,warning:$warn,clock:$feeClock);
    $before=count($crypto->bookRequests);
    $one=$adapterCrypto->rules($cm);
    ok($one['best_ask']==='2000'&&count($crypto->bookRequests)===$before+1,'Crypto.com obtains fresh best ask for initial market rules');
    $crypto->book=['symbol'=>'ETH/USD','bids'=>[['999','1']],'asks'=>[['1000','1']]];
    $two=$adapterCrypto->rules($cm);
    ok($two['best_ask']==='1000'&&count($crypto->bookRequests)===$before+2,
        'Crypto.com cached metadata never caches effective price');
    $writes=count($crypto->calls);
    refuses(fn()=>$adapterCrypto->submit($cm,['side'=>'buy','price'=>'3000','quantity'=>'0.0005','time_in_force'=>'GTC'],$writeGuard),
        'fresh lower ask blocks a formerly valid buy before exchange submission');
    ok(count($crypto->calls)===$writes&&count($crypto->bookRequests)===$before+3,
        'submission independently refreshes ask and sends no invalid order');
    $crypto->book=['symbol'=>'ETH/USD','bids'=>[['1','1']],'asks'=>[]];
    refuses(fn()=>$adapterCrypto->rules($cm),'missing ask cannot use cached quote or permit sizing');
    $wrong=clone $crypto;$wrong->marketOverrides['ETH/BTC']=$other;
    $wrong->accountFees=['ETH/BTC'=>$cryptoFees];
    $cross=array_replace($cm,['symbol'=>'ETH/BTC']);
    refuses(fn()=>(new CcxtExchange($wrong,$cross,warning:$warn,clock:$feeClock))->rules($cross),
        'non-USD spot market is blocked even when an account fee is available');

    // M5.2.12A: real authenticated response shape with missing metadata.
    $seconds=strtotime('2026-12-14T12:00:00Z');
    $cryptoPublished=['api_version'=>1,'exchanges'=>[['class'=>'cryptocom','name'=>'Crypto.com',
        'fees'=>['scope'=>'spot','percentage'=>true,'published_taker_ceiling'=>'0.005','published_maker_ceiling'=>null,
            'fee_side'=>null,'fee_side_quote_currencies'=>[],'reviewed_at'=>'2026-10-01','source'=>'https://crypto.com/exchange/document/fees-limits'],
        'spot_fee_convention'=>['scope'=>'spot','symbols'=>['ETH/USD'],'percentage'=>true,'fee_side'=>'get',
            'evidence_status'=>'documented_examples','reviewed_at'=>'2026-12-14',
            'source'=>'https://help.crypto.com/en/articles/9755982-arbitrage-trading-bot',
            'additional_source'=>'https://exchange-docs.crypto.com/exchange/v1/rest-ws/index-insto-8556ea5c-4dbb-44d4-beb0-20a4d31f63a7.html']]]];
    $cryptoInfo=new ExchangeInformation(static fn()=> $cryptoPublished,$feeClock);
    $actual=clone $crypto;$actual->book=['symbol'=>'ETH/USD','bids'=>[['1999','1']],'asks'=>[['2000','1']]];
    $actual->accountFees=['ETH/USD'=>['maker'=>'0.0025','taker'=>'0.005','percentage'=>null,'tierBased'=>null]];
    $actual->marketOverrides['ETH/USD']+=['baseId'=>'ETH','quoteId'=>'USD'];
    $actualAdapter=new CcxtExchange($actual,$cm,$ca,$cq,$cryptoInfo,$warn,$feeClock);
    $r=$actualAdapter->rules($cm);
    ok($r['fee_asset']==='get' && $r['fee_source']==='server_published_fallback'
        && D::cmp($r['highest_fee'],'0.005')===0 && $r['minimum_cost']==='1'
        && $r['fee_side_evidence']==='documented_examples',
        'Crypto.com actual rate shape plus scoped reviewed denomination resolves market rules');
    $actualAdapter->submit($cm,['side'=>'buy','price'=>'2000','quantity'=>'0.001','time_in_force'=>'GTC'],$writeGuard);
    ok(end($actual->calls)[5]===['timeInForce'=>'GTC','fee_instrument_name'=>'ETH'],
        'Crypto.com BUY requests exact received currency through CCXT');
    $actualAdapter->submit($cm,['side'=>'sell','price'=>'2000','quantity'=>'0.001','time_in_force'=>'GTC'],$writeGuard);
    ok(end($actual->calls)[5]===['timeInForce'=>'GTC','fee_instrument_name'=>'USD'],
        'Crypto.com SELL requests exact received currency through CCXT');
    $writes=count($actual->calls);
    refuses(fn()=>$actualAdapter->submit($cm,['side'=>'buy','price'=>'2000','quantity'=>'0.001','time_in_force'=>'GTC']),
        'qualified CCXT submission still requires a financial handoff guard');
    $drift=false;$guardCalls=0;$bookReads=count($actual->bookRequests);
    $actual->bookHook=static function()use(&$drift):void { $drift=true; };
    $guard=static function()use(&$drift,&$guardCalls):void {
        ++$guardCalls;
        if ($drift) { throw new RuntimeException('Financial evidence changed during adapter readback.'); }
    };
    refuses(fn()=>$actualAdapter->submit($cm,['side'=>'buy','price'=>'2000','quantity'=>'0.001','time_in_force'=>'GTC'],$guard),
        'CCXT financial guard runs after its internal fresh order-book request');
    ok($guardCalls===1 && count($actual->bookRequests)===$bookReads+1 && count($actual->calls)===$writes,
        'late adapter invalidation never reaches create_order');
    $actual->bookHook=null;
    $outside=array_replace($cm,['symbol'=>'BTC/USD']);
    $actual->accountFees['BTC/USD']=$actual->accountFees['ETH/USD'];
    refuses(fn()=>$actualAdapter->rules($outside),'Crypto.com reviewed ETH/USD denomination not assumed for unrelated market');
    $missing=clone $actual;$missing->accountFees=[];
    refuses(fn()=>(new CcxtExchange($missing,$cm,information:$cryptoInfo,warning:$warn,clock:$feeClock))->rules($cm),
        'Crypto.com denomination and taker ceiling cannot replace missing maker evidence');
    $denied=new class($actual) {
        public string $id='cryptocom';
        public array $has,$fees;
        public int $precisionMode;
        public function __construct(private object $actual){$this->has=$actual->has;$this->fees=$actual->fees;$this->precisionMode=$actual->precisionMode;}
        public function fetch_trading_fees():array{throw new \ccxt\PermissionDenied('cryptocom {"code":10003,"original":"PRIVATE_SIGNATURE"}');}
        public function __call($method,$args){return $this->actual->$method(...$args);}
    };
    $before=count($warnings);
    try {
        (new CcxtExchange($denied,$cm,information:$cryptoInfo,warning:$warn,clock:$feeClock))->rules($cm);
        ok(false,'Crypto.com IP failure must block private access');
    } catch(ExchangeInformationUnavailable $e) {
        ok($e->context['reason']==='ip_not_whitelisted'&&$e->context['exchange_code']==='10003'
            && !str_contains(json_encode($e->context),'PRIVATE_SIGNATURE') && count($warnings)===$before+1,
            'Crypto.com private IP rejection cannot be bypassed with public fee fallback');
    }

    // Kraken account fee rates are authenticated; currency preference is
    // not a guarantee. Aggregate rounding is a conservative offline preview.
    $krakenMarket=['symbol'=>'BTC/USD','spot'=>true,'active'=>true,
        'precision'=>['price'=>'0.1','amount'=>'0.00000001'],
        'limits'=>['amount'=>['min'=>'0.00006'],'cost'=>['min'=>'0.5']],
        'info'=>['lot_decimals'=>'8','cost_decimals'=>'5']];
    $krakenFees=['maker'=>'0.004','taker'=>'0.008','percentage'=>true,'tierBased'=>true];
    $k=Rules::krakenSpot($krakenMarket,\ccxt\TICK_SIZE,$krakenFees);
    ok($k['fee_asset']==='either'&&$k['highest_fee']==='0.008'
        &&Rules::feeAsset($k,'buy')==='quote'&&Rules::feeAsset($k,'sell')==='base',
        'Kraken variable fee policy reserves the currency being spent');
    ok($k['fee_base_step']==='0.00000001'&&$k['fee_quote_step']==='0.00001'
        &&D::cmp(Rules::sizingFee($k),'0.008')>0&&$k['fee_rounding_status']==='per_fill_unverified'
        &&$k['live_fee_policy_ready']===false,
        'Kraken aggregate rounding allowance comes from documented precision, not a live fee guarantee');
    ok(D::cmp(Rules::reserveUnit($k,'buy','50000'),'50400')>0
        &&D::cmp(Rules::reserveUnit($k,'sell','50000'),'1.008')>0,
        'Kraken previews reserve a rounded conservative fee for either spending asset');
    $noKrakenPrecision=$krakenMarket;unset($noKrakenPrecision['info']['cost_decimals']);
    refuses(fn()=>Rules::krakenSpot($noKrakenPrecision,\ccxt\TICK_SIZE,$krakenFees),
        'Kraken does not guess missing fee precision');
    // Actual M3 LIFO calculation protects both dimensions at once; a mixture
    // of base and quote deductions cannot overstate the profitable prefix.
    $kfee='0.02';
    $baseCapacity=$math->profitableSellCapacity($a,$mid,'4',$kfee,'base','0');
    $quoteCapacity=$math->profitableSellCapacity($a,$mid,'4',$kfee,'quote','0');
    $eitherCapacity=$math->profitableSellCapacity($a,$mid,'4',$kfee,'either','0');
    ok(D::cmp($eitherCapacity,$baseCapacity)<=0&&D::cmp($eitherCapacity,$quoteCapacity)<=0,
        'Kraken conservative Comptability capacity cannot exceed either single-currency outcome');
    // Profit threshold where the combined adverse reserve matters.
    ok($math->profitableSellCapacity($a,$mid,'3.08','0.02','either','0')==='0',
        'mixed fee allowance can reject marginal LIFO sale rather than skip a lot');

    $kraken=clone $ccxt;$kraken->id='kraken';$kraken->marketOverrides=['BTC/USD'=>$krakenMarket];
    $kraken->accountFees=['BTC/USD'=>$krakenFees];
    $kraken->fees=['trading'=>['maker'=>'0.0016','taker'=>'0.0026','percentage'=>true]];
    $km=['account_id'=>'kraken-fixture','exchange'=>'kraken','symbol'=>'BTC/USD'];
    [$ka,$kq]=approved([$km]);
    $kinfo=new ExchangeInformation(static fn()=>['api_version'=>1,'exchanges'=>[['class'=>'kraken','name'=>'Kraken',
        'fees'=>['scope'=>'spot','percentage'=>true,'published_taker_ceiling'=>'0.008','published_maker_ceiling'=>null,
            'fee_side'=>null,'fee_side_quote_currencies'=>[],'reviewed_at'=>'2026-10-02',
            'source'=>'https://www.kraken.com/features/fee-schedule']]]],$feeClock);
    $kAdapter=new CcxtExchange($kraken,$km,$ka,$kq,$kinfo,$warn,$feeClock);
    $kr=$kAdapter->rules($km);
    ok($kr['highest_fee']==='0.008'&&$kr['fee_asset']==='either'
        &&$kr['fee_side_evidence']==='documented_preference_not_guarantee'
        &&$kr['live_fee_policy_ready']===false,'Kraken actual fee response and reviewed Server ceiling produce provisional market rules');
    $writes=count($kraken->calls);
    refuses(fn()=>$kAdapter->submit($km,['side'=>'buy','price'=>'50000','quantity'=>'0.001','time_in_force'=>'GTC'],$writeGuard),
        'Kraken unverified per-fill rounding independently blocks submission even with fixture authorization');
    ok(count($kraken->calls)===$writes,'Kraken fee-policy gate prevents CCXT transmission');
    $blockedVenue=new FakeExchange();$blockedVenue->rulesOverride=['live_fee_policy_ready'=>false];
    $blockedAcct=new FakeAccounting($blockedVenue,$clock);
    $blockedJournal=new Journal($root.'/kraken-fee-gate');
    $blockedExec=new Execution($blockedJournal,$blockedVenue,$blockedAcct,$ka,$kq,$clock);
    $blockedResult=$blockedExec->evaluate($km,$now,$now+60000,
        static function(){throw new RuntimeException('Server signal must not be requested');},
        static function(){throw new RuntimeException('Strategy must not be requested');});
    ok($blockedResult['status']==='blocked_fee_policy'&&$blockedVenue->submitted===[],
        'unverified fee policy blocks evaluation before the Server signal and any order');
    $kraken->accountFees=['BTC/USD'=>['maker'=>'0.004','percentage'=>true]];
    refuses(fn()=>(new CcxtExchange($kraken,$km,information:$kinfo,warning:$warn,clock:$feeClock))->rules($km),
        'Kraken cannot substitute a public fee ceiling for missing authenticated rates');
    // Factory selects shared actual-fee reader for M5.
    putenv('M5_KRAKEN_KEY=fixture-only');putenv('M5_KRAKEN_SECRET=fixture-only');
    $kAccount=['account_id'=>'fixture','exchange'=>'kraken','history_since_ms'=>0,
        'api_key_env'=>'M5_KRAKEN_KEY','secret_env'=>'M5_KRAKEN_SECRET'];
    $kSettings=\Trademinator\Client\M3\Settings::validate(['accounts'=>[$kAccount]]);
    $reader=CcxtSnapshot::create('kraken',$kSettings,$kAccount);
    ok($reader->readerClass()===\Trademinator\Client\M3\KrakenReadClient::class,
        'M5 Kraken snapshot uses same actual-fee reader as M3');
    $reader->close();putenv('M5_KRAKEN_KEY');putenv('M5_KRAKEN_SECRET');

    foreach (['bitso','kraken','ndax','binance','cryptocom'] as $exchange) {
        $class='\\ccxt\\'.$exchange;$instance=new $class();
        ok(($instance->features['spot']['createOrder']['timeInForce']['GTD']??false)!==true,
            $exchange.' locked CCXT spot GTD not advertised (no network)');
    }
    echo json_encode(['milestone'=>'M5.2','status'=>'passed','checks'=>$checks,'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
        // Release every commercial journal owner before removing SQLite files on Windows.
    unset($commercialExecution,$expiring,$commercialJournal);
unset($nested,$partialBridge,$bridge,$math,$db,$ledger,$journal,$reopened,$restored,$service,$off,$notQualified,$blockedExec,$blockedJournal);
    gc_collect_cycles();Backup::removeTree($root);
}
