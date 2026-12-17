<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M3\Normalize;
use Trademinator\Client\M4\Decimal as D;

/**
 * One scheduled market evaluation. No timer, websocket, individual-order polling,
 * or automatic order retries. The exchange owns every order identity.
 */
final class Execution
{
    private readonly Closure $clock;
    public function __construct(private readonly Journal $journal,private readonly ExchangePort $exchange,
        private readonly AccountingPort $accounting,private readonly Authorization $authorization=new Authorization(),
        private readonly Qualification $qualification=new Qualification(),?Closure $clock=null,
        private readonly ?Closure $lifecycle=null,private readonly ?OrderObservation $observation=null, private readonly ?Closure $commercial=null)
    {
        $this->clock=$clock??static fn():int=>(int)floor(microtime(true)*1000);
    }
    private function now():int { return ($this->clock)(); }
    private function authorize(array $m):void
    {
        if ($this->lifecycle!==null) { ($this->lifecycle)($m); }
        $this->authorization->requireWrite($m);$this->qualification->requireQualified($m);
    }
    private function owned(array $m,callable $work):mixed
    {
        // Shared financial ownership is acquired before any exchange I/O or
        // journal mutation. A busy M3 preparation simply defers the evaluation.
        return $this->accounting->withOwnership($m,fn()=>$this->journal->locked($m,function()use($m,$work):mixed {
            $this->authorize($m);
            return $work();
        }));
    }
    private function terminal(array $row,string $id,array $m):bool
    {
        if (($row['id']??null)!==$id || ($row['symbol']??null)!==$m['symbol']) {
            throw new RuntimeException('Mismatched authoritative exchange order identity.');
        }
        return in_array($row['status']??null,['filled','cancelled','expired','rejected'],true);
    }
    private function mark(array $m,int $slot,string $phase,array $ids):void
    {
        $this->journal->mark($m,$slot,$phase,$ids,$this->now());
    }

    /** Before consulting the Server, cancel all market orders, including manual/foreign-origin orders. */
    private function reconcile(array $m,int $slot,array $ids):array
    {
        $this->mark($m,$slot,'reconciling',$ids);
        $open=$this->exchange->openOrders($m);
        $ids=array_values(array_unique([...$ids,...$open]));
        $this->mark($m,$slot,'reconciling',$ids);
        if ($open!==[]) { $this->accounting->invalidate($m); }
        foreach ($open as $id) {
            // Parent shutdown, reload or a changed market revokes cancellation
            // as well as submission. Do not swallow a revoked lifecycle guard.
            $this->authorize($m);
            // A fill may win the cancellation race. The final status, not the
            // cancel response, is authoritative. Try every discovered order.
            try { $this->exchange->cancel($m,$id); } catch (Throwable) {}
        }
        foreach ($ids as $id) {
            if (!$this->terminal($this->exchange->order($m,$id),$id,$m)) {
                throw new RuntimeException('An exchange order is not terminal; market remains suspended.');
            }
        }
        if ($this->exchange->openOrders($m)!==[]) { throw new RuntimeException('Open orders remain after cancellation.'); }
        $this->authorize($m);
        $after=$this->now();
        $financial=$this->accounting->reconcile($m,$ids,$after);
        if (($financial['reconciled']??null)!==true || !is_int($financial['at_ms']??null) || $financial['at_ms']<$after
            || !is_array($financial['balances']??null)) {
            throw new RuntimeException('Authoritative accounting reconciliation is incomplete.');
        }
        if ($this->exchange->openOrders($m)!==[]) { throw new RuntimeException('New exchange orders appeared during reconciliation.'); }
        // Funds must match the fresh financial snapshot, not an old wallet cache.
        $balances=$this->exchange->balances($m);
        $this->observation?->markWalletReviewed();
        if ($balances!==$financial['balances']) { throw new RuntimeException('Account balances changed after reconciliation.'); }
        $this->accounting->assertCurrent($m);
        $this->mark($m,$slot,'reconciled',[]);
        return $balances;
    }
    /** Observe outstanding orders before any cancellation. No submissions on this path. */
    private function reviewOpen(array $m,int $slot,array $ids,StrategyProvider $strategy,callable $consult,?array &$signal):?array
    {
        $open=$this->exchange->openOrders($m);
        if (!$open) { return null; }
        $ids=array_values(array_unique([...$ids,...$open]));
        $rows=[];$known=[];
        foreach ($ids as $id) {
            $row=$this->exchange->order($m,$id);
            $terminal=$this->terminal($row,$id,$m);
            if (!in_array($id,$open,true)) {
                if (!$terminal) { throw new RuntimeException('Missing order requires reconciliation.'); }
                continue;
            }
            if ($terminal || !in_array($row['status'],['open','partially_filled'],true)) {
                throw new RuntimeException('Order changed during review.');
            }
            $rows[$id]=$row;
            $known[$id]=$this->journal->identity($m,$id);
        }
        $snapshot=$this->accounting->reconcile($m,$ids,$this->now(),$rows);
        $wallet=$this->exchange->balances($m);
        if ($wallet!==$snapshot['balances'] || $this->exchange->openOrders($m)!==$open) {
            throw new RuntimeException('Account changed during order review.');
        }
        $this->authorize($m);
        $this->accounting->assertCurrent($m);
        if ($this->commercial!==null && !($this->commercial)($m,true)) { return null; }
        try { $signal=$consult($m); }
        catch (Throwable $error) {
            // A failed read cannot authorize a replacement. Only expired managed orders may be cancelled.
            foreach ($open as $id) {
                if (!$known[$id] || (int)$known[$id]['expires_at_ms']>$this->now()) { continue; }
                $this->authorize($m);
                $this->mark($m,$slot,'reconciling',$ids);
                $this->accounting->invalidate($m);
                $this->exchange->cancel($m,$id);
                if (!$this->terminal($this->exchange->order($m,$id),$id,$m)) {
                    throw new RuntimeException('Expiry cancellation not confirmed.');
                }
                unset($rows[$id]);
            }
            $this->accounting->reconcile($m,$ids,$this->now(),$rows);
            $remaining=array_values(array_filter($open,fn($id)=>isset($rows[$id])));
            $this->mark($m,$slot,$remaining?'awaiting_evaluation':'complete',$remaining);
            return ['status'=>'communication_warning','orders'=>[],'warning'=>$error::class];
        }
        $hold=($signal['evidence']['reason']??null)==='server_hold';
        if (!$hold && !($signal['eligible']??false)) { return null; }
        $side=strtolower(reset($rows)['side']);
        if (!$hold && $signal['action']!==$side) { return null; }
        if (count($open)>2 || !in_array($side,['buy','sell'],true)) { return null; }
        $rules=$this->exchange->rules($m);
        $review=$strategy->review($m,$side,$rules);
        usort($open,fn($a,$b)=>D::cmp($rows[$a]['price'],$rows[$b]['price'])*($side==='buy'?-1:1));
        $held='0';$previous=null;$keep=[];$drop=[];
        foreach ($open as $i=>$id) {
            $row=$rows[$id];$identity=$known[$id];
            $price=D::value($row['price'],true);
            $remaining=D::sub($row['amount'],$row['filled']);
            $role=$identity['role']??($i===0?'main':'backup');
            $valid=$row['type']==='LIMIT' && strtolower($row['side'])===$side && D::cmp($remaining,'0')>0
                && (!$identity || ($identity['side']===$side && D::cmp($identity['price'],$price)===0))
                && ($previous===null || D::cmp($price,$previous)!==0);
            if ($role==='main') {
                $valid=$valid && $i===0 && TwoOrder::relevant($price,$review['price'],$rules['tick_size']);
            } else {
                $valid=$valid && ($i===0 || $keep!==[]) && ($side==='buy'?D::cmp($price,$review['price'])<0:D::cmp($price,$review['price'])>0);
            }
            if ($side==='sell' && $valid) {
                $capacity=$this->accounting->sellCapacity($m,$price,$rules,$review['minimum_profit'],$held);
                $valid=D::cmp($remaining,$capacity)<=0;
            }
            if ($valid) {
                $held=D::add($held,D::mul($remaining,Rules::reserveUnit($rules,$side,$price)));
                $keep[$id]=$row;
            } else { $drop[]=$id; }
            $previous=$price;
        }
        if (!$keep) { return null; }
        if ($side==='buy') {
            [, $quote]=explode('/',$m['symbol']);
            $budget=TwoOrder::budget(self::free($wallet)[$quote]??'0',$held,$review['count'],$review['risk']);
            if (D::cmp($held,$budget['cap'])>0) { return null; }
        }
        if ($this->now()>=($signal['expires_at_ms']??0)) { return null; }
        foreach ($drop as $id) {
            $this->authorize($m);
            $this->mark($m,$slot,'reconciling',$ids);
            $this->accounting->invalidate($m);
            $this->exchange->cancel($m,$id);
            if (!$this->terminal($this->exchange->order($m,$id),$id,$m)) {
                throw new RuntimeException('Cancellation not confirmed.');
            }
        }
        if ($drop) { $this->accounting->reconcile($m,$ids,$this->now(),$keep); }
        $retained=array_values(array_diff($open,$drop));
        $this->observation?->markWalletReviewed();
        foreach ($keep as $row) {
            if (!$hold && isset($known[$row['id']])) { $this->journal->renew($m,$row['id'],$signal['expires_at_ms']); }
            $this->observation?->submitted($row,['quantity'=>$row['amount'],'side'=>$side,'price'=>$row['price'],'role'=>$known[$row['id']]['role']??'external'],$strategy,$this->now());
        }
        $this->mark($m,$slot,'awaiting_evaluation',$retained);
        $result=['status'=>'retained','orders'=>[],'retained'=>$retained];
        if (!$hold && !$drop && count($retained)===1 && ($known[$retained[0]]['role']??null)==='main'
            && ($signal['evidence']['detail']['market']['signal']['backup_context']['supported']??false)===true) {
            // This balance already excludes the Main. Only its remaining commitment counts toward the pair limit.
            $result['resume']=['wallet'=>$wallet,'held'=>$held,'row'=>$keep[$retained[0]]];
        }
        return $result;
    }

    private static function free(array $balances):array
    {
        $free=[];
        foreach ($balances as $currency=>$balance) {
            $free[$currency]=D::value($balance['free']??null);
        }
        return $free;
    }
    /** Recovery never requests a signal or resubmits the failed evaluation. */
    public function recover(array $market):array
    {
        $m=Journal::market($market);$this->authorize($m);
        return $this->owned($m,function()use($m):array {
            $old=$this->journal->state($m);
            if ($old===null || in_array($old['phase'],['complete','awaiting_evaluation'],true)) { return ['status'=>'nothing_to_recover']; }
            $slot=(int)$old['slot'];
            try {
                // An interrupted Backup write does not revoke a confirmed, unexpired Main.
                // Preserve the fence on any mismatch until a complete M3 read succeeds.
                if ($this->accounting instanceof Comptability && $this->journal->backupInterrupted($m,$slot)) {
                    $open=$this->exchange->openOrders($m);
                    $retained=[];
                    foreach ($open as $id) {
                        $known=$this->journal->identity($m,$id);
                        if (($known['role']??null)!=='main' || $known['expires_at_ms']<=$this->now()
                            || !in_array($id,$old['exchange_ids'],true)) { continue; }
                        $row=$this->exchange->order($m,$id);
                        if ($this->terminal($row,$id,$m) || $row['type']!=='LIMIT' || strtolower($row['side'])!==$known['side']
                            || D::cmp($row['price'],$known['price'])!==0) { throw new RuntimeException('Main changed during recovery.'); }
                        $retained[$id]=$row;
                    }
                    if (count($retained)===1) {
                        if (array_diff($open,$old["exchange_ids"])) { throw new RuntimeException("Unidentified outstanding order during Backup recovery."); }
                        $ids=array_values(array_unique([...$old['exchange_ids'],...$open]));
                        $this->mark($m,$slot,'submitting_backup',$ids);
                        foreach ($open as $id) {
                            if (isset($retained[$id])) { continue; }
                            $this->authorize($m);
                            $this->accounting->invalidate($m);
                            $this->exchange->cancel($m,$id);
                            if (!$this->terminal($this->exchange->order($m,$id),$id,$m)) {
                                throw new RuntimeException('Backup cancellation not confirmed.');
                            }
                        }
                        $snapshot=$this->accounting->reconcile($m,$ids,$this->now(),$retained);
                        $remaining=array_values(array_filter($open,fn($id)=>isset($retained[$id])));
                        if ($this->exchange->openOrders($m)!==$remaining || $this->exchange->balances($m)!==$snapshot['balances']) {
                            throw new RuntimeException('Account changed during Backup recovery.');
                        }
                        $this->accounting->assertCurrent($m);
                        $this->mark($m,$slot,'awaiting_evaluation',$remaining);
                        return ['status'=>'recovered','retained'=>$remaining];
                    }
                }
                $this->reconcile($m,$slot,$old['exchange_ids']);
                $this->mark($m,$slot,'complete',[]);
                return ['status'=>'recovered'];
            } catch (Throwable $error) {
                $this->mark($m,$slot,'uncertain',$this->journal->state($m)['exchange_ids']??[]);
                throw $error;
            }
        });
    }

    /**
     * $consult is the sole Server signal request for this live cycle.
     * StrategyProvider supplies versioned prices/risk/liquidity with freshness guards.
     * Offline fixture callbacks remain supported; production wiring uses StrategyProvider.
     * All trading gates and the supervised worker lease are checked before writes.
     */
    public function evaluate(array $market,int $slot,int $nextEvaluation,callable $consult,callable $strategy):array
    {
        $m=Journal::market($market);$this->authorize($m);
        if ($this->accounting instanceof Comptability) { $this->accounting->assertEvaluationScope($m); }
        if ($strategy instanceof StrategyProvider) { $strategy->assertAccountingScope($this->accounting); }
        return $this->owned($m,function()use($m,$slot,$nextEvaluation,$consult,$strategy):array {
            $old=$this->journal->state($m);
            if ($old!==null && $slot<=(int)$old['slot']) { return ['status'=>'duplicate_or_expired_slot','orders'=>[]]; }
            if ($slot<0 || $slot>$this->now() || $nextEvaluation<=$this->now()) { return ['status'=>'expired_slot','orders'=>[]]; }
            $ids=$old['exchange_ids']??[];
            try {
                $signal=$resume=null;
                if ($strategy instanceof StrategyProvider && $this->accounting instanceof Comptability
                    && in_array($old['phase']??'complete',['complete','awaiting_evaluation'],true)) {
                    $review=$this->reviewOpen($m,$slot,$ids,$strategy,$consult,$signal);
                    if ($review!==null) {
                        if (!isset($review['resume'])) { return $review; }
                        $resume=$review['resume'];
                        unset($review['resume']);
                        $ids=$review['retained'];
                    }
                }
                if ($resume) { $balances=$resume['wallet']; }
                else { $balances=$this->reconcile($m,$slot,$ids);$ids=[]; }
                $this->authorize($m);
                try { $this->journal->assertNoSharedUncertain($m); }
                catch (RuntimeException $conflict) {
                    // This market is already clean. Do not create a second uncertain-write
                    // marker merely because another market still requires recovery.
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_shared_currency','orders'=>[]];
                }
                if ($this->commercial !== null && !($this->commercial)($m, true)) {
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_commercial','orders'=>[]];
                }
                try { $rules=$this->exchange->rules($m); }
                catch (ExchangeInformationUnavailable $unavailable) {
                    // Cancellation and accounting are verified; no new write was attempted.
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_exchange_information','orders'=>[],'warning'=>$unavailable->context];
                }
                if (($rules['live_fee_policy_ready']??true)!==true) {
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_fee_policy','orders'=>[]];
                }
                if ($this->now()>=$nextEvaluation) {
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);return ['status'=>'expired_slot','orders'=>[]];
                }
                $this->accounting->assertCurrent($m);
                $this->authorize($m);
                $signal??=$consult($m);
                $this->authorize($m);
                $this->accounting->assertCurrent($m);
                $side=$signal['action']??null;
                if ($side==='hodl') { $side='hold'; }
                if (!in_array($side,['hold','buy','sell'],true) || ($side!=='hold' && (!is_int($signal['expires_at_ms']??null) || ($signal['eligible']??null)!==true))) {
                    throw new RuntimeException('Invalid live Server signal.');
                }
                $expires=min($nextEvaluation,$signal['expires_at_ms']??$nextEvaluation);
                if ($side==='hold' || $this->now()>=$expires) {
                    if ($resume) { return $review; }
                    $this->mark($m,$slot,'complete',[]);return ['status'=>$side==='hold'?'hold':'expired_signal','orders'=>[]];
                }
                $candidates=$strategy($m,$signal,$rules,$balances,[
                    'slot_ms'=>$slot,'next_evaluation_ms'=>$nextEvaluation,'expires_at_ms'=>$expires,
                ]);
                $strategyReport=$strategy instanceof StrategyProvider?['strategy'=>$strategy->report()]:[];
                $strategyDigest=$strategyReport['strategy']['input_sha256']??null;
                $strategyGuard=static function()use($strategy,$m,$strategyDigest):void {
                    if ($strategy instanceof StrategyProvider) { $strategy->assertCurrent($m,$strategyDigest); }
                };
                $strategyGuard();$this->accounting->assertCurrent($m);
                $free=self::free($balances);$reservedBase='0';$orders=[];$mainPrice=null;
                [$base]=explode('/',$m['symbol']);
                $pairRemaining=null;
                if ($resume) {
                    if (empty($candidates['main'])) { return $review; }
                    $mainPrice=$resume['row']['price'];
                    $candidate=$candidates['main'];
                    if (!TwoOrder::relevant($mainPrice,$candidate['price'],$rules['tick_size'])) { return $review; }
                    $candidates['main']['price']=$mainPrice;
                    if ($side==='sell') { $reservedBase=$resume['held']; }
                    else {
                        [, $quote]=explode('/',$m['symbol']);
                        $pairRemaining=TwoOrder::budget($free[$quote]??'0',$resume['held'],$candidate['quote_markets'],$candidate['risk_factor'])['remaining'];
                    }
                }
                foreach ($resume?['backup']:['main','backup'] as $role) {
                    if ($role==='backup' && $this->now()>=$expires) { break; }
                    if ($role==='backup' && $strategy instanceof StrategyProvider) {
                        unset($candidates['backup']);
                        if (empty($candidates['main'])) { break; }
                        $main=$candidates['main'];
                        $eligible=function(string $price)use($main,$m,$rules,$side,$nextEvaluation,$free,$reservedBase,$pairRemaining,$strategyGuard):bool {
                            $strategyGuard();
                            $this->accounting->assertCurrent($m);
                            $plan=Planner::make($m,$rules,['price'=>$price]+$main,$side,'backup',$nextEvaluation,
                                $free,$this->accounting,$reservedBase,$pairRemaining);
                            return $plan!==null && D::cmp($plan['price'],$price)===0;
                        };
                        [$tested,$trace]=$strategy->backup($main,$eligible);
                        $strategyReport['backup']=$trace;
                        if ($tested===null) { break; }
                        $candidates['backup']=['price'=>$tested]+$main;
                    }
                    if (!isset($candidates[$role]) || $this->now()>=$expires) { break; }
                    $order=Planner::make($m,$rules,$candidates[$role],$side,$role,$nextEvaluation,$free,$this->accounting,$reservedBase,$pairRemaining);
                    if ($order===null) { break; }
                    if ($role==='backup' && ($side==='buy'?D::cmp($order['price'],$mainPrice)>=0:D::cmp($order['price'],$mainPrice)<=0)) { break; }
                    // Before every submission, write the uncertainty marker and
                    // recheck scope, expiry and actual spendable funds.
                    $this->authorize($m);
                    $this->accounting->assertCurrent($m);
                    $strategyGuard();
                    $openNow=$this->exchange->openOrders($m);
                    if (array_diff($openNow,$ids)!==[]) { throw new RuntimeException('New unrelated order appeared during evaluation.'); }
                    if ($resume && ($openNow!==$ids || $this->exchange->order($m,$ids[0])!==$resume['row'])) { return $review; }
                    $walletNow=$this->exchange->balances($m);
                    if ($resume && $walletNow!==$balances) { return $review; }
                    $this->observation?->markWalletReviewed();
                    if ($role==='main' && $walletNow!==$balances) { throw new RuntimeException('Wallet changed after obtaining the Server signal.'); }
                    $fresh=self::free($walletNow);
                    foreach ($free as $currency=>$amount) { $free[$currency]=D::min($amount,$fresh[$currency]??'0'); }
                    if ($this->now()>=$expires) { break; }
                    if (($rules['minimum_price_basis']??null)==='limit_or_best_ask_buy') {
                        // Re-plan against fresh effective-price evidence; submission
                        // independently rechecks it again before the write.
                        $rules=$this->exchange->rules($m);
                        if ($this->now()>=$expires) { break; }
                    }
                    $order=Planner::make($m,$rules,$candidates[$role],$side,$role,$nextEvaluation,$free,$this->accounting,$reservedBase,$pairRemaining);
                    if ($order===null) { break; }
                    if ($role==='backup' && ($side==='buy'?D::cmp($order['price'],$mainPrice)>=0:D::cmp($order['price'],$mainPrice)<=0)) { break; }
                    if ($role==='backup' && D::cmp($order['price'],$candidates[$role]['price'])!==0 && $strategy instanceof StrategyProvider) { break; }
                    // Wallet/order/rule reads above may run async callbacks.
                    // Recheck after those reads, immediately before the write.
                    $this->authorize($m);
                    $this->accounting->assertCurrent($m);
                    $strategyGuard();
                    if ($this->now()>=$expires) { break; }
                    if ($this->commercial !== null && !($this->commercial)($m, false)) { throw new RuntimeException('Paid market permission expired.'); }
                    $this->mark($m,$slot,'submitting_'.$role,$ids);
                    $this->accounting->invalidate($m);
                    $this->accounting->assertCurrent($m);
                    $ack=$this->exchange->submit($m,$order,function()use($m,$expires,$strategyGuard):void {
                        $this->authorize($m);
                        $this->accounting->assertCurrent($m);
                        $strategyGuard();
                        if ($this->commercial !== null && !($this->commercial)($m, false)) { throw new RuntimeException('Paid market permission expired.'); }
                        if ($this->now()>=$expires) { throw new RuntimeException('Live evaluation expired before exchange submission.'); }
                    });
                    $id=Normalize::id($ack['id']??null);
                    if (in_array($id,$ids,true)) { throw new RuntimeException('Duplicate exchange-issued order identity.'); }
                    $ids[]=$id;$this->mark($m,$slot,'submitting_'.$role,$ids);
                    $confirmed=$this->exchange->order($m,$id);
                    if (($confirmed['id']??null)!==$id || ($confirmed['symbol']??null)!==$m['symbol']
                        || strtolower($confirmed['side']??'')!==$side || ($confirmed['type']??null)!=='LIMIT'
                        || D::cmp(D::value($confirmed['amount']??null,true),$order['quantity'])!==0
                        || D::cmp(D::value($confirmed['price']??null,true),$order['price'])!==0) {
                        throw new RuntimeException('Exchange acknowledgement does not match the intended LIMIT order.');
                    }
                    $accepted=in_array($confirmed['status']??null,['open','partially_filled','filled'],true);
                    if (!$accepted && !$this->terminal($confirmed,$id,$m)) { throw new RuntimeException('Unverified exchange acceptance.'); }
                    $this->observation?->submitted($confirmed,$order,$strategy,$this->now());
                    if (!$accepted) {
                        if ($role==='backup' && $confirmed['status']==='rejected') { $strategyReport['backup_result']='rejected'; }
                        break;
                    }
                    if ($role==='backup') { $strategyReport['backup_result']='accepted'; }
                    $parent=$role==='backup'?($resume?$ids[0]:$orders[0]['exchange_order_id']):null;
                    $this->journal->remember($m,$id,$order,$parent,$confirmed['client_order_id']??null,$signal['expires_at_ms']);
                    $orders[]=['parent_id'=>$parent,'exchange_order_id'=>$id,'role'=>$role,'status'=>$confirmed['status']]+$order;
                    if ($role==='main' && $side==='buy') {
                        $main=$candidates['main'];
                        $cap=TwoOrder::budget($free[$order['reserve_currency']],'0',$main['quote_markets'],$main['risk_factor'])['cap'];
                        $pairRemaining=D::max('0',D::sub($cap,$order['reserve_amount']));
                    }
                    $free[$order['reserve_currency']]=D::sub($free[$order['reserve_currency']],$order['reserve_amount']);
                    if ($order['reserve_currency']===$base) { $reservedBase=D::add($reservedBase,$order['reserve_amount']); }
                    $mainPrice??=$order['price'];
                    // Main acceptance, not complete fill, is the Backup prerequisite.
                }
                $this->mark($m,$slot,$ids===[]?'complete':'awaiting_evaluation',$ids);
                if ($resume && !$orders) { return $review+$strategyReport; }
                if ($resume) { $strategyReport['retained']=$review['retained']; }
                return ['status'=>$orders===[]?'no_order':'submitted','orders'=>$orders]+$strategyReport;
            } catch (Throwable $error) {
                $state=$this->journal->state($m);
                // A failure before a new cycle marker leaves the previous marker intact.
                if (($state['phase']??null)==='awaiting_evaluation' && isset($resume) && (int)$state['slot']===$slot) {
                    return $review+['warning'=>$error::class];
                }
                if ($state!==null && (int)$state['slot']===$slot) {
                    $this->mark($m,$slot,'uncertain',$state['exchange_ids']);
                }
                throw $error;
            }
        });
    }
}
