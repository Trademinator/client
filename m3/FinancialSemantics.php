<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
/** Client evidence semantics, distinct from the immutable profit-package identity. */
final class FinancialSemantics
{
    public const VERSION='client-accounting-2026-12-v2';
    public static function text(mixed $a,mixed $b):int{return strcmp((string)$a,(string)$b);}
    public static function event(array $a,array $b):int
    {
        $c=strcmp($a['at'],$b['at']);if($c){return $c;}
        $c=$a['priority']<=>$b['priority'];if($c){return $c;}
        $x=$a['sequence'];$y=$b['sequence'];
        for($i=0;$i<min(count($x),count($y));$i++){if($c=self::text($x[$i],$y[$i])){return $c;}}
        return (count($x)<=>count($y))?:strcmp($a['key'],$b['key']);
    }
}
