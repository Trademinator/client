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

    private function reconcileAccounting(array $m,array $ids,int $after,array $retained=[]):array
    {
        return $this->accounting instanceof Comptability
            ?$this->accounting->reconcile($m,$ids,$after,$retained,$this->journal)
            :$this->accounting->reconcile($m,$ids,$after,$retained);
    }

    /** Disputes never authorize the normal all-orders replacement path. */
    public function cancelManaged(array $market):void
    {
        $m=Journal::market($market);
        $this->owned($m,function()use($m):void {
            $cycle=$this->journal->state($m);
            $ids=$cycle['exchange_ids']??[];
            $open=$this->exchange->openOrders($m);
            $retained=[];$failed=false;
            foreach ($open as $id) {
                try {
                    $identity=$this->journal->identity($m,$id);
                    $row=$this->exchange->order($m,$id);
                    if ($this->terminal($row,$id,$m)) { continue; }
                    if ($identity===null) { $retained[$id]=$row; continue; }
                    if (!in_array($identity['role'],['main','backup'],true)
                        || ($row['type']??null)!=='LIMIT' || strtolower($row['side']??'')!==$identity['side']
                        || !is_string($row['price']??null) || bccomp($row['price'],$identity['price'],24)!==0
                        || !in_array($row['status'],['open','partially_filled'],true)) {
                        throw new RuntimeException('Conflicting managed order evidence.');
                    }
                    $ids[]=$id;
                    $this->authorize($m);
                    $this->accounting->invalidate($m);
                    try { $this->exchange->cancel($m,$id); } catch (Throwable) { /* Verify a possible fill or lost response. */ }
                    if (!$this->terminal($this->exchange->order($m,$id),$id,$m)) { $failed=true; }
                } catch (Throwable) { $failed=true; }
            }
            if ($failed || in_array($cycle['phase']??'', ['submitting_main','submitting_backup','uncertain'],true)) {
                throw new RuntimeException('Managed orders require further verification.');
            }
            foreach ($this->exchange->openOrders($m) as $id) {
                if (!isset($retained[$id]) || $this->journal->identity($m,$id)!==null) {
                    throw new RuntimeException('Orders changed during emergency cancellation.');
                }
            }
            $this->authorize($m);
            $after=$this->now();
            $result=$this->reconcileAccounting($m,array_values(array_unique([...$ids,...$open])),$after,$retained);
            if (($result['reconciled']??false)!==true || ($result['at_ms']??0)<$after
                || !BalanceSnapshot::same($this->exchange->balances($m),$result['balances'])) {
                throw new RuntimeException('Emergency reconciliation incomplete.');
            }
            $this->accounting->assertCurrent($m);
            if ($cycle) { $this->mark($m,(int)$cycle['slot'],'complete',[]); }
        });
    }

    /** Before consulting the Server, cancel all market orders, including manual/foreign-origin orders. */
    private function reconcile(array $m,int $slot,array $ids,?bool &$filledDuringCancel=null):array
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
            $final=$this->exchange->order($m,$id);
            if (in_array($id,$open,true) && $final['status']==='filled') { $filledDuringCancel=true; }
            if (!$this->terminal($final,$id,$m)) {
                throw new RuntimeException('An exchange order is not terminal; market remains suspended.');
            }
        }
        if ($this->exchange->openOrders($m)!==[]) { throw new RuntimeException('Open orders remain after cancellation.'); }
        $this->authorize($m);
        $after=$this->now();
        $financial=$this->reconcileAccounting($m,$ids,$after);
        if (($financial['reconciled']??null)!==true || !is_int($financial['at_ms']??null) || $financial['at_ms']<$after
            || !is_array($financial['balances']??null)) {
            throw new RuntimeException('Authoritative accounting reconciliation is incomplete.');
        }
        if ($this->exchange->openOrders($m)!==[]) { throw new RuntimeException('New exchange orders appeared during reconciliation.'); }
        // Funds must match the fresh financial snapshot, not an old wallet cache.
        $balances=$this->exchange->balances($m);
        $this->observation?->markWalletReviewed();
        if (!BalanceSnapshot::same($balances,$financial['balances'])) { throw new RuntimeException('Account balances changed after reconciliation.'); }
        $this->accounting->assertCurrent($m);
        $this->mark($m,$slot,'reconciled',[]);
        return $balances;
    }
    /** A repriced Main did not qualify. Cancel only the Backup that was awaiting it. */
    private function abandonReplacement(array $m,int $slot,array $ids,array $resume,array $review):array
    {
        if (!$resume['replace']) { return $review; }
        $id=$resume['row']['id'];
        $this->mark($m,$slot,'reconciling',$ids);
        $this->authorize($m);
        $this->accounting->invalidate($m);
        try { $this->exchange->cancel($m,$id); } catch (Throwable) {}
        if (!$this->terminal($this->exchange->order($m,$id),$id,$m) || $this->exchange->openOrders($m)) {
            throw new RuntimeException('Unable to verify cancellation of incompatible Backup.');
        }
        $snapshot=$this->reconcileAccounting($m,$ids,$this->now());
        if (!BalanceSnapshot::same($this->exchange->balances($m),$snapshot['balances']) || $this->exchange->openOrders($m)) {
            throw new RuntimeException('Account changed after Backup cancellation.');
        }
        $this->accounting->assertCurrent($m);
        $this->observation?->closed($id);
        $this->mark($m,$slot,'complete',[]);
        return ['status'=>'no_order','orders'=>[]];
    }

    /** Observe outstanding orders before any cancellation. No submissions on this path. */
    private function reviewOpen(array $m,int $slot,array $ids,int $next,StrategyProvider $strategy,callable $consult,?array &$signal):?array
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
        $snapshot=$this->reconcileAccounting($m,$ids,$this->now(),$rows);
        $wallet=$this->exchange->balances($m);
        if (!BalanceSnapshot::same($wallet,$snapshot['balances']) || $this->exchange->openOrders($m)!==$open) {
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
            $this->reconcileAccounting($m,$ids,$this->now(),$rows);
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
        $review=$strategy->review($m,$side,$rules,$signal,$next,in_array('backup',array_column(array_filter($known),'role'),true),$wallet);
        $replace=false;$filled=false;
        usort($open,fn($a,$b)=>D::cmp($rows[$a]['price'],$rows[$b]['price'])*($side==='buy'?-1:1));
        $held='0';$mainHeld='0';$backupMinimum='0';$previous=null;$keep=[];$drop=[];
        foreach ($open as $i=>$id) {
            $row=$rows[$id];$identity=$known[$id];
            $price=D::value($row['price'],true);
            $remaining=D::sub($row['amount'],$row['filled']);
            $role=$identity['role']??($i===0?'main':'backup');
            $valid=$row['type']==='LIMIT' && strtolower($row['side'])===$side && D::cmp($remaining,'0')>0
                && (!$identity || ($identity['side']===$side && D::cmp($identity['price'],$price)===0))
                && ($previous===null || D::cmp($price,$previous)!==0);
            if ($role==='main') {
                $valid=$valid && $i===0 && TwoOrder::relevant($price,$review['price'],$rules['tick_size'],$review['atr']);
            } else {
                $replace=$i===1 && !$keep && !$hold && $identity && ($known[$open[0]]['role']??null)==='main'
                    && $identity['parent_id']===$open[0];
                $valid=$valid && ($i===0 || $keep || $replace)
                    && TwoOrder::compatible($side,$review['price'],$price)
                    && ($hold || ($review['target']!==null && TwoOrder::relevant($price,$review['target'],$rules['tick_size'],$review['atr'],$review['retention'])
                        && (!$this->journal->cluster($m,$id) || TwoOrder::nearCluster($price,$review['clusters'],$rules['tick_size'],$review['atr']))));
            }
            if ($side==='sell' && $valid) {
                $capacity=$this->accounting->sellCapacity($m,$price,$rules,$review['minimum_profit'],$held);
                $valid=D::cmp($remaining,$capacity)<=0;
            }
            if ($valid) {
                $held=D::add($held,D::mul($remaining,Rules::reserveUnit($rules,$side,$price)));
                if ($role==='main') { $mainHeld=$held; }
                elseif ($side==='buy' && $identity) {
                    $backupMinimum=D::mul(Rules::minimum($rules,$price,'buy'),Rules::reserveUnit($rules,'buy',$price));
                }
                $keep[$id]=$row;
            } else { $drop[]=$id; }
            $previous=$price;
        }
        if (!$keep) { return null; }
        if ($side==='buy') {
            [, $quote]=explode('/',$m['symbol']);
            $referenceHeld=$held;
            foreach ($drop as $id) {
                if (($known[$id]['side']??null)==='buy' && strtolower($rows[$id]['side'])==='buy') {
                    $referenceHeld=D::add($referenceHeld,D::mul(D::sub($rows[$id]['amount'],$rows[$id]['filled']),
                        Rules::reserveUnit($rules,'buy',$rows[$id]['price'])));
                }
            }
            $budget=TwoOrder::budget(self::free($wallet)[$quote]??'0',$referenceHeld,$review['count'],$review['risk'],$review['allocation_share']??null);
            if (D::cmp($held,$budget['cap'])>0) {
                $dedust=D::cmp($mainHeld,'0')>0 && D::cmp($mainHeld,$budget['cap'])<0
                    && D::cmp(D::sub($held,$mainHeld),$backupMinimum)<=0;
                if (!$dedust) {
                    if (count($keep)!==2 || D::cmp($mainHeld,$budget['cap'])>0) { return null; }
                    unset($keep[$open[1]]);
                    $drop[]=$open[1];$held=$mainHeld;
                }
            }
        }
        if ($this->now()>=($signal['expires_at_ms']??0)) { return null; }
        foreach ($drop as $id) {
            $this->authorize($m);
            $this->mark($m,$slot,'reconciling',$ids);
            $this->accounting->invalidate($m);
            try { $this->exchange->cancel($m,$id); } catch (Throwable) {}
            $final=$this->exchange->order($m,$id);
            $filled=$filled || $final['status']==='filled';
            if (!$this->terminal($final,$id,$m)) {
                throw new RuntimeException('Cancellation not confirmed.');
            }
        }
        $retained=array_values(array_diff($open,$drop));
        if ($drop) {
            $snapshot=$this->reconcileAccounting($m,$ids,$this->now(),$keep);
            $wallet=$this->exchange->balances($m);
            if (!BalanceSnapshot::same($wallet,$snapshot['balances']) || $this->exchange->openOrders($m)!==$retained) {
                throw new RuntimeException('Account changed after selective cancellation.');
            }
            $this->accounting->assertCurrent($m);
            if ($side==='buy') {
                $budget=TwoOrder::budget(self::free($wallet)[$quote]??'0',$held,$review['count'],$review['risk'],$review['allocation_share']??null);
                if (D::cmp($held,$budget['cap'])>0) {
                    $this->reconcile($m,$slot,$ids);
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'no_order','orders'=>[]];
                }
            }
        }
        $this->observation?->markWalletReviewed();
        foreach ($keep as $row) {
            if (!$hold && isset($known[$row['id']])) { $this->journal->renew($m,$row['id'],$signal['expires_at_ms']); }
            $this->observation?->submitted($row,['quantity'=>$row['amount'],'side'=>$side,'price'=>$row['price'],'role'=>$known[$row['id']]['role']??'external'],$strategy,$this->now());
        }
        $this->mark($m,$slot,'awaiting_evaluation',$retained);
        $result=['status'=>'retained','orders'=>[],'retained'=>$retained];
        if (!$hold && !$filled && count($retained)===1 && ($replace || (($known[$retained[0]]['role']??null)==='main'
            && ($signal['evidence']['detail']['market']['signal']['backup_context']['supported']??false)===true))) {
            // Exchange free funds already exclude the surviving order.
            $result['resume']=['replace'=>$replace,'atr'=>$review['atr'],'wallet'=>$wallet,'held'=>$held,'row'=>$keep[$retained[0]]];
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
                        $snapshot=$this->reconcileAccounting($m,$ids,$this->now(),$retained);
                        $remaining=array_values(array_filter($open,fn($id)=>isset($retained[$id])));
                        if ($this->exchange->openOrders($m)!==$remaining || !BalanceSnapshot::same($this->exchange->balances($m),$snapshot['balances'])) {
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
                    $review=$this->reviewOpen($m,$slot,$ids,$nextEvaluation,$strategy,$consult,$signal);
                    if ($review!==null) {
                        if (!isset($review['resume'])) { return $review; }
                        $resume=$review['resume'];
                        unset($review['resume']);
                        $ids=$review['retained'];
                    }
                }
                $replace=$resume['replace']??false;
                $heldQuote=$replace && $signal['action']==='buy'?$resume['held']:'0';
                if ($resume) { $balances=$resume['wallet']; }
                else {
                    $filledDuringCancel=false;
                    $balances=$this->reconcile($m,$slot,$ids,$filledDuringCancel);$ids=[];
                    if ($filledDuringCancel) {
                        $this->mark($m,$slot,'complete',[]);
                        return ['status'=>'no_order','orders'=>[]];
                    }
                }
                $this->authorize($m);
                try { $this->journal->assertNoSharedUncertain($m); }
                catch (RuntimeException $conflict) {
                    // This market is already clean. Do not create a second uncertain-write
                    // marker merely because another market still requires recovery.
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_shared_currency','orders'=>[]];
                }
                if ($this->commercial !== null && !($this->commercial)($m, true)) {
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_commercial','orders'=>[]];
                }
                try { $rules=$this->exchange->rules($m); }
                catch (ExchangeInformationUnavailable $unavailable) {
                    // Cancellation and accounting are verified; no new write was attempted.
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_exchange_information','orders'=>[],'warning'=>$unavailable->context];
                }
                if (($rules['live_fee_policy_ready']??true)!==true) {
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
                    $this->mark($m,$slot,'complete',[]);
                    return ['status'=>'blocked_fee_policy','orders'=>[]];
                }
                if ($this->now()>=$nextEvaluation) {
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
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
                    if ($resume) { return $this->abandonReplacement($m,$slot,$ids,$resume,$review); }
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
                if ($resume && !$replace) {
                    if (empty($candidates['main'])) { return $review; }
                    $mainPrice=$resume['row']['price'];
                    $candidate=$candidates['main'];
                    if (!TwoOrder::relevant($mainPrice,$candidate['price'],$rules['tick_size'],$resume['atr'])) { return $review; }
                    $candidates['main']['price']=$mainPrice;
                    if ($side==='sell') { $reservedBase=$resume['held']; }
                    else {
                        [, $quote]=explode('/',$m['symbol']);
                        $pairRemaining=TwoOrder::budget($free[$quote]??'0',$resume['held'],$candidate['quote_markets'],$candidate['risk_factor'],$candidate['allocation_share']??null)['remaining'];
                    }
                }
                foreach ($replace?['main']:($resume?['backup']:['main','backup']) as $role) {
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
                    $order=Planner::make($m,$rules,$candidates[$role],$side,$role,$nextEvaluation,$free,$this->accounting,$reservedBase,$pairRemaining,$heldQuote);
                    if ($order===null) { break; }
                    if ($strategy instanceof StrategyProvider && !$strategy->permitsLimit($side,$order['price'])) { break; }
                    if ($role==='backup' && ($side==='buy'?D::cmp($order['price'],$mainPrice)>=0:D::cmp($order['price'],$mainPrice)<=0)) { break; }
                    // Before every submission, write the uncertainty marker and
                    // recheck scope, expiry and actual spendable funds.
                    $this->authorize($m);
                    $this->accounting->assertCurrent($m);
                    $strategyGuard();
                    $openNow=$this->exchange->openOrders($m);
                    if (array_diff($openNow,$ids)!==[]) { throw new RuntimeException('New unrelated order appeared during evaluation.'); }
                    if ($role==='backup' && !$resume && $strategy instanceof StrategyProvider) {
                        // Main may have traded during the Backup forecast.
                        if ($openNow!==$ids) { break; }
                        $parentNow=$this->exchange->order($m,$ids[0]);
                        if ($parentNow['status']!=='open' || !isset($parentNow['filled'])
                            || D::cmp($parentNow['filled'],'0')!==0) { break; }
                    }
                    if ($resume && ($openNow!==$ids || $this->exchange->order($m,$ids[0])!==$resume['row'])) {
                        $this->mark($m,$slot,'reconciling',$ids);
                        throw new RuntimeException('Surviving order changed during replacement.');
                    }
                    $walletNow=$this->exchange->balances($m);
                    if ($resume && !BalanceSnapshot::same($walletNow,$balances)) {
                        $this->mark($m,$slot,'reconciling',$ids);
                        throw new RuntimeException('Wallet changed during replacement.');
                    }
                    $this->observation?->markWalletReviewed();
                    if ($role==='main' && !BalanceSnapshot::same($walletNow,$balances)) { throw new RuntimeException('Wallet changed after obtaining the Server signal.'); }
                    $fresh=self::free($walletNow);
                    foreach ($free as $currency=>$amount) { $free[$currency]=D::min($amount,$fresh[$currency]??'0'); }
                    if ($this->now()>=$expires) { break; }
                    if (($rules['minimum_price_basis']??null)==='limit_or_best_ask_buy') {
                        // Re-plan against fresh effective-price evidence; submission
                        // independently rechecks it again before the write.
                        $rules=$this->exchange->rules($m);
                        if ($this->now()>=$expires) { break; }
                    }
                    $order=Planner::make($m,$rules,$candidates[$role],$side,$role,$nextEvaluation,$free,$this->accounting,$reservedBase,$pairRemaining,$heldQuote);
                    if ($order===null) { break; }
                    if ($strategy instanceof StrategyProvider && !$strategy->permitsLimit($side,$order['price'])) { break; }
                    if ($role==='backup' && ($side==='buy'?D::cmp($order['price'],$mainPrice)>=0:D::cmp($order['price'],$mainPrice)<=0)) { break; }
                    if ($role==='backup' && D::cmp($order['price'],$candidates[$role]['price'])!==0 && $strategy instanceof StrategyProvider) { break; }
                    if ($replace) {
                        $row=$resume['row'];
                        if (!TwoOrder::compatible($side,$order['price'],$row['price'])) { break; }
                        if ($side==='sell' && D::cmp(D::sub($row['amount'],$row['filled']),
                            $this->accounting->sellCapacity($m,$row['price'],$rules,$candidates['main']['minimum_profit'],$order['reserve_amount']))>0) { break; }
                    }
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
                    if ($role==='backup' && !isset($ack['id']) && isset($ack['backup_result'])) {
                        $strategyReport+=array_intersect_key($ack,array_flip(['backup_result','retry_after_ms']));
                        break;
                    }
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
                        if ($role==='backup' && $confirmed['status']==='rejected') { $strategyReport['backup_result']=$confirmed['backup_result']??'rejected'; }
                        break;
                    }
                    if ($role==='backup') { $strategyReport['backup_result']='accepted'; }
                    $parent=$role==='backup'?($resume?$ids[0]:$orders[0]['exchange_order_id']):null;
                    $this->journal->remember($m,$id,$order,$parent,$confirmed['client_order_id']??null,$signal['expires_at_ms']);
                    if ($replace) { $this->journal->reparent($m,$resume['row']['id'],$id); }
                    if ($role==='backup' && TwoOrder::nearCluster($order['price'],$strategyReport['backup']['forecast']['clusters']??[],'0','0')) {
                        $this->journal->cluster($m,$id,true);
                    }
                    $orders[]=['parent_id'=>$parent,'exchange_order_id'=>$id,'role'=>$role,'status'=>$confirmed['status']]+$order;
                    if ($role==='main' && $side==='buy') {
                        $main=$candidates['main'];
                        $cap=TwoOrder::budget($free[$order['reserve_currency']],'0',$main['quote_markets'],$main['risk_factor'],$main['allocation_share']??null)['cap'];
                        $pairRemaining=D::max('0',D::sub($cap,$order['reserve_amount']));
                    }
                    $free[$order['reserve_currency']]=D::sub($free[$order['reserve_currency']],$order['reserve_amount']);
                    if ($order['reserve_currency']===$base) { $reservedBase=D::add($reservedBase,$order['reserve_amount']); }
                    $mainPrice??=$order['price'];
                    // A newly executed Main changes the reference. Wait for
                    // reconciliation before proposing another limit.
                    if ($role==='main' && $strategy instanceof StrategyProvider
                        && ($confirmed['status']!=='open' || D::cmp($confirmed['filled']??'0','0')>0)) { break; }
                    if ($order['dedusted']??false) { break; }
                }
                if ($replace && !$orders) {
                    return $this->abandonReplacement($m,$slot,$ids,$resume,$review)+$strategyReport;
                }
                $this->mark($m,$slot,$ids===[]?'complete':'awaiting_evaluation',$ids);
                if ($resume && !$orders) { return $review+$strategyReport; }
                if ($resume) { $strategyReport['retained']=$review['retained']; }
                $allocationStatus=$strategyReport['strategy']['allocation_status']??null;
                $status=$orders!==[]?'submitted':($allocationStatus==='awaiting_sufficient_allocation'
                    ?'awaiting_sufficient_allocation':($allocationStatus==='missing_minimum_trade'
                    ?'minimum_trade_information_missing':'no_order'));
                return ['status'=>$status,'orders'=>$orders]+$strategyReport;
            } catch (Throwable $error) {
                $state=$this->journal->state($m);
                // A failure before a new cycle marker leaves the previous marker intact.
                if (($state['phase']??null)==='awaiting_evaluation' && isset($resume) && (int)$state['slot']===$slot) {
                    if (!$resume['replace']) { return $review+['warning'=>$error::class]; }
                    // A replacement interrupted before submission must be reconciled before retry.
                }
                if ($state!==null && (int)$state['slot']===$slot) {
                    $this->mark($m,$slot,'uncertain',$state['exchange_ids']);
                }
                throw $error;
            }
        });
    }
}
