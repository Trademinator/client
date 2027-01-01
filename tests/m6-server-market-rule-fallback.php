<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M5\ServerMarketRuleFallback as F;
use Trademinator\Client\M4\Decimal as D;
function checkB(bool $yes,string $label):void{if(!$yes){throw new RuntimeException($label);}echo 'PASS '.$label.PHP_EOL;}
$market=['symbol'=>'ATOM/USD','limits'=>['amount'=>['min'=>null],'cost'=>['min'=>null]]];
$data=['exchange'=>'bitso','symbol'=>'ATOM/USD',
    'rules'=>['amount_min'=>['source'=>'server_fallback','value'=>'0.01'],
        'cost_min'=>['source'=>'ccxt','value'=>'10']]];
$out=F::merge($market,$data,'bitso','ATOM/USD');
checkB(D::cmp($out['limits']['amount']['min'],'0.01')===0
    && D::cmp($out['limits']['cost']['min'],'10')===0,
    'Server-sourced CCXT values and reviewed DB fallbacks fill missing local minima.');
$out=F::merge(['limits'=>['amount'=>['min'=>'0.5'],'cost'=>['min'=>'20']]],$data,'bitso','ATOM/USD');
checkB($out['limits']['amount']['min']==='0.5' && $out['limits']['cost']['min']==='20',
    'Local CCXT takes priority even if the Server disagrees.');
try{F::merge($market,$data,'kraken','ATOM/USD');throw new RuntimeException('Scope accepted');}
catch(RuntimeException $e){checkB($e->getMessage()==='Server market-rule scope mismatch.',
    'Cross-exchange fallback rejected.');}
$data['rules']['cost_min']['value']=null;
checkB(F::merge($market,$data,'bitso','ATOM/USD')['limits']['cost']['min']===null,
    'Unknown Server value never becomes zero or an invented minimum.');

$data=['exchange'=>'bitso','symbol'=>'ATOM/USD','rules'=>[
    'amount_precision'=>['source'=>'server_fallback','value'=>'4'],
    'price_precision'=>['source'=>'ccxt','value'=>'0']]];
$defs=['limits'=>[],'precision'=>['amount'=>null,'price'=>null]];
$decimalPlaces=F::merge($defs,$data,'bitso','ATOM/USD',\ccxt\DECIMAL_PLACES);
checkB($decimalPlaces['precision']['amount']===4 && $decimalPlaces['precision']['price']===0,
    'Decimal-place precision accepts whole counts including zero.');
$data['rules']['amount_precision']['value']='0.0001';
$data['rules']['price_precision']['value']='0.01';
$ticks=F::merge($defs,$data,'bitso','ATOM/USD',\ccxt\TICK_SIZE);
checkB(D::cmp($ticks['precision']['amount'],'0.0001')===0,
    'Tick-size precision accepts positive decimal increments.');
checkB(F::merge($defs,$data,'bitso','ATOM/USD',\ccxt\DECIMAL_PLACES)['precision']['amount']===null,
    'A tick size is never misread as a decimal-place count.');
