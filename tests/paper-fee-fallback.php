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
