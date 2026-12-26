<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{SpotMarketCatalog,LiveFeed,CoinbaseSpot};
function catalogCheck(bool $ok,string $label):void {if(!$ok){throw new RuntimeException($label);}echo 'PASS '.$label.PHP_EOL;}
foreach(['binance','binanceus','bybit','okx','kucoin','gate','bitget'] as $id){
 $class='ccxt\\'.$id;$c=new $class(['number'=>'strval']);SpotMarketCatalog::configure($c);
 catalogCheck($c->options['fetchMarkets']['types']===['spot'],'Exact spot-only loading policy: '.$id);
}
foreach(['bitso','kraken','ndax','cryptocom','poloniex','coinbase','bitfinex'] as $id){
 $class='ccxt\\'.$id;$c=new $class(['number'=>'strval']);$old=$c->options;SpotMarketCatalog::configure($c);
 catalogCheck($c->options===$old,'Other exchange option shapes preserved: '.$id);
}
$client=new class {
 public array $markets=[],$markets_by_id=[],$symbols=[],$ids=[];
 public array $currencies=['USD'=>['precision'=>null,'info'=>['evidence'=>'original']]];
 public array $fees=['trading'=>['taker'=>null]],$options=['helper'=>['retain'=>true]];
 public int $loads=0;public bool $fail=false;
 public function load_markets(bool $reload):void {
  ++$this->loads;if($this->fail){throw new RuntimeException('unavailable');}
  $spot=['id'=>'same','symbol'=>'A/USD','spot'=>true,'active'=>false,'taker'=>null,'precision'=>['price'=>'0.000001'],'limits'=>['cost'=>['min'=>null]],'info'=>['original'=>true]];
  $fx=['id'=>'fx','symbol'=>'USD/CAD','spot'=>true,'active'=>null];
  $swap=['id'=>'same','symbol'=>'A/USD:USD','spot'=>false,'swap'=>true];
  $this->markets=['A/USD'=>$spot,'USD/CAD'=>$fx,'A/USD:USD'=>$swap];
  $this->markets_by_id=['same'=>[$spot,$swap],'fx'=>[$fx],'derivative'=>[$swap]];
  $this->symbols=array_keys($this->markets);$this->ids=array_keys($this->markets_by_id);
 }
};
$client->load_markets(false);$spot=$client->markets['A/USD'];$currencies=$client->currencies;$fees=$client->fees;$options=$client->options;
SpotMarketCatalog::load($client,true);
catalogCheck($client->markets['A/USD']===$spot,'Fees, null evidence, limits, precision and inactive state preserved byte-for-byte');
catalogCheck($client->symbols===['A/USD','USD/CAD'] && $client->ids===['same','fx'],'Spot and FX pairs retained in both sorted indexes');
catalogCheck($client->markets_by_id['same']===[$spot] && !isset($client->markets_by_id['derivative']),'Mixed ID collisions retain only spot entries');
catalogCheck($client->currencies===$currencies && $client->fees===$fees && $client->options===$options,'Currency, fee and exchange helper metadata preserved');
$client->fail=true;
try{SpotMarketCatalog::load($client,true);throw new LogicException('failure swallowed');}catch(RuntimeException $e){catalogCheck($e->getMessage()==='unavailable','Refresh failure propagates');}
// A real CCXT NDAX client can consume shared metadata without a second fetch.
$rest=new \Trademinator\Client\M4\NdaxRest(['number'=>'strval']);
$ws=new \Trademinator\Client\M4\NdaxPro(['number'=>'strval']);
$rest->set_markets([['id'=>'1','symbol'=>'BTC/CAD','base'=>'BTC','quote'=>'CAD','spot'=>true,'type'=>'spot','active'=>true,'precision'=>['price'=>'0.01','amount'=>'0.00001']]]);
$ws->set_markets_from_exchange($rest);
catalogCheck(React\Async\await($ws->load_markets())===$rest->markets,'NDAX shared markets satisfy asynchronous loading without network');
$rest->markets['BTC/CAD']['active']=false;$ws->set_markets_from_exchange($rest);
catalogCheck($ws->market('BTC/CAD')['active']===false,'NDAX receives refreshed market state');
// Exercise LiveFeed refresh sharing for a non-Binance exchange.
$feed=(new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
$r=new class {public string $id='ndax';public array $markets=[],$markets_by_id=[],$symbols=[],$ids=[];public function load_markets($reload):void{}public function market($s):array{return ['spot'=>true,'active'=>false];}};
$w=new class {public int $shares=0;public function set_markets_from_exchange($r):void{++$this->shares;}};
foreach(['rest'=>$r,'ws'=>$w] as $k=>$v){(new ReflectionProperty($feed,$k))->setValue($feed,$v);}
try{$feed->rules('BTC/CAD');throw new LogicException('inactive market admitted');}catch(RuntimeException $e){catalogCheck($w->shares===1 && str_contains($e->getMessage(),'spot pair unavailable'),'NDAX refresh shares metadata and still rejects inactive markets');}
catalogCheck((new CoinbaseSpot())->request_contract_products()===[],'Coinbase omits the separate derivatives request');
echo "Spot catalogue checks passed; no external requests or orders.\n";
