<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
/** Signed fees only. Trade quantities, prices and balances retain their existing contracts. */
final class Fees
{
    public static function decimal(mixed $value):string
    {
        if(is_int($value)){$value=(string)$value;}
        if(is_float($value)){$value=json_encode($value,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);}
        $negative=is_string($value)&&str_starts_with($value,'-');
        $n=Numbers::decimal($negative?substr($value,1):$value);return $negative && $n!=='0'?'-'.$n:$n;
    }
    public static function add(string $a,string $b):string{return self::decimal(bcadd($a,$b,24));}
    public static function cost(array $fees,string $currency):string
    {
        $n='0';foreach($fees as $fee){if($fee['currency']===$currency){$n=self::add($n,$fee['cost']);}}return $n;
    }
    public static function charge(string $n):string{return bccomp($n,'0',24)>0?$n:'0';}
    public static function credit(string $n):string{return bccomp($n,'0',24)<0?substr($n,1):'0';}
    public static function net(string $gross,string $fee):string
    {
        $value=bcsub($gross,$fee,24);
        if(bccomp($value,'0',24)<0){throw new \RuntimeException('Fee/rebate exceeds the evidenced economic amount; review required.');}
        return Numbers::decimal($value);
    }
    public static function acquisition(string $base,string $quote,string $baseFee,string $quoteFee,?string $other):array
    {
        return ['gross_base'=>Numbers::add($base,self::credit($baseFee)),
            'gross_quote_cost'=>self::net($quote,self::credit($quoteFee)),
            'base_fee'=>self::charge($baseFee),'quote_fee'=>self::charge($quoteFee),'other_fee_quote_cost'=>$other];
    }
}
