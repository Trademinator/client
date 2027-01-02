<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M4\{LiveFeed,MarketRules,ServerRequestFailed};
use Trademinator\Client\M5\ExchangeInformation;
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){throw new RuntimeException($label);}++$n;echo 'PASS '.$label.PHP_EOL;}
function refuses(callable $f,string $label):void{try{$f();}catch(RuntimeException|InvalidArgumentException){check(true,$label);return;}throw new LogicException($label);}
$now=strtotime('2026-12-28 12:00:00 UTC');$calls=0;$fail=false;
$policy=['scope'=>'spot','symbols'=>['ATOM/USD','BTC/USD'],'percentage'=>true,'fee_side'=>'get',
    'evidence_status'=>'simulation_assumption','usage'=>'paper_only','reviewed_at'=>'2026-12-28',
    'source'=>'https://docs.bitso.com/bitso-api/docs/user-trades',
    'additional_source'=>'https://docs.bitso.com/bitso-api/docs/list-user-trades'];
$data=['api_version'=>1,'exchanges'=>[['class'=>'bitso','fees'=>null,'paper_spot_fee_convention'=>$policy]]];
$provider=new ExchangeInformation(function()use(&$calls,&$fail,&$data){++$calls;if($fail){throw new ServerRequestFailed(403);}return $data;},function()use(&$now){return $now;});
$market=['symbol'=>'ATOM/USD','spot'=>true,'active'=>true,'precision'=>['price'=>'0.01','amount'=>'0.001'],
    'limits'=>['amount'=>['min'=>'0.001'],'cost'=>['min'=>'1']],'maker'=>'0.001','taker'=>'0.002','feeSide'=>null,'percentage'=>true];
$rules=MarketRules::from($market,\ccxt\TICK_SIZE,[],'bitso',null,$provider);
check($rules['fee_asset']==='get' && $rules['highest_fee']==='0.002','paper resolves missing Bitso denomination using authenticated metadata');
check($rules['fee_side_evidence']==='simulation_assumption' && $rules['fee_source']==='server_published_fallback','paper rules retain honest fallback provenance');
refuses(fn()=>$provider->fees('bitso','ATOM/USD'),'paper-only convention cannot expand live fee qualification');
refuses(fn()=>MarketRules::from(array_replace($market,['symbol'=>'UNKNOWN/USD']),\ccxt\TICK_SIZE,[],'bitso',null,$provider),'fallback is restricted to the exact configured symbols');
check($calls===1,'evidence is cached for five minutes across symbols');
$complete=array_replace($market,['feeSide'=>'quote']);
$noFetch=new ExchangeInformation(function(){throw new LogicException('unnecessary Server request');});
check(MarketRules::from($complete,\ccxt\TICK_SIZE,[],'bitso',null,$noFetch)['fee_asset']==='quote','complete CCXT evidence never requests or gets overridden by Server');
check(MarketRules::from($market,\ccxt\TICK_SIZE,['maker'=>'0.003','taker'=>'0.004'],'bitso',null,$provider)['highest_fee']==='0.004','higher static CCXT rates remain conservative');
foreach([['percentage'=>false],['feeSide'=>'unsupported'],['maker'=>'invalid'],['taker'=>'1']] as $bad){
    refuses(fn()=>MarketRules::from(array_replace($market,$bad),\ccxt\TICK_SIZE,[],'bitso',null,$noFetch),'invalid or explicitly unsupported CCXT fee evidence cannot be repaired');
}
$missing=$market;unset($missing['maker']);
refuses(fn()=>MarketRules::from($missing,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'denomination evidence does not manufacture a missing fee rate');
$now+=300;$fail=true;
refuses(fn()=>MarketRules::from($market,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'expired fee evidence is not reused after Server permission rejection');
check($provider->validUntil()===0,'failed refresh invalidates the fee cache');
$fail=false;$data['exchanges'][0]['paper_spot_fee_convention']['fee_side']='quote';
$new=MarketRules::from($market,\ccxt\TICK_SIZE,[],'bitso',null,$provider);
refuses(fn()=>MarketRules::assertCompatible($rules,$new),'changed Server fee currency blocks an existing simulation');
$published=['scope'=>'spot','percentage'=>true,'published_maker_ceiling'=>'0.005','published_taker_ceiling'=>'0.006',
    'reviewed_at'=>'2026-12-28','source'=>'https://example.com/fees'];
$data['exchanges'][0]['fees']=$published;$data['exchanges'][0]['paper_spot_fee_convention']=$policy;$now+=300;
$higher=MarketRules::from($missing,\ccxt\TICK_SIZE,[],'bitso',null,$provider);
check($higher['maker_fee']==='0.005' && $higher['highest_fee']==='0.006','published missing-rate coverage preserves the highest applicable rates');
refuses(fn()=>MarketRules::assertCompatible($rules,$higher),'a raised fee bound blocks the recorded lower-fee simulation');
$conflict=array_replace($market,['feeSide'=>'quote','percentage'=>null]);
refuses(fn()=>MarketRules::from($conflict,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'conflicting partial CCXT and Server denominations fail closed');
foreach([['usage'=>'qualification'],['evidence_status'=>'controlled_live'],['symbols'=>['*']],['reviewed_at'=>'2026-12-29'],['percentage'=>false]] as $bad){
    $data['exchanges'][0]['paper_spot_fee_convention']=array_replace($policy,$bad);$now+=300;
    refuses(fn()=>MarketRules::from($market,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'invalid paper fallback metadata fails closed');
}
$data['exchanges'][0]['paper_spot_fee_convention']=$policy;$data['exchanges'][0]['fees']=null;$now+=300;
$inactive=array_replace($market,['active'=>false]);
refuses(fn()=>MarketRules::from($inactive,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'fee fallback never authorizes an inactive market');
$unknown=array_replace($market,['active'=>null]);
$book=['symbol'=>'ATOM/USD','bids'=>[['99','1']],'asks'=>[['100','1']]];
check(MarketRules::from($unknown,\ccxt\TICK_SIZE,[],'bitso',$book,$provider)['market_status']==='provisional_order_book','Bitso still requires valid fresh book evidence for unknown active flag');
refuses(fn()=>MarketRules::from($unknown,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'missing Bitso book evidence remains blocked');
$bad=$market;unset($bad['limits']['cost']['min']);
refuses(fn()=>MarketRules::from($bad,\ccxt\TICK_SIZE,[],'bitso',null,$provider),'fee fallback cannot substitute unknown market minimums');
// Exercise LiveFeed refresh and recorded-rule compatibility, not just the helper.
$rest=new class($market) {
    public string $id='bitso';public int $precisionMode=\ccxt\TICK_SIZE;public array $fees=['trading'=>[]];
    public array $markets=[],$markets_by_id=[],$symbols=[],$ids=[];public bool $fail=false;public int $loads=0;
    public function __construct(public array $value){}
    public function market(string $symbol):array{return $this->value;}
    public function load_markets(bool $reload):void{++$this->loads;if($this->fail){throw new RuntimeException('refresh failed');}$this->markets=['ATOM/USD'=>$this->value];$this->markets_by_id=['atom_usd'=>[$this->value]];$this->symbols=['ATOM/USD'];$this->ids=['atom_usd'];}
};
$f=(new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
foreach(['rest'=>$rest,'information'=>$provider] as $field=>$value){(new ReflectionProperty($f,$field))->setValue($f,$value);}
$recorded=$f->rules('ATOM/USD');check($recorded['fee_asset']==='get','public feed uses the Server fallback during rule acquisition');
$f->assertPaperRules('ATOM/USD',$recorded);check(true,'unchanged current evidence permits the recorded simulation');
$age=new ReflectionProperty($f,'rulesLoadedAt');$age->setValue($f,0);$rest->value['limits']['cost']['min']='2';
refuses(fn()=>$f->assertPaperRules('ATOM/USD',$recorded),'fresh stricter minimum still blocks paper evaluation with cached fee evidence');
$age->setValue($f,0);$rest->fail=true;
refuses(fn()=>$f->rules('ATOM/USD'),'failed fresh market-rule refresh never falls back to Server fee metadata');
check($age->getValue($f)===0,'failed exchange refresh leaves the freshness deadline expired');
echo $n.' paper fee fallback checks passed'.PHP_EOL;

$clock=(int)floor(microtime(true)*1000);
$kMarket=array_replace($market,['symbol'=>'BTC/CAD','info'=>['lot_decimals'=>8,'cost_decimals'=>5]]);
$kEntry=['class'=>'kraken','fees'=>array_replace($published,['published_taker_ceiling'=>'0.008']),
    'paper_spot_fee_convention'=>array_replace($policy,['fee_side'=>'give','symbols'=>['BTC/CAD']])];
$min=['model'=>'usd_notional_and_quantity_tick','usage'=>'paper_only','scope'=>'spot_limit','reviewed_at'=>'2026-12-28',
    'source'=>'https://help.crypto.com/en/articles/10511090-crypto-com-exchange-minimum-order-size-faq','minimum_usd'=>'1'];
$cEntry=['class'=>'cryptocom','fees'=>$published,'paper_spot_minimum'=>$min,
    'paper_spot_fee_convention'=>array_replace($policy,['symbols'=>['ETH/BTC']])];
$providerFor=fn($entries)=>new ExchangeInformation(fn()=>['api_version'=>1,'exchanges'=>$entries],fn()=>strtotime('2026-12-28 23:00 UTC'));
$meta=$providerFor([$kEntry,$cEntry]);
$kr=MarketRules::from($kMarket,\ccxt\TICK_SIZE,[],'kraken',null,$meta);
check($kr['live_fee_policy_ready']===false && $kr['fee_asset']==='give' && $kr['taker_fee']==='0.008','Kraken uses the spending asset for paper with live veto intact');
check(!isset($meta->fees('kraken','BTC/CAD')['feeSide']),'Kraken paper preference never authorizes a live denomination');
refuses(fn()=>MarketRules::from(array_replace($kMarket,['symbol'=>'ETH/CAD']),\ccxt\TICK_SIZE,[],'kraken',null,$meta),'Kraken requires exact symbol convention');
refuses(fn()=>MarketRules::from(array_replace($kMarket,['info'=>[]]),\ccxt\TICK_SIZE,[],'kraken',null,$meta),'Kraken requires fee precision');
refuses(fn()=>MarketRules::from(array_replace($kMarket,['feeSide'=>'quote']),\ccxt\TICK_SIZE,[],'kraken',null,$meta),'Kraken conflicting fee evidence is rejected');
$cross=array_replace($market,['symbol'=>'ETH/BTC','limits'=>[],'precision'=>['price'=>'0.00001','amount'=>'0.0001']]);
$book=['symbol'=>'ETH/BTC','bids'=>[['0.027','1']],'asks'=>[['0.028','1']]];
$index=['instrument'=>'BTCUSD-INDEX','rate'=>'100000','at'=>$clock];
$crypto=fn($idx,$api)=>MarketRules::from($cross,\ccxt\TICK_SIZE,[],'cryptocom',$book,$api,$idx);
$cm=$crypto($index,$meta);
$filled=array_replace($cross,['limits'=>['amount'=>['min'=>'0.0001'],'cost'=>['min'=>'0.000001']]]);
$indexed=MarketRules::from($filled,\ccxt\TICK_SIZE,[],'cryptocom',$book,$meta,$index);
check($indexed['index_quote']==='BTC' && bccomp($indexed['minimum_cost'],'0.00001',24)===0,'Completing both fallback fields retains the dynamic USD floor');
refuses(fn()=>MarketRules::from($filled,\ccxt\TICK_SIZE,[],'cryptocom',$book,$meta,['at'=>$clock-91000]+$index),'Completed fields cannot bypass stale index checks');
check($cm['fee_asset']==='get' && $cm['minimum_amount']==='0.0001','Crypto.com verified quantity tick and received asset');
foreach([null,['at'=>$clock-91000]+$index,['at'=>$clock+6100]+$index,['instrument'=>'USDTUSD-INDEX']+$index,['rate'=>'0']+$index] as $invalid){
    refuses(fn()=>$crypto($invalid,$meta),'invalid index rejected');
}
foreach([['minimum_usd'=>'0'],['usage'=>'live'],['reviewed_at'=>'2099-01-01']] as $bad){
    refuses(fn()=>$crypto($index,$providerFor([['paper_spot_minimum'=>$bad+$min]+$cEntry])),'invalid Server minimum rejected');
}
$engine=new \Trademinator\Client\M4\Engine(['markets'=>['ETH/BTC'=>$cm]],['version'=>'m4-paper-v1','books'=>['ETH/BTC'=>$book]]);
$method=new ReflectionMethod($engine,'minimumQuantity');
$quantity=fn($side,$p,$i)=>$method->invoke($engine,'ETH/BTC',$side,$p,['quote_index'=>$i],$clock);
check(bccomp($quantity('buy','0.05',$index),'0.0004',24)===0,'Crypto.com cross buy uses best ask and rounds up');
check(bccomp($quantity('sell','0.05',$index),'0.0002',24)===0,'Crypto.com cross sell uses limit');
check(bccomp($quantity('buy','0.05',['rate'=>'50000']+$index),'0.0008',24)===0,'replay sizes with the event index');
refuses(fn()=>$quantity('buy','0.05',null),'missing event index cannot use startup evidence');
$feed=new class($clock){
    public function __construct(public int $at){}
    public ?array $native=null;
    public function conversion($a,$b){return $this->native;}
    public function initialCadConversion(){return ['rate'=>'1.42','observed_at_ms'=>$this->at];}
};
$initial=fn($q)=>\Trademinator\Client\M4\CommercialPaper::initialQuote($q,$feed,$clock);
check(bccomp($initial('CAD'),'1420',24)===0,'timestamped CAD fallback seeds only the paper balance');
refuses(fn()=>$initial('MXN'),'CAD fallback is currency-specific');
$feed->at=$clock-86400001;
refuses(fn()=>$initial('CAD'),'stale USD/CAD rejected');
$feed->at=$clock+5001;
refuses(fn()=>$initial('CAD'),'future USD/CAD rejected');
$feed->native=['rate'=>'1.40','observed_at_ms'=>$clock];
check(bccomp($initial('CAD'),'1400',24)===0,'native conversion takes priority');
$ndax=array_replace($market,['symbol'=>'TEST/CAD','feeSide'=>'quote']);
unset($ndax['limits']['cost']);
$pair=['minimum_cost'=>'2.3','source'=>'https://ndax.io/fixture','reviewed_at'=>'2026-12-28'];
$ndPolicy=['scope'=>'spot_limit','usage'=>'paper_only','reviewed_at'=>'2026-12-28','source'=>'https://ndax.io/fixture','model'=>'unverified_notional'];
$ndRules=fn($m,$pairs)=>MarketRules::from($m,\ccxt\TICK_SIZE,[],'ndax',null,$providerFor([
    ['class'=>'ndax','fees'=>null,'paper_spot_minimum'=>$ndPolicy+['verified_pairs'=>$pairs]]]));
check($ndRules($ndax,['TEST/CAD'=>$pair])['minimum_cost']==='2.3','exact authenticated NDAX minimum fills a missing cost');
foreach([[],['OTHER/CAD'=>$pair],['TEST/CAD'=>['minimum_cost'=>'0']+$pair],['TEST/CAD'=>['source'=>'https://example.com']+$pair]] as $bad){
    refuses(fn()=>$ndRules($ndax,$bad),'missing, invalid or unrelated NDAX cost blocks paper activity');
}
$ndax['limits']['cost']['min']='6';
check($ndRules($ndax,['TEST/CAD'=>$pair])['minimum_cost']==='6','fresh CCXT cost takes priority');
echo $n.' total checks passed'.PHP_EOL;
