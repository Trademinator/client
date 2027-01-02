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

use Trademinator\Client\M4\{LiveFeed,Server,ServerRequestFailed};
use Trademinator\Client\M5\MarketRulesUnavailable;
putenv('M64_TEST_KEY=fixture-only');
$config=new \Trademinator\Client\M1\Config(['data_dir'=>sys_get_temp_dir().'/tm64-'.bin2hex(random_bytes(6)),
    'server_url'=>'https://example.invalid','server_api_key_env'=>'M64_TEST_KEY']);
$calls=[];
$reply=['exchange'=>'ndax','symbol'=>'BTC/CAD','rules'=>['cost_min'=>['source'=>'server_fallback','value'=>'7']]];
$server=new Server($config,static function(...$args)use(&$calls,&$reply):array{
    $calls[]=$args;
    if ($reply===null) { throw new ServerRequestFailed(403); }
    return $reply;
});
putenv('M64_TEST_KEY');
$rest=new class {
    public string $id='ndax';
    public int $precisionMode=\ccxt\TICK_SIZE;
    public array $markets=[],$markets_by_id=[],$symbols=[],$ids=[];
    public array $definition=['symbol'=>'BTC/CAD','spot'=>true,'active'=>true,'maker'=>'0.001','taker'=>'0.002',
        'percentage'=>true,'feeSide'=>'quote','precision'=>['price'=>'0.01','amount'=>'0.00000001'],
        'limits'=>['amount'=>['min'=>'0.00001']]];
    public function market(string $symbol):array { return $this->definition; }
    public function load_markets(bool $reload):void { $this->markets=['BTC/CAD'=>$this->definition]; }
};
$feed=(new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
foreach(['rest'=>$rest,'ruleServer'=>$server] as $k=>$v){(new ReflectionProperty($feed,$k))->setValue($feed,$v);}
$age=new ReflectionProperty($feed,'rulesLoadedAt');
$rules=$feed->rules('BTC/CAD');
checkB($rules['minimum_cost']==='7' && $rules['minimum_amount']==='0.00001'
    && $calls===[['','exchange-market-rules',null,['exchange'=>'ndax','symbol'=>'BTC/CAD']]],
    'Paper resolves exact NDAX pair via the same authenticated endpoint.');
$feed->assertPaperRules('BTC/CAD',$rules);
checkB(count($calls)===1,'Paper reuses evidence only within the current catalogue.');
try { $feed->assertPaperRules('BTC/CAD',['minimum_cost'=>'0']+$rules);throw new LogicException('looser limit accepted'); }
catch(RuntimeException $e){checkB(str_contains($e->getMessage(),'looser'),'Historical zero cannot override a verified minimum.');}
foreach([null,['symbol'=>'ETH/CAD']+$reply,['rules'=>['cost_min'=>['source'=>'pending_admin','value'=>null]]]+$reply] as $bad){
    $age->setValue($feed,0);$reply=$bad;
    try { $feed->rules('BTC/CAD');throw new LogicException('stale fallback accepted'); }
    catch(MarketRulesUnavailable $e){checkB($e->missing===['minimum_cost'],'Denied, mismatched or pending evidence cannot reuse expired limits.');}
}
$rest->definition['limits']['cost']['min']='3';
checkB($feed->rules('BTC/CAD')['minimum_cost']==='3' && count($calls)===4,'Complete CCXT data avoids lookup and supersedes previous evidence.');
