<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\Config;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\AccountSetup;
use Trademinator\Client\M3\Settings as ExchangeSettings;
use Trademinator\Client\M4\AutomaticSetup;
use Trademinator\Client\M4\IntelligenceSetup;
use Trademinator\Client\M4\MarketRules;
use Trademinator\Client\M4\Runtime;
use Trademinator\Client\M4\Server;
use Trademinator\Client\M4\ServerRequestFailed;
use Trademinator\Client\M4\RequestDeferred;
use Trademinator\Client\M4\Store;
use Trademinator\Client\M4\Worker;

function uuid(int $n): string { return '00000000-0000-4000-8000-'.str_pad((string)$n,12,'0',STR_PAD_LEFT); }
function catalog(): array {
    return ['api_version'=>1,'markets'=>[
        ['subscription_id'=>uuid(1),'active'=>true,'exchange'=>['class'=>'bitso','name'=>'Bitso'],'symbol'=>'ATOM/USD','period'=>'15m'],
        ['subscription_id'=>uuid(2),'active'=>true,'exchange'=>['class'=>'bitso','name'=>'Bitso'],'symbol'=>'XRP/USD','period'=>'15m'],
        ['subscription_id'=>uuid(3),'active'=>true,'exchange'=>['class'=>'kraken','name'=>'Kraken'],'symbol'=>'BTC/CAD','period'=>'15m'],
        ['subscription_id'=>uuid(4),'active'=>false,'exchange'=>['class'=>'bitso','name'=>'Bitso'],'symbol'=>'BTC/USD','period'=>'15m'],
    ]];
}
function answer(string $sub,string $resource,?array $body=null,array $query=[]): array {
    $modeFile=getenv('TM4_DISCOVERY_MODE_FILE');
    $mode=$modeFile && is_file($modeFile)?trim(file_get_contents($modeFile)):'';
    if($mode==='unavailable' && $resource==='markets') { throw new RuntimeException('Fixture Server is temporarily unavailable.'); }
    if($resource==='markets') {
        $result=catalog();
        if($mode==='partial-inactive') { $result['markets'][1]['active']=false; }
        return $result;
    }
    if($mode==='partial-rate-limited' && $resource==='market' && $sub===uuid(1)) { throw new ServerRequestFailed(429,1000); }
    if(str_starts_with($mode,'partial') && $resource==='replay/models' && $sub===uuid(1)) { return ['api_version'=>1,'symbol'=>'ATOM/USD','models'=>[]]; }
    if($resource==='risk-factor') { return ['api_version'=>1,'risk_factor'=>'0.37','source'=>'questionnaire','algorithm_version'=>'questionnaire-risk-v1']; }
    $row=array_values(array_filter(catalog()['markets'],fn($m)=>$m['subscription_id']===$sub))[0];
    if($resource==='market') { return ['api_version'=>1,'market'=>[...$row,'settings'=>['paper_initial_quote'=>$sub===uuid(2)?'20000':'10000']]]; }
    if($resource==='replay/models') { return ['api_version'=>1,'symbol'=>$row['symbol'],'models'=>[
        ['model_id'=>uuid(80),'family'=>'production','current'=>false,'status'=>'ready'],
        ['model_id'=>uuid(90),'family'=>'shadow','current'=>true,'status'=>'ready'],
        ['model_id'=>uuid(100+(int)substr($sub,-2)),'family'=>'production','current'=>true,'status'=>'ready'],
    ]]; }
    if($resource==='replay/infer') { return ['signal'=>['action'=>'buy'],'provenance'=>['model_id'=>$body['model_id'],'fixture'=>true]]; }
    throw new RuntimeException('Unexpected request: '.$resource);
}
function feed(string $exchange): object {
    $modeFile=getenv('TM4_DISCOVERY_MODE_FILE');
    $mode=$modeFile && is_file($modeFile)?trim(file_get_contents($modeFile)):'';
    if($exchange==='bitso' && $mode==='partial-feed-timeout') { throw new \ccxt\RequestTimeout('Fixture public exchange metadata timed out.'); }
    return new class {
        public function market(string $symbol): array { return ['spot'=>true,'active'=>true,'precision'=>['price'=>0.01,'amount'=>0.001],
            'limits'=>['amount'=>['min'=>0.01,'max'=>10],'cost'=>['min'=>1]],'maker'=>0.001,'taker'=>0.002,'feeSide'=>'get','percentage'=>true]; }
        public function rules(string $symbol): array { return MarketRules::from($this->market($symbol),\ccxt\TICK_SIZE); }
        public function book(string $symbol): array { return ['timestamp'=>(int)floor(microtime(true)*1000),'transport'=>'fixture','bids'=>[['9','10']],'asks'=>[['10','10']]]; }
        public function trades(string $symbol,?int $since): array { return []; }
        public function candles(string $symbol,string $period,int $limit): array {
            $t=intdiv((int)floor(microtime(true)*1000),900000)*900000;
            return [[$t-2700000,'10','10','10','10','10'],[$t-1800000,'10','10','10','10','10'],[$t-900000,'10','10','10','10','10']];
        }
        public function close(): void {}
    };
}
if(($argv[1]??'')==='--worker') { exit(Worker::run($argv[2],'feed',Closure::fromCallable('answer'))); }

$checks=0;
function check(bool $pass,string $label): void { global $checks;if(!$pass) { throw new RuntimeException($label); }$checks++;echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $f,string $message=''): bool {try{$f();return false;}catch(Throwable $e){return $message===''||str_contains($e->getMessage(),$message);}}
$dir=sys_get_temp_dir().'/tm4-discovery-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$before=getenv('TM4_DISCOVERY_KEY');$beforeMode=getenv('TM4_DISCOVERY_MODE_FILE');putenv('TM4_DISCOVERY_KEY=only-fixture-key');$runtime=null;
try {
    $template=json_decode(file_get_contents(dirname(__DIR__).'/config.example.json'),true);
    check(!str_contains(json_encode($template),'UUID') && !isset($template['paper_trading']['markets']), 'Template has no UUIDs, pairs, periods, funds or trading parameters to fill');
    $minimal=new Config(['server_api_key_env'=>'TM4_DISCOVERY_KEY','paper_trading'=>['enabled'=>true],'data_dir'=>$dir.'/paper-state']);
    check($minimal->serverUrl==='https://server.trademinator.com','Credentials-only configuration selects the standard Server origin');
    check((new Config(['server_api_key_env'=>'TM4_DISCOVERY_KEY','server_url'=>'https://custom.invalid']))->serverUrl==='https://custom.invalid','Custom Server origins remain supported');
    $settings=ExchangeSettings::validate($template['exchange']);
    check(!isset($settings['accounts'][0]['account_id']) && $settings['accounts'][0]['history_since_ms']===0,'Exchange keys need no local UUID or invented history boundary');
    $db=new Database($dir.'/client.sqlite');
    $configured=AccountSetup::resolve($db,$settings,$dir);$account=$configured['accounts'][0]['account_id'];
    check($db->pdo()->query('SELECT COUNT(*) FROM exchange_accounts')->fetchColumn()===1,'First startup registers the local exchange account');
    check(AccountSetup::resolve($db,$settings,$dir)['accounts'][0]['account_id']===$account,'Subsequent startups reuse the same account binding');
    check(!str_contains(file_get_contents($dir.'/exchange-account-bindings.json'),'only-fixture-key'),'Account bindings store no credential values');
    $legacy=new Database($dir.'/legacy/client.sqlite');$id=(new Ledger($legacy))->createAccount('bitso','Existing wallet',openingBalances:['USD'=>'123']);
    $legacySettings=AccountSetup::resolve($legacy,$settings,$dir.'/legacy');
    check($legacySettings['accounts'][0]['account_id']===$id && $legacy->pdo()->query('SELECT COUNT(*) FROM exchange_accounts')->fetchColumn()===1,'Migration reuses the sole existing exchange ledger instead of duplicating it');
    check(json_decode($legacy->pdo()->query('SELECT wallet_balances_json FROM exchange_accounts')->fetchColumn(),true)['USD']==='123','Automatic registration preserves existing financial balances');

    $calls=[];$server=new Server($minimal,static function($sub,$resource,$body,$query)use(&$calls){$calls[]=$resource;return answer($sub,$resource,$body,$query);});
    $commercialConfig = new Config([...$minimal->toArray(), 'data_dir'=>$dir.'/commercial']);
    $commercialServer = new Server($commercialConfig, Closure::fromCallable('answer'));
    $authority = ['protocol_version'=>1, 'checked_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'ever_funded'=>false, 'markets'=>[[
        'id'=>uuid(200), 'subscription_id'=>uuid(2), 'exchange'=>'bitso', 'symbol'=>'XRP/USD', 'state'=>'active',
        'owned_by_this_instance'=>true, 'paid'=>false, 'free_fallback'=>true, 'renewal_enabled'=>true,
        'permissions'=>['paper_trading'=>true,'intelligence'=>true,'live_trading'=>false],
    ]]];
    $free = AutomaticSetup::discover($commercialConfig,$commercialServer,'feed',commercial:$authority);
    check(count($free['plans'])===1 && array_keys($free['plans'][0]['markets'])===['XRP/USD']
        && $free['plans'][0]['balances']['USD']==='1000', 'COM3 no-key discovery starts only the selected fallback with USD 1000');
    $freeRun = $free['plans'][0]['run_id'];
    $commercialDb = new Database($commercialConfig->dataDir.'/client.sqlite');
    $commercialLedger = new Ledger($commercialDb);
    $commercialAccount = $commercialLedger->createAccount('bitso','Added keys', openingBalances:['USD'=>'150','XRP'=>'10']);
    $commercialMarket = $commercialLedger->registerMarket($commercialAccount,'XRP/USD','XRP','USD', options:[
        'opening_lots'=>[['id'=>'seed','quantity'=>'10','unit_cost'=>'2','acquired_at'=>'2026-01-01T00:00:00Z']],
    ]);
    $afterKeys = AutomaticSetup::discover($commercialConfig,$commercialServer,'feed',commercial:$authority);
    check($afterKeys['plans'][0]['run_id']===$freeRun, 'COM3 adding exchange keys retains existing paper history');
    $authority['ever_funded']=true;
    $waiting = AutomaticSetup::discover($commercialConfig,$commercialServer,'feed',commercial:$authority);
    check($waiting['plans']===[] && count($waiting['warnings'])===1, 'COM3 funded fallback waits for reconciliation without inventing balances');
    $commercialLedger->reconcileAccount($commercialAccount,['USD'=>'150','XRP'=>'10']);
    \Trademinator\Client\M1\Paths::atomicJson(\Trademinator\Client\M2\CommercialState::directory($commercialConfig->dataDir).'/wallet-'.hash('sha256',$commercialAccount).'.json',[
        'account_id'=>$commercialAccount,'revision'=>$commercialDb->revision($commercialAccount),'at_ms'=>time()*1000,
        'balances'=>['USD'=>['free'=>'120','used'=>'30','total'=>'150'],'XRP'=>['free'=>'7','used'=>'3','total'=>'10']],
    ]);
    $funded = AutomaticSetup::discover($commercialConfig,$commercialServer,'feed',commercial:$authority);
    check(count($funded['plans'])===1 && $funded['plans'][0]['run_id']!==$freeRun
        && $funded['plans'][0]['balances']['USD']==='120' && $funded['plans'][0]['balances']['XRP']==='7'
        && $funded['plans'][0]['opening_lots'][0]['unit_cost']==='2', 'COM3 funded fallback uses isolated confirmed free balances and original acquisition costs');
    check((new Store($commercialConfig->dataDir.'/paper'))->exists($freeRun)
        && $commercialLedger->marketLots($commercialMarket)[0]['quantity']==='10', 'COM3 transition preserves prior paper history and live inventory');
    unset($commercialLedger,$commercialDb);
    $result=AutomaticSetup::discover($minimal,$server,'feed');
    check(count($result['plans'])===2 && $result['warnings']===[],'Active Server subscriptions produce one isolated paper account per exchange');
    $bitso=$result['plans'][0];$kraken=$result['plans'][1];
    check(count($bitso['markets'])===2 && !isset($bitso['markets']['BTC/USD']),'Only active subscribed markets enter automatic paper trading');
    check(bccomp($bitso['balances']['USD'],'20000',24)===0,'Pairs sharing a quote currency share one Server-funded paper budget');
    check($bitso['reporting_currency']==='USD' && $kraken['reporting_currency']==='CAD','Reporting currencies derive from the subscribed quote currencies');
    $market=$bitso['markets']['ATOM/USD'];
    check($market['intelligence']['subscription']===uuid(1) && $market['intelligence']['model_id']===uuid(101),'Subscription and current production model UUIDs are selected automatically');
    check($market['period_ms']===900000 && $market['evaluation_ms']===300000,'Server-selected period determines the default three evaluations per candle');
    check($market['risk_factor']==='0.37','Server questionnaire supplies the risk factor');
    check(bccomp($market['tick_size'],'0.01',24)===0 && bccomp($market['amount_step'],'0.001',24)===0,'Exchange metadata supplies price and quantity precision');
    check(bccomp($market['maker_fee'],'0.001',24)===0 && $market['fee_asset']==='get','Published fees and side-dependent fee currency are preserved');
    check($bitso['policy']==='two_order' && $bitso['opening_lots']===[],'Default setup preserves Two Order Rule and does not invent starting crypto cost basis');
    $calls=[];$again=AutomaticSetup::discover($minimal,$server,static fn()=>throw new RuntimeException('Should reuse saved rules'));
    check($again['plans']===$result['plans'] && $calls===['markets'] && $again['created']===[],'Restart reuses the saved configuration and models without resetting funds or refreshing market rules');
    $store=new Store($minimal->dataDir.'/paper');
    check($store->automaticIds()===array_column($result['plans'],'run_id'),'Reports can find automatic run IDs without user configuration');

    $partialConfig=new Config(['server_api_key_env'=>'TM4_DISCOVERY_KEY','paper_trading'=>['enabled'=>true],'data_dir'=>$dir.'/partial-state']);
    $partialServer=new Server($partialConfig,static function($sub,$resource,$body,$query){
        $response=answer($sub,$resource,$body,$query);
        if($resource==='replay/models' && $sub===uuid(1)) {
            foreach($response['models'] as &$model) { if(($model['family']??null)==='production' && $model['current']===true) { $model['status']='abstaining'; } } unset($model);
        }
        return $response;
    });
    $partial=AutomaticSetup::discover($partialConfig,$partialServer,'feed');$partialByExchange=[];
    foreach($partial['plans'] as $plan) { $partialByExchange[$plan['source_exchange']]=$plan; }
    check(count($partial['plans'])===2 && array_keys($partialByExchange['bitso']['markets'])===['XRP/USD']
        && $partialByExchange['bitso']['markets']['XRP/USD']['intelligence']['period']==='15m'
        && $partialByExchange['bitso']['markets']['XRP/USD']['intelligence']['model_id']===uuid(102),
        'An abstaining current head waits without blocking the ready Bitso XRP/USD 15m model');
    check(count($partial['warnings'])===1 && ($partial['warnings'][0]['symbol']??null)==='ATOM/USD'
        && ($partial['warnings'][0]['period']??null)==='15m' && str_contains($partial['warnings'][0]['reason']??'','production model'),
        'Skipped market warning identifies its exchange pair and period');
    $partialRun=$partialByExchange['bitso']['run_id'];
    $partialAgain=AutomaticSetup::discover($partialConfig,$partialServer,'feed');$partialAgainByExchange=[];
    foreach($partialAgain['plans'] as $plan) { $partialAgainByExchange[$plan['source_exchange']]=$plan; }
    check($partialAgainByExchange['bitso']['run_id']===$partialRun && $partialAgain['created']===[],
        'Partial automatic run resumes without resetting while its peer remains unavailable');
    $partialStore=new Store($partialConfig->dataDir.'/paper');
    $partialStore->apply($partialRun,['id'=>'before-refresh','type'=>'book','symbol'=>'XRP/USD','time_ms'=>1000,'bids'=>[['9','10']],'asks'=>[['10','10']]]);
    $savedPartial=$partialStore->run($partialRun);
    $retryServer=static fn(int $status,string $sub,string $resource):Server=>new Server($partialConfig,
        static function($id,$name,$body,$query)use($partialServer,$status,$sub,$resource){
            if($id===$sub && $name===$resource) { throw new ServerRequestFailed($status,1000); }
            return $partialServer->request($id,$name,$body,$query);
        });
    foreach([[429,uuid(1),'market'],[503,uuid(2),'replay/models'],[0,uuid(1),'market']] as [$statusCode,$sub,$resource]) {
        $retained=AutomaticSetup::discover($partialConfig,$retryServer($statusCode,$sub,$resource),'feed');
        $retainedBitso=array_values(array_filter($retained['plans'],fn($p)=>$p['source_exchange']==='bitso'));
        check($retainedBitso===[$partialByExchange['bitso']] && $retained['created']===[]
            && in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial
            && count(array_filter($retained['warnings'],fn($w)=>($w['retained_run_id']??null)===$partialRun))===1,
            'Transient HTTP '.$statusCode.' during '.$resource.' retains the active partial run, pins and ledger state');
    }
    $deferred=AutomaticSetup::discover($partialConfig,new Server($partialConfig,static function($sub,$resource,$body,$query)use($partialServer){
        if($resource==='market' && $sub===uuid(1)) { throw new RequestDeferred(1000); }
        return $partialServer->request($sub,$resource,$body,$query);
    }),'feed');
    check(count(array_filter($deferred['plans'],fn($p)=>$p['run_id']===$partialRun))===1,
        'A shared request cooldown retains the authorized active partial run');
    $networkFeed=static function(string $phase):Closure {
        return static function(string $exchange)use($phase):object {
            if($exchange!=='bitso') { return feed($exchange); }
            if($phase==='constructor') { throw new \ccxt\RequestTimeout('Fixture load_markets timed out.'); }
            return new class(feed($exchange)) {
                public function __construct(private object $base) {}
                public function rules(string $symbol):array { throw new \ccxt\RequestTimeout('Fixture public market rules timed out.'); }
                public function close():void { $this->base->close(); }
            };
        };
    };
    foreach(['constructor','rules'] as $phase) {
        $networkRetained=AutomaticSetup::discover($partialConfig,$partialServer,$networkFeed($phase));
        $retainedBitso=array_values(array_filter($networkRetained['plans'],fn($p)=>$p['source_exchange']==='bitso'));
        check($retainedBitso===[$partialByExchange['bitso']] && $networkRetained['created']===[]
            && in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial
            && count(array_filter($networkRetained['warnings'],fn($w)=>($w['retained_run_id']??null)===$partialRun))===1,
            'Public exchange '.$phase.' timeout retains the active partial run, pinned configuration and unchanged ledger');
    }
    $invalidFeed=static function(string $exchange):object {
        if($exchange==='bitso') { throw new RuntimeException('Fixture exchange metadata is invalid.'); }
        return feed($exchange);
    };
    $invalidFeedResult=AutomaticSetup::discover($partialConfig,$partialServer,$invalidFeed);
    check(count(array_filter($invalidFeedResult['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0
        && !in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial,
        'A non-network exchange failure is not hidden by retaining a prior active run');
    AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    unlink($partialConfig->dataDir.'/paper/automatic-runs.json');
    $networkWithoutManifest=AutomaticSetup::discover($partialConfig,$partialServer,$networkFeed('constructor'));
    check(count(array_filter($networkWithoutManifest['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0
        && !in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial,
        'A public exchange timeout cannot revive a historical run without an active manifest');
    AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    $unsubscribedServer=new Server($partialConfig,static function($sub,$resource,$body,$query)use($partialServer){
        $response=$partialServer->request($sub,$resource,$body,$query);
        if($resource==='markets') { $response['markets'][1]['active']=false; }
        return $response;
    });
    $networkUnsubscribed=AutomaticSetup::discover($partialConfig,$unsubscribedServer,$networkFeed('constructor'));
    check(count(array_filter($networkUnsubscribed['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0
        && !in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial,
        'An authoritative unsubscribe prevents retention even when public exchange discovery times out');
    AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    foreach(['removed','inactive','period','subscription'] as $change) {
        $changed=new Server($partialConfig,static function($sub,$resource,$body,$query)use($change){
            if($resource==='markets') {
                $response=catalog();
                if($change==='removed') { array_splice($response['markets'],1,1); }
                if($change==='inactive') { $response['markets'][1]['active']=false; }
                if($change==='period') { $response['markets'][1]['period']='30m'; }
                if($change==='subscription') { $response['markets'][1]['subscription_id']=uuid(22); }
                return $response;
            }
            if($resource==='market') { throw new ServerRequestFailed(429,1000); }
            return answer($sub,$resource,$body,$query);
        });
        $changedResult=AutomaticSetup::discover($partialConfig,$changed,'feed');
        check(count(array_filter($changedResult['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0
            && !in_array($partialRun,$partialStore->automaticIds(),true) && $partialStore->run($partialRun)===$savedPartial,
            'Authoritative '.$change.' change prevents retention during a transient discovery failure');
        AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    }
    $invalid=new Server($partialConfig,static function($sub,$resource,$body,$query)use($partialServer){
        $response=$partialServer->request($sub,$resource,$body,$query);
        if($resource==='market' && $sub===uuid(1)) { $response['market']['symbol']='ATOM/USDT'; }
        return $response;
    });
    $invalidResult=AutomaticSetup::discover($partialConfig,$invalid,'feed');
    check(count(array_filter($invalidResult['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0,
        'A permanent market identity mismatch is not hidden by retaining a saved run');
    AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    $unauthorized=AutomaticSetup::discover($partialConfig,$retryServer(403,uuid(1),'market'),'feed');
    check(count(array_filter($unauthorized['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0,
        'A nontransient API refusal does not retain a prior active run');
    $archived=AutomaticSetup::discover($partialConfig,$retryServer(429,uuid(1),'market'),'feed');
    check(count(array_filter($archived['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0
        && $partialStore->exists($partialRun) && $partialStore->run($partialRun)===$savedPartial,
        'Transient failure does not reactivate an archived run omitted from the active manifest');
    unlink($partialConfig->dataDir.'/paper/automatic-runs.json');
    $withoutManifest=AutomaticSetup::discover($partialConfig,$retryServer(429,uuid(1),'market'),'feed');
    check(count(array_filter($withoutManifest['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0,
        'A missing active manifest does not authorize fallback to historical automatic ledgers');
    AutomaticSetup::discover($partialConfig,$partialServer,'feed');
    $newConfig=new Config(['server_api_key_env'=>'TM4_DISCOVERY_KEY','paper_trading'=>['enabled'=>true],'data_dir'=>$dir.'/first-failure']);
    $firstFailure=AutomaticSetup::discover($newConfig,$retryServer(429,uuid(1),'market'),'feed');
    check(count(array_filter($firstFailure['plans'],fn($p)=>$p['source_exchange']==='bitso'))===0,
        'A first discovery failure does not invent a fallback paper run');
    $recovered=AutomaticSetup::discover($partialConfig,new Server($partialConfig,Closure::fromCallable('answer')),'feed');$recoveredByExchange=[];
    foreach($recovered['plans'] as $plan) { $recoveredByExchange[$plan['source_exchange']]=$plan; }
    check(count($recoveredByExchange['bitso']['markets'])===2 && $recoveredByExchange['bitso']['run_id']!==$partialRun
        && (new Store($partialConfig->dataDir.'/paper'))->exists($partialRun),
        'A newly ready peer creates a new exchange run without overwriting prior state');

    $custom=$store->run($bitso['run_id'])['config'];unset($custom['markets']['ATOM/USD']['intelligence']['subscription'],$custom['markets']['ATOM/USD']['intelligence']['model_id']);
    $resolved=IntelligenceSetup::resolve($custom,$server);
    check($resolved['markets']['ATOM/USD']['intelligence']['subscription']===uuid(1),'Custom configurations can also omit UUIDs');
    $bad=new Server($minimal,static function($sub,$resource,$body,$query){$a=answer($sub,$resource,$body,$query);if($resource==='replay/models'){$a['models']=[];}return $a;});
    check(rejects(fn()=>IntelligenceSetup::resolve($custom,$bad),'production model'),'Missing current models cause a clear wait condition rather than selection of an unrelated model');
    foreach (['holdout_failed'=>'later data','insufficient_action_history'=>'finalized Action labels',
        'insufficient_directional_evidence'=>'directional observations','no_eligible_k'=>'neighbor count','unexpected'=>'Wait for the Server'] as $reason=>$expected) {
        $waiting=new Server($minimal,static function($sub,$resource,$body,$query)use($reason){
            $response=answer($sub,$resource,$body,$query);
            if($resource==='replay/models'){
                $response['models']=[['family'=>'production','status'=>'abstaining','current'=>false,'model_id'=>uuid(199)]];
                $response['production_wait_reason']=$reason;
            }
            return $response;
        });
        check(rejects(fn()=>IntelligenceSetup::resolve($custom,$waiting),$expected),'Rejected model remains unavailable with diagnostic '.$reason);
    }
    $missingStatus=new Server($minimal,static function($sub,$resource,$body,$query){
        $response=answer($sub,$resource,$body,$query);
        if($resource==='replay/models') { foreach($response['models'] as &$model) { unset($model['status']); } unset($model); }
        return $response;
    });
    check(rejects(fn()=>IntelligenceSetup::resolve($custom,$missingStatus),'ready current production model'),
        'A current model with missing readiness status is not selected automatically');
    $ambiguousModels=new Server($minimal,static function($sub,$resource,$body,$query){
        $response=answer($sub,$resource,$body,$query);
        if($resource==='replay/models') { $response['models'][]=['model_id'=>uuid(199),'family'=>'production','current'=>true,'status'=>'ready']; }
        return $response;
    });
    check(rejects(fn()=>IntelligenceSetup::resolve($custom,$ambiguousModels),'No unique ready current production model'),
        'Multiple ready current production models remain an ambiguous wait condition');
    $oneReady=new Server($minimal,static function($sub,$resource,$body,$query){
        $response=answer($sub,$resource,$body,$query);
        if($resource==='replay/models') { $response['models'][]=['model_id'=>uuid(199),'family'=>'production','current'=>true,'status'=>'abstaining']; }
        return $response;
    });
    check(IntelligenceSetup::resolve($custom,$oneReady)['markets']['ATOM/USD']['intelligence']['model_id']===uuid(101),
        'Only a ready current production candidate participates in automatic selection');
    $explicitPins=$store->run($bitso['run_id'])['config'];
    check(IntelligenceSetup::resolve($explicitPins,new Server($minimal,static fn()=>throw new RuntimeException('Pinned models must not be rediscovered'))) === $explicitPins,
        'Explicit model pins remain immutable and do not trigger automatic readiness selection');
    $duplicate=new Server($minimal,static function($sub,$resource,$body,$query){$a=answer($sub,$resource,$body,$query);if($resource==='markets'){$copy=$a['markets'][0];$copy['subscription_id']=uuid(9);$a['markets'][]=$copy;}return $a;});
    check(rejects(fn()=>IntelligenceSetup::resolve($custom,$duplicate),'found 2'),'Ambiguous subscriptions are not guessed');
    $wrong=new Server($minimal,static function($sub,$resource,$body,$query){$a=answer($sub,$resource,$body,$query);if($resource==='replay/models'){$a['symbol']='ATOM/USDT';}return $a;});
    check(rejects(fn()=>IntelligenceSetup::resolve($custom,$wrong),'discovery response'),'Exact pair validation rejects USD versus USDT mismatches');
    $store->create('custom-auto',$custom);$pinned=$store->resolve('custom-auto',fn($c)=>IntelligenceSetup::resolve($c,$server));
    check($store->resolve('custom-auto',fn()=>throw new RuntimeException('No rediscovery'))===$pinned,'Resolved UUIDs remain pinned for consistent run restarts');
    $rules=feed('bitso')->market('ATOM/USD');$rules['precision']=['price'=>2,'amount'=>3];
    check(MarketRules::from($rules,\ccxt\DECIMAL_PLACES)['tick_size']==='0.01','Decimal-place precision converts to a fixed step');
    check(rejects(fn()=>MarketRules::from($rules,\ccxt\SIGNIFICANT_DIGITS),'precision'),'Unsupported variable precision is not fabricated');
    $feeConfig=$store->run($bitso['run_id'])['config'];$feeConfig['markets']=['ATOM/USD'=>$market];$feeConfig['submission_delay_ms']=0;
    $engine=new \Trademinator\Client\M4\Engine($feeConfig);$sequence=0;
    $apply=static function(array $event)use($engine,&$sequence):void{$event['id']='fee-'.++$sequence;$event['symbol']='ATOM/USD';$engine->apply($event);};
    $apply(['type'=>'book','time_ms'=>1000,'bids'=>[['9','10']],'asks'=>[['10','10']]]);
    $apply(['type'=>'evaluate','time_ms'=>1000,'action'=>'buy','q3bar'=>'1','expires_at_ms'=>2000]);
    $apply(['type'=>'book','time_ms'=>2000,'bids'=>[['20','10']],'asks'=>[['21','10']]]);
    $apply(['type'=>'evaluate','time_ms'=>2000,'action'=>'sell','expires_at_ms'=>3000]);
    check(count($engine->state['fills'])===2 && $engine->state['fills'][1]['fee']['currency']==='USD','Received-asset fees switch correctly from base on BUY to quote on SELL');
    check(bccomp($engine->state['fills'][1]['realized_profit'],'9.92008',20)===0,'Side-dependent fee accounting preserves independently calculated realized profit');
    $limitedBuy=static function(array $limits)use($feeConfig):array {
        $c=$feeConfig;$c['markets']['ATOM/USD']=array_replace($c['markets']['ATOM/USD'],$limits);
        $e=new \Trademinator\Client\M4\Engine($c);
        $e->apply(['id'=>'limits-book','symbol'=>'ATOM/USD','type'=>'book','time_ms'=>1000,'bids'=>[['9','10']],'asks'=>[['10','10']]]);
        $e->apply(['id'=>'limits-buy','symbol'=>'ATOM/USD','type'=>'evaluate','time_ms'=>1000,'action'=>'buy','q3bar'=>'5','expires_at_ms'=>2000]);
        return $e->state;
    };
    $limited=$limitedBuy(['maximum_amount'=>'0.7','maximum_cost'=>'5']);
    check(bccomp($limited['orders']['order-1']['quantity'],'0.5',24)===0,'Published maximum order cost caps paper order size');
    $limited=$limitedBuy(['maximum_amount'=>'0.3','maximum_cost'=>'5']);
    check(bccomp($limited['orders']['order-1']['quantity'],'0.3',24)===0,'Published maximum amount applies when it is the tighter limit');
    check($limitedBuy(['maximum_price'=>'9'])['orders']===[],'Out-of-range prices cannot create a paper order');

    $events=[];$runtime=new Runtime($minimal,static function($level,$name,$context,$message)use(&$events){$events[]=$name;},[PHP_BINARY,__FILE__,'--worker']);
    $deadline=microtime(true)+6;
    do {
        $runtime->tick();$status=$runtime->status();$ready=count($status['runs']??[])===2 && count(array_filter($status['runs'],fn($s)=>$s['state']==='running'))===2;
        if($ready && count($store->run($bitso['run_id'])['state']['fills'])>=2){break;}usleep(20000);
    }while(microtime(true)<$deadline);
    check($ready,'Ordinary daemon supervisor discovers and starts both exchange paper workers');
    $state=$store->run($bitso['run_id'])['state'];
    check(count($state['fills'])===2,'Both discovered pairs reach actual paper fills with fixture data');
    check($state['fills'][0]['fee']['currency']==='ATOM','Automatic received-asset fee rule charges BUY fees in the acquired asset');
    // M4.5: setup warning deduplication is operational and requires no network.
    $setupEvents = [];
    $warningRuntime = new Runtime($minimal, static function($level,$name,$context,$message)use(&$setupEvents): void {
        $setupEvents[] = ['level'=>$level, 'name'=>$name, 'context'=>$context];
    });
    $reportSetup = new ReflectionMethod(Runtime::class, 'reportSetupWarnings');
    $setupWarning = ['exchange'=>'bitso','symbol'=>'XRP/USD','period'=>'15m','reason'=>'fixture model missing'];
    $reportSetup->invoke($warningRuntime, [$setupWarning]);
    $reportSetup->invoke($warningRuntime, [$setupWarning, $setupWarning]);
    check(count(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_waiting'))===1,
        'Identical setup warnings are emitted once across refreshes and within a snapshot');
    $setupState = new ReflectionProperty(Runtime::class, 'setupWaiting');
    $tracked = $setupState->getValue($warningRuntime);
    $key = array_key_first($tracked);
    $tracked[$key]['last_logged_at'] = microtime(true)-3601;
    $tracked[$key]['suppressed'] = 7;
    $setupState->setValue($warningRuntime, $tracked);
    $reportSetup->invoke($warningRuntime, [$setupWarning]);
    $reminders = array_values(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_waiting'));
    check(count($reminders)===2 && ($reminders[1]['context']['suppressed_repeats']??null)===7,
        'An unchanged setup warning emits a periodic reminder with its suppressed repeat count');
    $changedWarning = [...$setupWarning, 'reason'=>'fixture model published but not ready'];
    $reportSetup->invoke($warningRuntime, [$changedWarning]);
    check(count(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_waiting'))===3
        && count(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_resolved'))===1,
        'A changed setup warning is reported immediately and the old signature resolves');
    $reportSetup->invoke($warningRuntime, []);
    check(count(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_resolved'))===2,
        'Successful discovery with no warnings reports resolution');
    $reportSetup->invoke($warningRuntime, [$setupWarning]);
    check(count(array_filter($setupEvents, fn($e)=>$e['name']==='paper_setup_waiting'))===4,
        'A warning recurring after resolution is logged immediately');
    $warningRuntime->close();
    check(in_array('paper_evaluated',$events,true),'Automatically discovered paper activity reaches daemon output');
    $modeFile=$dir.'/discovery-mode';putenv('TM4_DISCOVERY_MODE_FILE='.$modeFile);file_put_contents($modeFile,'unavailable');
    $nextDiscovery=new ReflectionProperty(Runtime::class,'nextDiscovery');$nextDiscovery->setValue($runtime,0.0);
    $deadline=microtime(true)+6;
    // The worker publishes its error before exiting. Wait until the supervisor
    // handles that exit; only then is the retry deadline scheduled.
    do {$runtime->tick();$status=$runtime->status();if(isset($status['error']) && in_array('paper_discovery_failed',$events,true)){break;}usleep(20000);}while(microtime(true)<$deadline);
    check(str_contains($status['error']??'','temporarily unavailable') && count(array_filter($status['runs'],fn($s)=>$s['state']==='running'))===2,'A discovery outage preserves existing paper workers and reports the failure');
    check(!in_array('paper_worker_failed',$events,true) && in_array('paper_discovery_failed',$events,true),
        'Failed automatic discovery is not misreported as a failed live paper worker');
    check($nextDiscovery->getValue($runtime)>microtime(true),'Failed discovery schedules an automatic retry');
    file_put_contents($modeFile,'');$nextDiscovery->setValue($runtime,0.0);$deadline=microtime(true)+6;
    do {$runtime->tick();$status=$runtime->status();if(($status['state']??null)==='running' && $nextDiscovery->getValue($runtime)>microtime(true)){break;}usleep(20000);}while(microtime(true)<$deadline);
    check($status['state']==='running' && !isset($status['error']) && count($status['runs'])===2,'Discovery recovers automatically without retaining a stale failure');
    check(count($store->run($bitso['run_id'])['state']['fills'])===2,'Discovery refresh retains the same paper account without duplicate fills or a balance reset');
    $runtime->close();$saved=$store->run($bitso['run_id']);usleep(100000);
    check($store->run($bitso['run_id'])===$saved,'Daemon shutdown stops all discovered writers');

    $partialRuntimeConfig=new Config(['server_api_key_env'=>'TM4_DISCOVERY_KEY','paper_trading'=>['enabled'=>true],'data_dir'=>$dir.'/partial-runtime']);
    $runtimeEvents=[];file_put_contents($modeFile,'partial');
    $runtime=new Runtime($partialRuntimeConfig,static function($level,$name,$context,$message)use(&$runtimeEvents){$runtimeEvents[]=['name'=>$name,'context'=>$context];},[PHP_BINARY,__FILE__,'--worker']);
    $deadline=microtime(true)+6;
    do {
        $runtime->tick();$status=$runtime->status();
        $ready=count($status['runs']??[])===2 && count(array_filter($status['runs'],fn($s)=>$s['state']==='running'))===2;
        if($ready){break;}usleep(20000);
    }while(microtime(true)<$deadline);
    check($ready,'Supervisor starts the available partial exchange plan while its peer waits');
    $activeBitso=array_values(array_filter(array_keys($status['runs']),fn($id)=>str_starts_with($id,'auto-bitso-')))[0];
    $runtimeStore=new Store($partialRuntimeConfig->dataDir.'/paper');$beforeRefresh=$runtimeStore->run($activeBitso);
    $startsBefore=count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_resumed' && ($e['context']['paper_run_id']??null)===$activeBitso));
    file_put_contents($modeFile,'partial-rate-limited');$nextDiscovery->setValue($runtime,0.0);$deadline=microtime(true)+6;
    do {
        $runtime->tick();$status=$runtime->status();
        $retentionLogged=count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_setup_waiting' && ($e['context']['retained_run_id']??null)===$activeBitso))>0;
        if($retentionLogged && $nextDiscovery->getValue($runtime)>microtime(true)
            && $runtimeStore->run($activeBitso)['state']['sequence']>$beforeRefresh['state']['sequence']){break;}usleep(20000);
    }while(microtime(true)<$deadline);
    check($retentionLogged && ($status['runs'][$activeBitso]['state']??null)==='running'
        && in_array($activeBitso,$runtimeStore->automaticIds(),true)
        && count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_resumed' && ($e['context']['paper_run_id']??null)===$activeBitso))===$startsBefore,
        'An exchange discovery rate limit keeps the existing worker running without a restart');
    $afterRefresh=$runtimeStore->run($activeBitso);
    check($afterRefresh['config']===$beforeRefresh['config'] && $afterRefresh['state']['sequence']>$beforeRefresh['state']['sequence'],
        'The retained partial worker keeps processing its original immutable ledger');
    $beforeNetworkRefresh=$runtimeStore->run($activeBitso);
    $retentionsBefore=count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_setup_waiting' && ($e['context']['retained_run_id']??null)===$activeBitso));
    file_put_contents($modeFile,'partial-feed-timeout');$nextDiscovery->setValue($runtime,0.0);$deadline=microtime(true)+6;
    do {
        $runtime->tick();$status=$runtime->status();
        $networkRetentionLogged=count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_setup_waiting' && ($e['context']['retained_run_id']??null)===$activeBitso))>$retentionsBefore;
        if($networkRetentionLogged && $nextDiscovery->getValue($runtime)>microtime(true)
            && $runtimeStore->run($activeBitso)['state']['sequence']>$beforeNetworkRefresh['state']['sequence']){break;}usleep(20000);
    }while(microtime(true)<$deadline);
    $afterNetworkRefresh=$runtimeStore->run($activeBitso);
    check($networkRetentionLogged && ($status['runs'][$activeBitso]['state']??null)==='running'
        && in_array($activeBitso,$runtimeStore->automaticIds(),true)
        && count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_resumed' && ($e['context']['paper_run_id']??null)===$activeBitso))===$startsBefore
        && $afterNetworkRefresh['config']===$beforeNetworkRefresh['config']
        && $afterNetworkRefresh['state']['sequence']>$beforeNetworkRefresh['state']['sequence'],
        'A public exchange discovery timeout preserves the running worker and original ledger without a restart');
    file_put_contents($modeFile,'partial-inactive');$nextDiscovery->setValue($runtime,0.0);$deadline=microtime(true)+6;
    do {
        $runtime->tick();$status=$runtime->status();
        if($nextDiscovery->getValue($runtime)>microtime(true) && !isset($status['runs'][$activeBitso])){break;}usleep(20000);
    }while(microtime(true)<$deadline);
    check(!isset($status['runs'][$activeBitso]) && !in_array($activeBitso,$runtimeStore->automaticIds(),true),
        'An authoritative unsubscribe still removes and stops the previously retained worker');
    check(count(array_filter($runtimeEvents,fn($e)=>$e['name']==='paper_worker_retired'
        && ($e['context']['paper_run_id']??null)===$activeBitso
        && ($e['context']['reason']??null)==='absent_from_discovery_plan'))===1,
        'A worker retirement is logged with the exact reason and run ID');
    $removedState=$runtimeStore->run($activeBitso);usleep(100000);
    check($runtimeStore->run($activeBitso)===$removedState,'An unsubscribed partial run has no continuing writer');
    $runtime->close();file_put_contents($modeFile,'');
    $file=$dir.'/config.json';file_put_contents($file,json_encode($minimal->toArray()));
    $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/client.php','paper-report','--config='.$file],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $out=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    check(proc_close($process)===0 && count(json_decode($out,true)['runs']??[])===2,'paper-report uses the same credentials-only config without a run UUID');
    echo json_encode(['suite'=>'m4-automatic-discovery','checks'=>$checks,'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    $runtime?->close();if($before===false){putenv('TM4_DISCOVERY_KEY');}else{putenv('TM4_DISCOVERY_KEY='.$before);}
    if($beforeMode===false){putenv('TM4_DISCOVERY_MODE_FILE');}else{putenv('TM4_DISCOVERY_MODE_FILE='.$beforeMode);}
    unset($runtimeStore,$partialStore,$store,$db,$legacy);
    gc_collect_cycles();
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir()&&!$file->isLink()){rmdir($file->getPathname());}else{unlink($file->getPathname());}}rmdir($dir);
}
