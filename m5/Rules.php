<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\Decimal as D;

/** Trading arithmetic uses exact decimal strings; CCXT conversions are boundary-only. */
final class Rules
{
    public static function from(array $market,int $mode,array $fees): array
    {
        if (($market['spot']??false)!==true || ($market['active']??null)!==true) {
            throw new RuntimeException('An explicitly active spot market is required.');
        }
        $step=static function(mixed $v)use($mode):string {
            if ($mode===\ccxt\TICK_SIZE) { return D::value(Numbers::decimal($v),true); }
            if ($mode===\ccxt\DECIMAL_PLACES && is_int($v) && $v>=0 && $v<=24) {
                return $v===0?'1':'0.'.str_repeat('0',$v-1).'1';
            }
            throw new RuntimeException('Unsupported or missing CCXT precision.');
        };
        $r=['tick_size'=>$step($market['precision']['price']??null),
            'amount_step'=>$step($market['precision']['amount']??null)];
        // An explicit zero is valid; absent minimum evidence is not zero.
        foreach (['minimum_amount'=>['amount','min'],'minimum_cost'=>['cost','min'],
            'maximum_amount'=>['amount','max'],'maximum_cost'=>['cost','max'],
            'minimum_price'=>['price','min'],'maximum_price'=>['price','max']] as $field=>[$kind,$bound]) {
            $v=$market['limits'][$kind][$bound]??null;
            if ($v===null) {
                if (in_array($field,['minimum_amount','minimum_cost'],true)) {
                    throw new RuntimeException('Missing CCXT minimum: '.$field);
                }
                continue;
            }
            $r[$field]=Numbers::decimal($v);
        }
        $r['minimum_amount']=D::max($r['amount_step'],$r['minimum_amount']);
        return $r+self::feeRules($market,$fees);
    }

    public static function rate(mixed $value): string
    {
        // Negative rebates never reduce the conservative fee bound.
        if ((is_int($value)||is_float($value)||is_string($value)) && preg_match('/^-\d+(?:\.\d+)?$/D',(string)$value)) { $value='0'; }
        $rate=Numbers::decimal($value);
        if (D::cmp($rate,'1')>=0) { throw new RuntimeException('Invalid fee rate.'); }
        return $rate;
    }

    public static function feeRules(array $market,array $fees):array
    {
        $rates=[];
        foreach (['maker','taker'] as $field) {
            if (!isset($fees[$field])) { throw new RuntimeException('Missing applicable trading fee bound.'); }
            $rates[]=self::rate($fees[$field]);
        }
        $asset=$fees['feeSide']??$market['feeSide']??null;
        if (($fees['percentage']??$market['percentage']??null)!==true
            || !in_array($asset,['base','quote','get','give'],true)) {
            throw new RuntimeException('Fee denomination or percentage fee bound is not established.');
        }
        return ['highest_fee'=>D::max(...$rates),'fee_asset'=>$asset];
    }

    public static function feeAsset(array $r,string $side): string
    {
        return match($r['fee_asset']) {
            'get'=>$side==='buy'?'base':'quote',
            'give'=>$side==='buy'?'quote':'base',
            'base','quote'=>$r['fee_asset'],
            default=>throw new RuntimeException('Unsupported fee asset.'),
        };
    }
    public static function price(array $r,string $side,string $raw): string
    {
        return D::step(D::value($raw,true),$r['tick_size'],$side==='sell');
    }
    public static function reserveUnit(array $r,string $side,string $price): string
    {
        $fee=self::feeAsset($r,$side);
        if ($side==='sell') { return $fee==='base'?D::add('1',$r['highest_fee']):'1'; }
        $exact=bcmul($price,$fee==='quote'?D::add('1',$r['highest_fee']):'1',48);
        $rounded=bcadd($exact,'0',24);
        return bccomp($exact,$rounded,48)>0?bcadd($rounded,'0.000000000000000000000001',24):$rounded;
    }
    public static function minimum(array $r,string $price): string
    {
        // Compute with 48 places, then verify actual notional to avoid division truncation.
        $minimum=D::step(D::max($r['minimum_amount'],D::div($r['minimum_cost'],$price)),$r['amount_step'],true);
        if (bccomp(bcmul($minimum,$price,48),$r['minimum_cost'],48)<0) { $minimum=D::add($minimum,$r['amount_step']); }
        return $minimum;
    }
    public static function valid(array $r,string $side,string $price,string $quantity): bool
    {
        if (D::cmp($price,'0')<=0 || D::cmp($quantity,'0')<=0
            || D::cmp($price,D::step($price,$r['tick_size']))!==0
            || D::cmp($quantity,D::step($quantity,$r['amount_step']))!==0
            || D::cmp($quantity,self::minimum($r,$price))<0) { return false; }
        foreach (['maximum_amount'=>$quantity,'maximum_cost'=>bcmul($price,$quantity,48),'maximum_price'=>$price,'minimum_price'=>$price] as $k=>$value) {
            if (isset($r[$k]) && ($k==='minimum_price'?bccomp($value,$r[$k],48)<0:bccomp($value,$r[$k],48)>0)) { return false; }
        }
        return in_array($side,['buy','sell'],true);
    }
}
