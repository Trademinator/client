<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use InvalidArgumentException;
use Trademinator\Client\M4\Decimal as D;

/**
 * M6.4 capital targets for one account, mode and quote currency.
 * Pure math: no order placement, cancellations, simulated fills or wallet mutation.
 * Units remain the shared quote currency. Only verified SELL profit/basis count.
 */
final class AdaptiveCapital
{
    public const MAX_SHARE='0.30';

    /**
     * $markets keyed by symbol, each with verified profit, acquisition cost,
     * fresh minimum buy reservation and already held quote funds.
     * Null minimum means CCXT and Server did not establish a tradable minimum.
     */
    public static function plan(string $capital,array $markets):array
    {
        $capital=D::value($capital);
        if (D::cmp($capital,'0')<0 || count($markets)>1000) { throw new InvalidArgumentException('Invalid allocation capital or market count.'); }
        $cap=D::mul($capital,self::MAX_SHARE);$rows=[];$heldTotal='0';
        foreach ($markets as $symbol=>$row) {
            if (!is_string($symbol) || !preg_match('~^[A-Z0-9._:-]+/[A-Z0-9._:-]+$~D',$symbol) || !is_array($row)) {
                throw new InvalidArgumentException('Invalid allocation market.');
            }
            $held=D::value($row['held']??'0');
            $rawProfit=$row['profit']??'0';
            if (!is_string($rawProfit) && !is_int($rawProfit)) {
                throw new InvalidArgumentException('Profit must be an exact decimal.');
            }
            $rawProfit=(string)$rawProfit;
            $profit=str_starts_with($rawProfit,'-')
                ?D::sub('0',D::value(substr($rawProfit,1)))
                :D::value($rawProfit);
            $cost=D::value($row['cost']??'0');
            if (D::cmp($held,'0')<0 || D::cmp($cost,'0')<0) { throw new InvalidArgumentException('Invalid allocation evidence.'); }
            $minimum=isset($row['minimum'])?D::value($row['minimum'],true):null;
            $rate=D::cmp($cost,'0')>0?D::div($profit,$cost):'0';
            $rows[$symbol]=['profit'=>$profit,'cost'=>$cost,'return'=>$rate,'minimum'=>$minimum,
                'held'=>$held,'target'=>$held,'status'=>'awaiting_sufficient_allocation'];
            $heldTotal=D::add($heldTotal,$held);
        }
        if (D::cmp($heldTotal,$capital)>0) { throw new InvalidArgumentException('Capital excludes existing reservations.'); }
        $remaining=D::sub($capital,$heldTotal);
        // Higher realized percent return wins scarce minimum-trade funding first.
        $order=array_keys($rows);
        usort($order,static fn(string $a,string $b):int=>D::cmp($rows[$b]['return'],$rows[$a]['return']) ?: strcmp($a,$b));
        foreach ($order as $symbol) {
            $row=&$rows[$symbol];
            if ($row['minimum']===null) { $row['status']='missing_minimum_trade';unset($row);continue; }
            $needed=D::max('0',D::sub($row['minimum'],$row['held']));
            if (D::cmp($row['minimum'],$cap)>0 && D::cmp($row['held'],$row['minimum'])<0) {
                $row['status']='awaiting_sufficient_allocation';unset($row);continue;
            }
            if (D::cmp($remaining,$needed)<0) { $row['status']='awaiting_sufficient_allocation';unset($row);continue; }
            $row['target']=D::add($row['target'],$needed);
            $remaining=D::sub($remaining,$needed);
            $row['status']='funded';
            unset($row);
        }
        // Negative-profit markets keep their one minimum trade, not an
        // automatic share of surplus quote capital.
        $weights=[];$sum='0';
        foreach ($order as $symbol) {
            $row=$rows[$symbol];
            if ($row['status']!=='funded' || D::cmp($row['return'],'0')<0) { continue; }
            $weight=D::add('1',$row['return']);
            $weights[$symbol]=$weight;$sum=D::add($sum,$weight);
        }
        if ($weights && D::cmp($sum,'0')>0 && D::cmp($remaining,'0')>0) {
            $distributed='0';$last=array_key_last($weights);
            foreach ($weights as $symbol=>$weight) {
                $addition=$symbol===$last?D::sub($remaining,$distributed)
                    :D::mul($remaining,D::div($weight,$sum));
                $rows[$symbol]['target']=D::add($rows[$symbol]['target'],$addition);
                $distributed=D::add($distributed,$addition);
            }
            $remaining=D::max('0',D::sub($remaining,$distributed));
        }
        foreach ($rows as &$row) {
            $row['share']=D::cmp($capital,'0')>0?D::div($row['target'],$capital):'0';
            $row['available']=D::max('0',D::sub($row['target'],$row['held']));
        }
        unset($row);
        ksort($rows,SORT_STRING);
        return ['capital'=>$capital,'unallocated'=>$remaining,'markets'=>$rows,
            'maximum_trade_share'=>self::MAX_SHARE];
    }
}
