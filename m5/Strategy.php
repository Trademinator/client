<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M2\ServerApi;
use Trademinator\Client\M4\Decimal as D;

/**
 * Versioned, deterministic candidate prices and sizing evidence. No transport,
 * balances, order quantities or execution permission are created here.
 *
 * The raw price, signed two-close projection, three-volume persistence forecast
 * and same-side campaign gate come from the frozen m4-paper-v1 strategy. This
 * contract uses the approved M5 BUY-down/SELL-up price rule; it does not change
 * the frozen simulator's aggressive Main rounding or fill sequencing.
 */
final class Strategy
{
    public const VERSION='m5-strategy-v1';

    /**
     * Evidence is already scoped by StrategyProvider. The pure boundary still
     * validates every price, history interval and policy used in the decision.
     * Candles are the latest three CLOSED rows, never the currently open bar.
     * The scheduler horizon controls projection; signal expiry only limits how
     * long the resulting candidates may be submitted.
     */
    public static function candidates(array $market,array $signal,array $rules,array $evidence,array $context):array
    {
        Journal::market($market);
        $side=$signal['action']??null;
        if ($side==='hodl') { $side='hold'; }
        if (!in_array($side,['buy','sell','hold'],true)) { throw new RuntimeException('Invalid strategy signal.'); }
        if ($side==='hold') { return []; }
        if (($signal['eligible']??null)!==true) { throw new RuntimeException('Strategy requires an eligible Server signal.'); }

        $now=self::time($context['now_ms']??null);
        $slot=self::time($context['slot_ms']??null);
        $next=self::time($context['next_evaluation_ms']??null);
        $expires=self::time($context['expires_at_ms']??null);
        $signalExpires=self::time($signal['expires_at_ms']??null);
        $stale=$context['stale_ms']??null;
        if ($now===0 || $slot>$now || $next<=$now || $expires<=$now || $expires>$next
            || $expires>$signalExpires || !is_int($stale) || $stale<0 || $stale>86400000) {
            throw new RuntimeException('Invalid or expired strategy evaluation context.');
        }
        $period=$evidence['period_ms']??null;
        if (!is_int($period) || $period<1000 || $period>2592000000) {
            throw new RuntimeException('Invalid strategy candle period.');
        }
        $book=$evidence['book']??null;
        if (!is_array($book)) { throw new RuntimeException('Strategy requires an order book.'); }
        $observed=self::time($book['observed_at_ms']??null);
        if ($observed>$now || $now-$observed>$stale) { throw new RuntimeException('Strategy order book is stale or from the future.'); }
        $bids=self::levels($book['bids']??null,true);
        $asks=self::levels($book['asks']??null,false);
        if (D::cmp($bids[0][0],$asks[0][0])>=0) { throw new RuntimeException('Strategy order book is crossed or locked.'); }

        $candles=self::candles($evidence['candles']??null,$period,$now);
        $risk=$evidence['risk']??null;
        if (!is_array($risk)) { throw new RuntimeException('Strategy requires verified Server risk evidence.'); }
        $risk=ServerApi::validateRisk(['api_version'=>1,...$risk]);
        $riskFactor=D::value($risk['risk_factor'],true);
        $count=$evidence['quote_markets']??null;
        if (!is_int($count) || $count<1 || $count>10000) { throw new RuntimeException('Invalid strategy quote-market count.'); }
        $participation=D::value($evidence['volume_participation']??null,true);
        $minimumProfit=D::value($evidence['minimum_profit']??null);
        if (D::cmp($participation,'1')>=0 || D::cmp($minimumProfit,'1')>=0) {
            throw new RuntimeException('Invalid strategy participation or profit policy.');
        }
        $policy=$evidence['policy']??'two_order';
        if (!in_array($policy,['main_only','two_order'],true)) { throw new RuntimeException('Invalid strategy order policy.'); }
        if (!array_key_exists('campaign',$evidence)) { throw new RuntimeException('Strategy campaign evidence is missing.'); }
        $campaign=self::campaign($evidence['campaign']);
        $rules['tick_size']=D::value($rules['tick_size']??null,true);
        $raw=$side==='buy'?$asks[0][0]:$bids[0][0];
        $price=Rules::price($rules,$side,$raw);
        if (D::cmp($price,'0')<=0 || !self::improvesCampaign($campaign,$side,$price)) { return []; }

        $volume=D::add(D::add($candles[0][5],$candles[1][5]),$candles[2][5]);
        $sizing=$side==='buy'
            ? ['risk_factor'=>$riskFactor,'quote_markets'=>$count,'liquidity_cap'=>D::mul($volume,$participation)]
            : ['minimum_profit'=>$minimumProfit];
        if ($side==='buy' && array_key_exists('allocation_share',$evidence)) {
            $sizing['allocation_share']=D::value($evidence['allocation_share']);
            if (D::cmp($sizing['allocation_share'],'1')>0) {
                throw new RuntimeException('Invalid adaptive allocation share.');
            }
        }
        $result=['main'=>['price'=>$price]+$sizing];
        if ($policy==='main_only') { return $result; }

        $speed=D::div(D::sub($candles[2][4],$candles[1][4]),D::div((string)$period,'1000'));
        $projected=D::add($raw,D::mul($speed,D::div((string)($next-$now),'1000')));
        if (D::cmp($projected,'0')<=0) { return $result; }
        $backup=Rules::price($rules,$side,$projected);
        if (D::cmp($backup,'0')>0 && ($side==='buy'?D::cmp($backup,$price)<0:D::cmp($backup,$price)>0)) {
            $result['backup']=['price'=>$backup]+$sizing;
        }
        return $result;
    }

    private static function time(mixed $value):int
    {
        if (!is_int($value) || $value<0) { throw new RuntimeException('Strategy timestamps must be nonnegative integer milliseconds.'); }
        return $value;
    }

    private static function levels(mixed $rows,bool $descending):array
    {
        if (!is_array($rows) || !array_is_list($rows) || $rows===[] || count($rows)>1000) {
            throw new RuntimeException('Strategy requires a bounded nonempty order-book side.');
        }
        $result=[];$last=null;
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row)<2) { throw new RuntimeException('Invalid strategy order-book level.'); }
            $price=D::value($row[0],true);$quantity=D::value($row[1],true);
            if ($last!==null && ($descending?D::cmp($price,$last)>=0:D::cmp($price,$last)<=0)) {
                throw new RuntimeException('Strategy order-book levels are duplicated or unordered.');
            }
            $result[]=[$price,$quantity];$last=$price;
        }
        return $result;
    }

    private static function candles(mixed $rows,int $period,int $now):array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows)!==3) {
            throw new RuntimeException('Strategy requires exactly three closed candles.');
        }
        $result=[];$last=null;
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row)!==6) { throw new RuntimeException('Invalid strategy candle.'); }
            $at=self::time($row[0]);
            if ($at>$now-$period || ($last!==null && $at-$last!==$period)) {
                throw new RuntimeException('Strategy candles are open, unordered or incomplete.');
            }
            for ($i=1;$i<6;$i++) { $row[$i]=D::value($row[$i],$i<5); }
            if (D::cmp($row[3],D::min($row[1],$row[4]))>0 || D::cmp($row[2],D::max($row[1],$row[4]))<0) {
                throw new RuntimeException('Invalid strategy candle OHLC bounds.');
            }
            $result[]=$row;$last=$at;
        }
        if ($now-($last+$period)>=$period) { throw new RuntimeException('Strategy closed-candle evidence is stale.'); }
        return $result;
    }

    private static function campaign(mixed $campaign):?array
    {
        if ($campaign===null) { return null; }
        if (!is_array($campaign) || !in_array($campaign['side']??null,['buy','sell'],true)) {
            throw new RuntimeException('Invalid strategy campaign evidence.');
        }
        return ['side'=>$campaign['side'],'quantity'=>D::value($campaign['quantity']??null,true),
            'value'=>D::value($campaign['value']??null,true)];
    }

    private static function improvesCampaign(?array $campaign,string $side,string $price):bool
    {
        if ($campaign===null || $campaign['side']!==$side) { return true; }
        // Compare to the exact weighted average without truncating a division.
        $comparison=bccomp(bcmul($price,$campaign['quantity'],48),$campaign['value'],48);
        return $side==='buy'?$comparison<0:$comparison>0;
    }
}
