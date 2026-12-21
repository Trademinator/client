<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/m6/SaleDisplay.php';
use Trademinator\Client\M6\SaleDisplay as S;
function same(mixed $actual,mixed $expected,string $message):void {
    if ($actual!==$expected) throw new RuntimeException($message.': '.json_encode([$actual,$expected]));
    echo 'PASS '.$message.PHP_EOL;
}
$quote=S::metadata(['precision'=>['price'=>0.01,'quote'=>0.00000001]],[],\ccxt\TICK_SIZE);
same(S::format('0.50899518596396396396396',$quote),'0.50899519','Quote precision independent of price tick');
same(S::format('-0.00000123456',$quote),'-0.00000123','Small negative profit');
same(S::format('12345678901234567890.123456789',$quote),'12345678901234567890.12345679','No binary-float loss in profit value');
same(S::format('1.999999999',$quote),'2','Rounding carry');
same(S::format('1.23456789',S::metadata([],['precision'=>4],\ccxt\DECIMAL_PLACES)),'1.2346','Currency metadata fallback');
same(S::format('1.6',S::metadata(['precision'=>['quote'=>0]],[],\ccxt\DECIMAL_PLACES)),'2','Zero decimal places supported');
same(S::format('123.456',S::metadata(['precision'=>['quote'=>4]],[],\ccxt\SIGNIFICANT_DIGITS)),'123.5','Significant-digit exchange mode');
same(S::metadata(['precision'=>['price'=>0.01]],[],\ccxt\TICK_SIZE),null,'Never substitute price precision');
same(S::format('0.123456789',null),null,'Missing metadata preserves exact frontend fallback');
same(S::metadata(['precision'=>['quote'=>-1]],[],\ccxt\TICK_SIZE),null,'Invalid precision rejected');

same(S::format('12345.6',S::metadata(['precision'=>['quote'=>3]],[],\ccxt\SIGNIFICANT_DIGITS)),'12300','Significant digits round integer positions');
same(S::format('0.00123456',S::metadata(['precision'=>['quote'=>3]],[],\ccxt\SIGNIFICANT_DIGITS)),'0.00123','Significant digits preserve leading fractional zeroes');
