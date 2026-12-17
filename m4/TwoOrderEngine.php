<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M5\{BackupSession,TwoOrder};
use Trademinator\Client\M4\Decimal as D;

final class TwoOrderEngine extends Engine
{
    public const VERSION='m6.1a-paper-v1';

    public function __construct(array $config,?array $state=null,private readonly ?BackupSession $session=null)
    {
        parent::__construct($config,$state);
    }

    protected function evaluate(string $symbol,array $e,int $t):void
    {
        $action=strtolower($e['action']??'hold');if($action==='hodl') { $action='hold'; }
        if(!in_array($action,['buy','sell','hold','abstain'],true)) { throw new RuntimeException('Invalid intelligence action.'); }
        $expires=$e['expires_at_ms']??($t+$this->config['markets'][$symbol]['evaluation_ms']);
        if(!is_int($expires) || $expires<=$t) { throw new RuntimeException('Expired intelligence.'); }
        if (($e['intelligence']['signal']['evidence_status']??null)==='abstaining') { $action='abstain'; }
        unset($this->state['pending'][$symbol]);
        $retain=[];
        $m=$this->config['markets'][$symbol];
        $book=$this->state['books'][$symbol]??[];
        foreach($this->state['orders'] as $id=>$o) {
            if($o['symbol']!==$symbol || !self::open($o) || $o['status']==='cancelling') { continue; }
            $valid=$action==='hold' || $action===$o['side'];
            if ($valid && $this->fresh($symbol,$t)) {
                $target=$book[$o['side']==='buy'?'asks':'bids'][0][0];
                if ($o['role']==='backup') {
                    $target=$e['backup_target']??$o['price'];
                    $valid=($e['liquidity_relevant']??true) && ($action==='hold' || isset($retain['main'])
                        || ($this->state['orders'][$o['parent']]['status']??null)==='filled');
                }
                $valid=$valid && TwoOrder::relevant($o['price'],$target,$m['tick_size'],$e['client_atr']??'0');
            }
            if ($valid) {
                $retain[$o['role']]=$id;
                if ($action!=='hold') { $this->state['orders'][$id]['evaluation_at_ms']=$expires; }
            } else {
                $this->state['orders'][$id]['status']='cancelling';
                $this->state['orders'][$id]['cancel_at_ms']=$t+$this->config['cancellation_delay_ms'];
            }
        }
        // Only an evaluation can add the missing Backup to an acknowledged Main.
        // Wait for all prior cancellations before using released funds.
        if (isset($retain['main']) && !isset($retain['backup']) && $action!=='hold'
            && $this->config['policy']==='two_order' && $this->fresh($symbol,$t)
            && ($e['intelligence']['signal']['backup_context']['supported']??false)
            && $this->state['orders'][$retain['main']]['status']==='open') {
            $active=array_filter($this->state['orders'],fn($o)=>$o['symbol']===$symbol && self::open($o));
            if (count($active)===1) {
                $this->plan($symbol,[...$e,'action'=>$action,'expires_at_ms'=>$expires],$t,$retain['main']);
                return;
            }
        }
        if (!$retain && in_array($action,['buy','sell'],true)) {
            $this->state['pending'][$symbol]=[...$e,'action'=>$action,'expires_at_ms'=>$expires];
        } else {
            $this->state['decisions'][]=['symbol'=>$symbol,'time_ms'=>$t,'action'=>$action,
                'reason'=>$retain?'retained':$action,'orders'=>array_values($retain),'intelligence'=>$e['intelligence']??null];
        }
    }

    protected function plan(string $s,array $e,int $t,?string $existing=null): void
    {
        $side=$e['action'];$m=$this->config['markets'][$s];
        $decision=['symbol'=>$s,'time_ms'=>$t,'action'=>$side,'reason'=>'hold','orders'=>[],'intelligence'=>$e['intelligence']??null];
        if($side==='hold') { $this->state['decisions'][]=$decision;return; }
        $book=$this->state['books'][$s];$p=$side==='buy'?$book['asks'][0][0]:$book['bids'][0][0];
        $p=D::step($p,$m['tick_size'],$side==='sell');
        if (D::cmp($p,'0')<=0) { $decision['reason']='invalid_price';$this->state['decisions'][]=$decision;return; }
        if ($existing!==null) { $p=$this->state['orders'][$existing]['price']; }
        $main=$existing??$this->submit($s,$side,$p,'main',null,$e,$t);
        if($main===null) { $decision['reason']='funding_profit_or_minimum_gate';$this->state['decisions'][]=$decision;return; }
        $decision['orders'][]=$main;$decision['reason']=$existing?'retained':'submitted';
        if($this->config['policy']==='two_order') {
            $session=$this->session??new BackupSession();
            $signal=$e['intelligence']['signal']??[];
            $eligible=function(string $price)use($s,$side,$main,$e,$t):bool {
                $trial=clone $this;
                return $trial->submit($s,$side,$price,'backup',$main,$e,$t)!==null;
            };
            $price=$session->choose($signal,$side,$p,$m['tick_size'],$book[$side==='buy'?'bids':'asks'],
                $t,min($e['expires_at_ms'],$e['next_evaluation_ms']??PHP_INT_MAX),$eligible);
            $decision['backup']=$session->trace;
            unset($decision['intelligence']['signal']['backup_answers'],$decision['intelligence']['signal']['backup_context']['candles']);
            if ($price!==null) {
                $backup=$this->submit($s,$side,$price,'backup',$main,$e,$t);
                if ($backup!==null) {
                    $decision['orders'][]=$backup;
                    $this->state['orders'][$backup]['accept_at_ms']=max($t,$this->state['orders'][$main]['accept_at_ms'])+$this->config['submission_delay_ms'];
                }
            }
        }
        $this->state['decisions'][]=$decision;
    }
    protected function submit(string $s,string $side,string $price,string $role,?string $parent,array $e,int $t): ?string
    {
        $m=$this->config['markets'][$s];[$base,$quote]=explode('/',$s);$fee=$m['taker_fee'];$feeAsset=self::feeAsset($m['fee_asset'],$side);
        if(isset($m['minimum_price']) && D::cmp($price,$m['minimum_price'])<0 || isset($m['maximum_price']) && D::cmp($price,$m['maximum_price'])>0) { return null; }
        $campaign=$this->state['campaigns'][$s]??null;
        if($parent!==null) { $campaign=['side'=>$side,'quantity'=>$this->state['orders'][$parent]['quantity'],'value'=>D::mul($this->state['orders'][$parent]['quantity'],$this->state['orders'][$parent]['price'])]; }
        if($campaign && $campaign['side']===$side && D::cmp($campaign['quantity'],'0')>0) {
            $average=D::div($campaign['value'],$campaign['quantity']);
            if(($side==='buy' && D::cmp($price,$average)>=0) || ($side==='sell' && D::cmp($price,$average)<=0)) { return null; }
        }
        $reserveUnit=$side==='buy'?D::mul($price,$feeAsset==='quote'?D::add('1',$fee):'1'):($feeAsset==='base'?D::add('1',$fee):'1');
        $currency=$side==='buy'?$quote:$base;$capacity=D::div($this->free($currency),$reserveUnit);$alloc=[];
        if($side==='buy') {
            $markets=count(array_filter(array_keys($this->config['markets']),fn($symbol)=>explode('/',$symbol)[1]===$quote));
            $free=$this->free($quote);
            $held='0';
            foreach ($this->state['orders'] as $open) {
                if ($open['symbol']===$s && $open['side']==='buy' && self::open($open)) {
                    $held=D::add($held,D::mul($open['remaining'],$open['reserve_unit']));
                }
            }
            $budget=TwoOrder::budget($free,$held,$markets,$m['risk_factor']);
            $minimum=D::step(D::max($m['minimum_amount'],D::div($m['minimum_cost'],$price)),$m['amount_step'],true);
            $spend=$role==='main'?$budget['ordinary']:TwoOrder::spend($budget,$free,D::mul($minimum,$reserveUnit),D::mul($m['amount_step'],$reserveUnit));
            $risk=D::div($spend,$reserveUnit);
            $rows=$this->state['candles'][$s]??[];
            if(isset($e['q3bar'])) { $q3=D::value($e['q3bar']); }
            elseif(count($rows)===3) {
                $q3='0';foreach($rows as $row) { $q3=D::add($q3,$row[5]); }$q3=D::mul($q3,$m['volume_participation']);
                $this->state['assumptions']['q3bar']='Persistence forecast: next three bars repeat the latest three volumes, multiplied by configured participation.';
            } else { return null; }
            $quantity=D::min($q3,$risk,$capacity);
        } else {
            $lots=[];$scope=$this->config['account'];
            foreach(array_reverse($this->state['lots'],true) as $i=>$lot) {
                if($lot['symbol']!==$s) { continue; }
                $available=$lot['remaining'];
                foreach($this->state['orders'] as $o) {
                    if(self::open($o)) { $available=D::sub($available,$o['allocations'][$i]??'0'); }
                }
                if (D::cmp($available,'0')<=0) { continue; }
                $alloc[$i]=$available;
                $cost=D::mul($available,$lot['unit_cost']);
                $lots[]=['lot_id'=>$lot['id'],'scope_id'=>$scope,'base_currency'=>$base,'quote_currency'=>$quote,
                    'acquired_at'=>\Trademinator\Client\M3\Numbers::iso($i+1),
                    'lifo_key'=>sprintf('%020d',$i),'basis_id'=>$lot['id'],'acquisition_quantity'=>$available,
                    'acquisition_cost'=>$cost,'remaining_quantity'=>$available,'remaining_cost'=>$cost];
            }
            $profit=\Trademinator\Client\M3\Profit::calculator()->capacity([
                'scope_id'=>$scope,'base_currency'=>$base,'quote_currency'=>$quote,'lots'=>$lots,'price'=>$price,
                'fee_rate'=>$fee,'fee_mode'=>$feeAsset,'minimum_profit'=>$m['minimum_profit'],'reserved_base'=>'0','competing_spend'=>false]);
            $quantity=D::min($profit['sell_quantity'],$capacity);
        }
        if(isset($m['maximum_amount'])) { $quantity=D::min($quantity,$m['maximum_amount']); }
        if(isset($m['maximum_cost'])) { $quantity=D::min($quantity,D::div($m['maximum_cost'],$price)); }
        $minimum=D::step(D::max($m['minimum_amount'],D::div($m['minimum_cost'],$price)),$m['amount_step'],true);
        // Exchange minimum is allowed only while all capacity/risk/liquidity gates still hold.
        $quantity=D::step($quantity,$m['amount_step']);
        if(D::cmp($quantity,$minimum)<0) { return null; }
        if($side==='sell') {
            $needed=D::mul($quantity,$reserveUnit);
            foreach($alloc as $i=>$available) { $take=D::min($available,$needed);$alloc[$i]=$take;$needed=D::sub($needed,$take); }
        }
        $id='order-'.(count($this->state['orders'])+1);
        $this->state['orders'][$id]=['id'=>$id,'symbol'=>$s,'side'=>$side,'role'=>$role,'parent'=>$parent,'price'=>$price,'quantity'=>$quantity,'remaining'=>$quantity,
            'evaluation_at_ms'=>$e['expires_at_ms'],'filled'=>'0','status'=>'pending','created_at_ms'=>$t,'accept_at_ms'=>$t+$this->config['submission_delay_ms'],'cancel_at_ms'=>null,'closed_at_ms'=>null,
            'allocation'=>$budget??null,'reserve_currency'=>$currency,'reserve_unit'=>$reserveUnit,'allocations'=>$alloc,'queue'=>null,'rested'=>false];
        return $id;
    }
}
