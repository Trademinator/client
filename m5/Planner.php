<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M4\Decimal as D;

/** Sizes a candidate within exchange, funding, risk and liquidity constraints. */
final class Planner
{
    public static function make(array $m,array $r,array $candidate,string $side,string $role,int $expires,
        array $free,AccountingPort $accounting,string $reservedBase='0'): ?array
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
        if ($side==='buy') {
            $risk=D::value($candidate['risk_factor']??null,true);
            $count=$candidate['quote_markets']??null;
            $liquidity=D::value($candidate['liquidity_cap']??null);
            if (D::cmp($risk,'1')>0 || !is_int($count) || $count<1) { throw new RuntimeException('Invalid BUY risk or quote-market count.'); }
            // The exchange minimum is part of sizing, not an after-the-fact increase.
            $maximum=D::min($maximum,$liquidity,D::div(D::mul(D::div($available,(string)$count),$risk),$unit));
        } else {
            $minimumProfit=D::value($candidate['minimum_profit']??null);
            $maximum=D::min($maximum,$accounting->sellCapacity($m,$price,$r,$minimumProfit,$reservedBase));
        }
        if (isset($r['maximum_amount'])) { $maximum=D::min($maximum,$r['maximum_amount']); }
        if (isset($r['maximum_cost'])) { $maximum=D::min($maximum,D::div($r['maximum_cost'],$price)); }
        $quantity=D::step($maximum,$r['amount_step']);
        if (D::cmp($quantity,$minimum)<0 || !Rules::valid($r,$side,$price,$quantity)) { return null; }
        // Round the funding requirement UP at the financial precision boundary.
        $reserve=bcmul($quantity,$unit,48);
        $rounded=bcadd($reserve,'0',24);
        if (bccomp($reserve,$rounded,48)>0) { $rounded=bcadd($rounded,'0.000000000000000000000001',24); }
        if (D::cmp($rounded,$available)>0) { return null; }
        return ['role'=>$role,'side'=>$side,'price'=>$price,'quantity'=>$quantity,
            'time_in_force'=>$side==='buy'&&($r['buy_gtd']??false)===true?'GTD':'GTC',
            'expires_at_ms'=>$expires,'reserve_currency'=>$currency,'reserve_amount'=>$rounded];
    }
}
