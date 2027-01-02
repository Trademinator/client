<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M4\Decimal as D;
use Trademinator\Client\M3\Normalize;

/** Explicit minimum-size test, not an autonomous decision or a temporary production qualification. */
final class ControlledLive
{
    public function __construct(private readonly QualificationStore $store,private readonly array $settings,
        private readonly Journal $journal,private readonly Closure $guard,
        private readonly Closure $clock) {}

    private function now():int { return ($this->clock)(); }
    private function fresh(array $r):void
    {
        if ($r['read_only_review']===null||$r['final_review']!==null
            ||time()<$r['read_only']['captured_at']||time()-$r['read_only']['captured_at']>86400) {
            throw new RuntimeException('Fresh, reviewed read-only preparation is required before controlled live.');
        }
    }
    private static function funds(array $rules,array $order,array $wallet,string $symbol,string $cap):void
    {
        [$base,$quote]=explode('/',$symbol);
        $side=$order['side'];$price=$order['price'];$qty=$order['quantity'];
        if (($rules['live_fee_policy_ready']??null)!==true||!Rules::valid($rules,$side,$price,$qty)
            ||D::cmp($qty,Rules::minimum($rules,$price,$side))!==0) {
            throw new RuntimeException('Reviewed order is no longer the verified exchange minimum.');
        }
        // Even if the venue charges the received asset, conservatively bound
        // quote-value exposure including the highest fee.
        $cost=bcmul(bcmul($price,$qty,48),D::add('1',Rules::sizingFee($rules,$price)),48);
        $currency=$side==='buy'?$quote:$base;
        $reserve=bcmul($qty,Rules::reserveUnit($rules,$side,$price),48);
        if (bccomp($cost,$cap,48)>0||bccomp($reserve,D::value($wallet[$currency]['free']??'0'),48)>0) {
            throw new RuntimeException('Trial exceeds the explicit quote cap or available balance.');
        }
    }
    private static function walletDigest(array $wallet):string
    { return hash('sha256',json_encode(BalanceSnapshot::canonical($wallet),JSON_THROW_ON_ERROR)); }

    public function plan(array $market,ExchangePort $exchange,string $side,string $price,string $cap):array
    {
        $m=Journal::market($market);($this->guard)();
        $r=$this->store->current($m,$this->settings);$this->fresh($r);
        if (!in_array($side,['buy','sell'],true)||count($r['controlled_evidence'])>=12
            ||(isset($r['trial'])&&!in_array($r['trial']['state'],['planned','verified'],true))) {
            throw new RuntimeException('Unresolved trial or invalid side; no new plan.');
        }
        if ($this->journal->state($m)!==null&&$this->journal->state($m)['phase']!=='complete') {
            throw new RuntimeException('Existing execution journal must be reconciled first.');
        }
        $this->journal->assertNoSharedUncertain($m);
        $price=D::value($price,true);$cap=D::value($cap,true);
        $rules=$exchange->rules($m);$wallet=$exchange->balances($m);
        if ($exchange->openOrders($m)!==[]) { throw new RuntimeException('Existing orders prevent controlled live.'); }
        $order=['side'=>$side,'price'=>$price,'quantity'=>Rules::minimum($rules,$price,$side),'time_in_force'=>'GTC'];
        self::funds($rules,$order,$wallet,$m['symbol'],$cap);
        ($this->guard)();
        $r['trial']=['state'=>'planned','order'=>$order,'quote_cap'=>$cap,
            'wallet_digest'=>self::walletDigest($wallet),'fee_ceiling'=>$rules['highest_fee'],'fee_asset'=>$rules['fee_asset'],
            'expires_ms'=>$this->now()+300000,'id'=>bin2hex(random_bytes(16)),
            'order_id'=>null,'cancel_acknowledged'=>false];
        return $this->store->save($r);
    }

    private function verifyOrder(array $m,array $order,string $id,array $actual):void
    {
        if (($actual['id']??null)!==$id||($actual['symbol']??null)!==$m['symbol']
            ||strtolower($actual['side']??'')!==$order['side']||($actual['type']??null)!=='LIMIT'
            ||D::cmp(D::value($actual['amount']??null,true),$order['quantity'])!==0
            ||D::cmp(D::value($actual['price']??null,true),$order['price'])!==0
            ||!in_array($actual['status']??null,['open','partially_filled','filled','cancelled'],true)) {
            throw new RuntimeException('Controlled-live exchange order identity or terms did not match.');
        }
    }

    /** Factory constructs the production adapter only after the exact action token is checked. */
    public function execute(array $market,string $token,Closure $factory,AccountingPort $accounting,Closure $ledgerProof):array
    {
        $m=Journal::market($market);
        return $this->journal->locked($m,function()use($m,$token,$factory,$accounting,$ledgerProof):array {
            $r=$this->store->current($m,$this->settings);$this->fresh($r);
            $this->store->requireToken($r,'execute_trial',$token);
            if (($r['trial']['state']??null)!=='planned'||$this->now()>=$r['trial']['expires_ms']) {
                throw new RuntimeException('Controlled-live plan expired or was already consumed.');
            }
            $this->journal->assertNoSharedUncertain($m);
            $old=$this->journal->state($m);
            if ($old!==null&&$old['phase']!=='complete') { throw new RuntimeException('Execution journal is not clean.'); }
            $slot=max($this->now(),(int)($old['slot']??-1)+1);
            $order=$r['trial']['order'];$id=null;$attempted=false;
            $check=function(string $operation)use($m,&$r):void {
                ($this->guard)();
                $current=$this->store->current($m,$this->settings);
                if ($current['revision']!==$r['revision']||($operation==='submit'&&$this->now()>=$r['trial']['expires_ms'])) {
                    throw new RuntimeException('Trial evidence changed or expired.');
                }
            };
            $begin=function(string $operation)use($m,$slot,&$r,&$id,&$attempted):void {
                $r['trial']['state']=$operation==='submit'?'submitting':'cancelling';
                $r['trial']['slot']=$slot;$r['trial']['attempt_at_ms']=$this->now();
                if ($operation==='submit') { $r['trial']['submitted_at_ms']=$this->now(); }
                $r=$this->store->save($r);$attempted=true;
                $this->journal->mark($m,$slot,$operation==='submit'?'submitting_main':'uncertain',$id===null?[]:[$id],$this->now());
            };
            $permit=new TrialPermit($m,$order,$check,$begin,static function(array $rules)use($order,&$r):void {
                if (($rules['fee_asset']??null)!==$r['trial']['fee_asset']||D::cmp($rules['highest_fee'],$r['trial']['fee_ceiling'])>0
                    ||D::cmp(Rules::minimum($rules,$order['price'],$order['side']),$order['quantity'])!==0) {
                    throw new RuntimeException('Reviewed minimum or fee ceiling changed at transport.');
                }
            });
            $exchange=$factory($permit);
            if (!$exchange instanceof ExchangePort) { throw new RuntimeException('Invalid trial exchange port.'); }
            $work=function()use($m,$slot,$order,$exchange,$accounting,$permit,$check,$ledgerProof,&$r,&$id):array {
                $check('submit');
                if ($exchange->openOrders($m)!==[]) { throw new RuntimeException('Existing order prevents trial.'); }
                $reconciled=$accounting->reconcile($m,[],$this->now());
                if (($reconciled['reconciled']??null)!==true) { throw new RuntimeException('Fresh financial preparation required.'); }
                $wallet=$exchange->balances($m);$rules=$exchange->rules($m);
                if (self::walletDigest($wallet)!==$r['trial']['wallet_digest']||!BalanceSnapshot::same($wallet,$reconciled['balances'])
                    ||($rules['fee_asset']??null)!==$r['trial']['fee_asset']||D::cmp($rules['highest_fee'],$r['trial']['fee_ceiling'])>0) {
                    throw new RuntimeException('Trial wallet or maximum fee changed; review a new plan.');
                }
                self::funds($rules,$order,$wallet,$m['symbol'],$r['trial']['quote_cap']);
                if ($order['side']==='sell'&&D::cmp($accounting->sellCapacity($m,$order['price'],$rules,'0','0'),$order['quantity'])<0) {
                    throw new RuntimeException('Controlled SELL would exceed profitable M3 inventory.');
                }
                $accounting->assertCurrent($m);
                $accounting->invalidate($m);
                $ack=$exchange->submit($m,$order,function()use($m,$wallet,$exchange,$accounting,$check):void {
                    $check('submit');$accounting->assertCurrent($m);
                    if ($exchange->openOrders($m)!==[]||!BalanceSnapshot::same($exchange->balances($m),$wallet)) {
                        throw new RuntimeException('Wallet or orders changed just before submission.');
                    }
                    $accounting->assertCurrent($m);
                });
                $id=Normalize::id($ack['id']??null);
                $this->journal->mark($m,$slot,'submitting_main',[$id],$this->now());
                $r['trial']['order_id']=$id;$r['trial']['state']='accepted';$r=$this->store->save($r);
                $permit->accepted($id);
                $actual=$exchange->order($m,$id);$this->verifyOrder($m,$order,$id,$actual);
                if (in_array($actual['status'],['open','partially_filled'],true)) {
                    $exchange->cancel($m,$id);
                    $r['trial']['cancel_acknowledged']=true;$r=$this->store->save($r);
                }
                return $this->finish($m,$r,$exchange,$accounting,$ledgerProof);
            };
            try {
                return $accounting->withOwnership($m,$work);
            } catch (Throwable $error) {
                if ($attempted) {
                    $this->journal->mark($m,$slot,'uncertain',$id===null?[]:[$id],$this->now());
                }
                throw $error;
            }
        });
    }

    /** Read-only exchange recovery for a known ID; never retry submit or cancel. */
    public function observe(array $market,ExchangePort $exchange,AccountingPort $accounting,Closure $ledgerProof):array
    {
        $m=Journal::market($market);
        return $this->journal->locked($m,function()use($m,$exchange,$accounting,$ledgerProof):array {
            ($this->guard)();$r=$this->store->current($m,$this->settings);
            if (!in_array($r['trial']['state']??null,['accepted','cancelling'],true)
                ||!is_string($r['trial']['order_id']??null)) {
                throw new RuntimeException('No known submitted order to observe; unknown acknowledgements require independent review.');
            }
            $work=fn()=>$this->finish($m,$r,$exchange,$accounting,$ledgerProof);
            return $accounting->withOwnership($m,$work);
        });
    }

    private function finish(array $m,array $r,ExchangePort $exchange,AccountingPort $accounting,Closure $ledgerProof):array
    {
        ($this->guard)();$trial=$r['trial'];$id=$trial['order_id'];
        $actual=$exchange->order($m,$id);$this->verifyOrder($m,$trial['order'],$id,$actual);
        if (!is_int($actual['timestamp']??null)||$actual['timestamp']<$trial['submitted_at_ms']-60000
            ||$actual['timestamp']>$this->now()+60000
            ||in_array($id,array_column($r['controlled_evidence'],'order_id'),true)) {
            throw new RuntimeException('Order identity does not belong to this controlled-live attempt.');
        }
        if (!in_array($actual['status'],['filled','cancelled'],true)||$exchange->openOrders($m)!==[]) {
            throw new RuntimeException('Terminal order evidence is not yet available. Do not resubmit.');
        }
        $reconciled=$accounting->reconcile($m,[$id],$this->now());
        if (($reconciled['reconciled']??null)!==true||!BalanceSnapshot::same($exchange->balances($m),$reconciled['balances'])
            ||$exchange->openOrders($m)!==[]) { throw new RuntimeException('Terminal wallet reconciliation is incomplete.'); }
        $accounting->assertCurrent($m);($this->guard)();
        $ledgerEvidence=$ledgerProof($m,$id,$actual);
        if (!is_array($ledgerEvidence)||!is_string($ledgerEvidence['order_digest']??null)
            ||!preg_match('/^[a-f0-9]{64}$/D',$ledgerEvidence['order_digest'])) {
            throw new RuntimeException('M3 has no matching authoritative order and fill evidence.');
        }
        if ($this->store->current($m,$this->settings)['revision']!==$r['revision']) {
            throw new RuntimeException('Controlled-live qualification evidence changed.');
        }
        $e=['order_id'=>$id,'side'=>$trial['order']['side'],'reconciled'=>true,
            'filled'=>D::cmp(D::value($actual['filled']??null),'0')>0,
            'cancel_verified'=>$trial['cancel_acknowledged']&&$actual['status']==='cancelled',
            'terminal_status'=>$actual['status'],'verified_at_ms'=>$this->now(),
            'limit_price'=>$trial['order']['price'],'quantity'=>$trial['order']['quantity'],
            'filled_quantity'=>D::value($actual['filled']),'m3_order_evidence'=>$ledgerEvidence];
        $r['controlled_evidence'][]=$e;$r['trial']['state']='verified';
        $this->journal->mark($m,$trial['slot'],'complete',[],$this->now());
        return $this->store->save($r);
    }
}
