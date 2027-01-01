<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M4\Decimal as D;

final class TwoOrder
{
    /** Free already excludes exchange holds. Add only this pair's unpaid remainder to the reference. */
    public static function budget(string $free, string $held, int $markets, string $risk, ?string $share=null): array
    {
        if ($markets<1 || D::cmp(D::value($risk,true),'1')>0) {
            throw new \InvalidArgumentException('Invalid market count or risk.');
        }
        $reference=D::add(D::value($free),D::value($held));
        if ($share!==null) {
            $share=D::value($share);
            if (D::cmp($share,'1')>0) { throw new \InvalidArgumentException('Invalid adaptive market share.'); }
            // The 30% M6.1 per-pair exposure limit remains authoritative.
            $cap=D::min(D::mul(D::mul($reference,$share),$risk),D::mul($reference,'0.30'));
            // A downward rebalance does not cancel or reduce accepted orders.
            $cap=D::max($cap,$held);
            $remaining=D::max('0',D::sub($cap,$held));
            $ordinary=D::min($remaining,$free,D::mul(D::mul($free,$share),$risk),
                D::mul($free,'0.30'));
        } else {
            $cap=D::mul(D::div($reference,(string)$markets),$risk);
            $remaining=D::max('0',D::sub($cap,$held));
            $ordinary=D::min($remaining,$free,D::mul(D::div($free,(string)$markets),$risk));
        }
        return compact('reference','cap','remaining','ordinary');
    }

    public static function spend(array $budget,string $free,string $minimum,string $stepCost): string
    {
        // A rounding residue smaller than one tradable increment is not an allocation to top up.
        if (D::cmp($budget['remaining'],$stepCost)>=0 && D::cmp($budget['remaining'],$minimum)<0
            && D::cmp($free,$minimum)>=0) { return $minimum; }
        return $budget['ordinary'];
    }

    public static function nearCluster(string $price,array $clusters,string $tick,string $atr):bool
    {
        foreach ($clusters as $level) {
            if (self::relevant($price,$level,$tick,$atr)) { return true; }
        }
        return false;
    }

    public static function compatible(string $side,string $main,string $backup):bool
    {
        return $side==='buy'?D::cmp($backup,$main)<0:D::cmp($backup,$main)>0;
    }

    /** Never expand past hard liquidity, profitable lot, wallet or exchange limits. */
    public static function mainSize(string $side,string $normal,string $ceiling,string $allocation,
        string $available,string $minimum,string $step):array
    {
        $limit=D::step(D::min($allocation,$available,$ceiling),$step);
        $quantity=D::step(D::min($normal,$limit),$step);
        $rest=D::sub(D::step($allocation,$step),$quantity);
        $dust=D::cmp($rest,'0')>0 && D::cmp($rest,$minimum)<0;
        $absorb=$dust && D::cmp($quantity,$minimum)>=0 && D::cmp($limit,D::add($quantity,$rest))>=0
            && ($side==='sell' || D::cmp(D::sub($available,$quantity),$minimum)<0);
        return [$absorb?$limit:$quantity,$absorb];
    }

    public static function relevant(string $limit,string $target,string $tick,string $atr='0',string $coefficient='0.25'): bool
    {
        $distance=D::sub(D::max($limit,$target),D::min($limit,$target));
        return D::cmp($distance,D::max($tick,D::mul($atr,$coefficient)))<=0;
    }

    public static function nextMain(int $now,int $interval):int
    {
        return (intdiv($now,$interval)+1)*$interval;
    }

    public static function paperReview(array $state,string $symbol,int $now,int $next,array $context):int
    {
        $rows=$context['candles']??[];
        if (count($rows)<3 || !isset($context['local_atr'],$state['books'][$symbol])) { return $next; }
        [$a,$b,$c]=array_slice($rows,-3);
        $direction=D::cmp($b[4],$a[4]);
        if (!$direction || D::cmp($c[4],$b[4])!==$direction || $c[0]<=$a[0]) { return $next; }
        $speed=D::div(D::mul(D::sub($c[4],$a[4]),'1000'),(string)($c[0]-$a[0]));
        foreach ($state['orders'] as $order) {
            if ($order['symbol']!==$symbol || $order['role']!=='backup' || !in_array($order['status'],['open','pending'],true)) { continue; }
            $current=$state['books'][$symbol][$order['side']==='buy'?'asks':'bids'][0][0];
            return self::nextReview($now,$next,$current,$order['price'],$speed,$context['local_atr'],$context['winner']['reach']??'1');
        }
        return $next;
    }

    public static function nextReview(int $now,int $mainDue,string $current,string $limit,string $speed,string $atr,string $reach='1'): int
    {
        $gap=D::sub($limit,$current);
        if (D::cmp(D::mul($gap,$speed),'0')<=0) { return $mainDue; }
        $seconds=D::div($gap,$speed);
        $distance=D::max($gap,D::sub('0',$gap));
        $adjusted=D::mul($seconds,D::div($distance,D::add($distance,D::mul($atr,$reach))));
        return min($mainDue,$now+max(1000,(int)D::min('2592000000',D::mul($adjusted,'1000'))));
    }
}
