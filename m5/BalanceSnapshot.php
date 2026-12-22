<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;
use RuntimeException;
use Trademinator\Client\M3\{Normalize,Numbers};
/** Compare economic wallet state without relaxing completeness or reservation checks. */
final class BalanceSnapshot
{
    public static function same(array $a,array $b):bool
    {
        $a=self::canonical($a);$b=self::canonical($b);
        if(array_keys($a)!==array_keys($b)){return false;}
        foreach($a as $currency=>$balance){foreach(['total','free','used'] as $field){
            if(bccomp($balance[$field],$b[$currency][$field],24)!==0){return false;}
        }}return true;
    }
    public static function canonical(array $wallet):array
    {
        foreach($wallet as $currency=>&$balance){
            Normalize::currency($currency);
            if(!is_array($balance)){throw new RuntimeException('Incomplete wallet snapshot.');}
            foreach(['total','free','used'] as $field){
                if(!array_key_exists($field,$balance)){throw new RuntimeException('Incomplete wallet snapshot: '.$currency.'.'.$field);}
                $balance[$field]=Numbers::decimal($balance[$field]);
            }
            if(bccomp(bcadd($balance['free'],$balance['used'],24),$balance['total'],24)!==0){throw new RuntimeException('Wallet free + used differs from total.');}
            $balance=['total'=>$balance['total'],'free'=>$balance['free'],'used'=>$balance['used']];
        }unset($balance);ksort($wallet);return $wallet;
    }
}
