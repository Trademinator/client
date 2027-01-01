<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M5\AdaptiveCapital as A;
use Trademinator\Client\M4\Decimal as D;
function checkA(bool $value,string $label):void{if(!$value){throw new RuntimeException('FAIL '.$label);}echo 'PASS '.$label.PHP_EOL;}
$base=['ATOM/USD'=>['profit'=>'20','cost'=>'100','minimum'=>'10'],
    'ADA/USD'=>['profit'=>'-5','cost'=>'100','minimum'=>'15'],
    'AVAX/USD'=>['profit'=>'10','cost'=>'100','minimum'=>'10']];
$r=A::plan('300',$base);
checkA($r['markets']['ADA/USD']['status']==='funded' && D::cmp($r['markets']['ADA/USD']['target'],'15')===0,
    'Losing market retains exactly one minimum trade.');
checkA(D::cmp($r['markets']['ATOM/USD']['target'],$r['markets']['AVAX/USD']['target'])>0,
    'Higher return receives no less than lower positive return.');
checkA($r['maximum_trade_share']==='0.30','Trading limit remains separate from capital target.');
$small=A::plan('30',$base);
checkA($small['markets']['ATOM/USD']['status']==='awaiting_sufficient_allocation',
    'Hard cap blocks a minimum greater than the permitted pair share.');
$small=A::plan('35',$base);
checkA($small['markets']['ATOM/USD']['status']==='funded'
    && $small['markets']['AVAX/USD']['status']==='funded'
    && $small['markets']['ADA/USD']['status']==='awaiting_sufficient_allocation',
    'Scarce funds prioritize profitable markets over losing market.');
$unknown=A::plan('100',['ATOM/USD'=>['minimum'=>null,'profit'=>'50','cost'=>'100']]);
checkA($unknown['markets']['ATOM/USD']['status']==='missing_minimum_trade',
    'Missing minimum never invents a tradable allocation.');
$held=A::plan('100',['ATOM/USD'=>['minimum'=>'10','held'=>'20','profit'=>'-10','cost'=>'100'],
    'ADA/USD'=>['minimum'=>'10','profit'=>'10','cost'=>'100']]);
checkA(D::cmp($held['markets']['ATOM/USD']['target'],'20')===0,
    'Previously committed orders are never forcibly reduced by rebalancing.');
$equal=A::plan('300',['ATOM/USD'=>['minimum'=>'10'],'ADA/USD'=>['minimum'=>'10'],'AVAX/USD'=>['minimum'=>'10']]);
checkA(D::cmp($equal['markets']['ATOM/USD']['target'],$equal['markets']['ADA/USD']['target'])===0,
    'No history starts with equal weights.');

$low=A::plan('300',['ATOM/USD'=>['profit'=>'-10','cost'=>'100','minimum'=>'10'],
    'ADA/USD'=>['profit'=>'-5','cost'=>'100','minimum'=>'10'],
    'AVAX/USD'=>['profit'=>'-1','cost'=>'100','minimum'=>'10']]);
checkA(D::cmp($low['unallocated'],'270')===0,
    'When every market loses, capital above the minimum trade floors remains unallocated.');
