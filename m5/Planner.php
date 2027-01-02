<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Profit;
use Trademinator\Client\M4\Decimal as D;

/** Sizes a candidate within exchange, funding, risk and liquidity constraints. */
final class Planner
{
    public static function make(array $m,array $r,array $candidate,string $side,string $role,int $expires,
        array $free,AccountingPort $accounting,string $reservedBase='0',?string $pairRemaining=null,string $heldQuote='0'): ?array
    {
        if (!in_array($side,['buy','sell'],true) || !in_array($role,['main','backup'],true)) {
            throw new RuntimeException('Invalid order side or role.');
        }
        $price=Rules::price($r,$side,D::value($candidate['price']??null,true));
        if (D::cmp($price,'0')<=0) { return null; }
        [$base,$quote]=explode('/',$m['symbol']);
        $currency=$side==='buy'?$quote:$base;$unit=Rules::reserveUnit($r,$side,$price);
        $available=D::value($free[$currency]??'0');
        $maximum=D::div($available,$unit);
        $minimum=Rules::minimum($r,$price,$side);
        $profitCapacity=null;
        if ($side==='buy') {
            $risk=D::value($candidate['risk_factor']??null,true);
            $count=$candidate['quote_markets']??null;
            $liquidity=D::value($candidate['liquidity_cap']??null);
            if (D::cmp($risk,'1')>0 || !is_int($count) || $count<1) { throw new RuntimeException('Invalid BUY risk or quote-market count.'); }
            // The exchange minimum is part of sizing, not an after-the-fact increase.
            $budget=TwoOrder::budget($available,$heldQuote,$count,$risk,$candidate['allocation_share']??null);
            if ($role==='backup') {
                if ($pairRemaining===null) { return null; }
                $budget['remaining']=$pairRemaining;
                $budget['ordinary']=D::min($pairRemaining,$budget['ordinary']);
                $spend=TwoOrder::spend($budget,$available,D::mul($minimum,$unit),D::mul($unit,$r['amount_step']));
            } else { $spend=$budget['ordinary']; }
            $maximum=D::min($maximum,$liquidity,D::div($spend,$unit));
        } else {
            $minimumProfit=D::value($candidate['minimum_profit']??null);
            if ($accounting instanceof ProfitAccountingPort) {
                $profitCapacity=$accounting->sellDecision($m,$price,$r,$minimumProfit,$reservedBase);
                $capacity=$profitCapacity['sell_quantity'];
            } else { $capacity=$accounting->sellCapacity($m,$price,$r,$minimumProfit,$reservedBase); }
            $maximum=D::min($maximum,$capacity);
        }
        if (isset($r['maximum_amount'])) { $maximum=D::min($maximum,$r['maximum_amount']); }
        if (isset($r['maximum_cost'])) { $maximum=D::min($maximum,D::div($r['maximum_cost'],$price)); }
        $dedusted=false;
        if ($role==='main') {
            $allocation=$side==='buy'?D::div($budget['remaining'],$unit):$capacity;
            [$quantity,$dedusted]=TwoOrder::mainSize($side,$candidate['target_quantity']??$maximum,$maximum,
                $allocation,D::div($available,$unit),$minimum,$r['amount_step']);
        } else { $quantity=D::step($maximum,$r['amount_step']); }
        if (D::cmp($quantity,$minimum)<0 || !Rules::valid($r,$side,$price,$quantity)) { return null; }
        $profitReservation=null;
        if ($side==='sell') {
            $profitReservation=Profit::calculator()->reservation(['sold_base'=>$quantity,'fee_rate'=>Rules::sizingFee($r,$price),
                'fee_mode'=>$r['fee_asset']==='either'?'either':Rules::feeAsset($r,'sell')]);
            $rounded=$profitReservation['base_debit'];
        } else {
            // BUY budgeting remains the caller's policy. SELL reservation is shared.
            $reserve=bcmul($quantity,$unit,48);
            $rounded=bcadd($reserve,'0',24);
            if (bccomp($reserve,$rounded,48)>0) { $rounded=bcadd($rounded,'0.000000000000000000000001',24); }
        }
        if (D::cmp($rounded,$available)>0 || ($side==='buy' && D::cmp($rounded,$spend)>0)) { return null; }
        return ($dedusted?['dedusted'=>true]:[])+['role'=>$role,'side'=>$side,'price'=>$price,'quantity'=>$quantity,
            'time_in_force'=>$side==='buy'&&($r['buy_gtd']??false)===true?'GTD':'GTC',
            'expires_at_ms'=>$expires,'reserve_currency'=>$currency,'reserve_amount'=>$rounded,
            'profit'=>Profit::identity(),'profit_capacity'=>$profitCapacity,'profit_reservation'=>$profitReservation];
    }
}
