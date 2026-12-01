<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M4\{AutomaticSetup,Server,Settings,Store};
$checks=0;
function verdict(bool $ok,string $message):void {
    global $checks;
    if(!$ok) { throw new RuntimeException($message); }
    $checks++;echo 'PASS '.$message.PHP_EOL;
}
$dir=sys_get_temp_dir().'/m4-crypto-retention-'.bin2hex(random_bytes(5));
$key=getenv('TM4_CRYPTO_RETENTION_FIXTURE_KEY');
putenv('TM4_CRYPTO_RETENTION_FIXTURE_KEY=test-key');
try {
    $config=new Config(['data_dir'=>$dir,'server_api_key_env'=>'TM4_CRYPTO_RETENTION_FIXTURE_KEY',
        'paper_trading'=>['enabled'=>true]]);
    $store=new Store($dir.'/paper');
    $sub1='00000000-0000-4000-8000-000000000001';
    $sub2='00000000-0000-4000-8000-000000000002';
    $name='cryptocom';
    $run='auto-'.$name.'-'.substr(hash('sha256',$sub1.'|BTC/USD|4h'),0,16);
    $settings=Settings::validate(['account'=>'paper-cryptocom',
        'source_exchange'=>$name,'execution_exchange'=>$name,
        'reporting_currency'=>'USD','balances'=>['USD'=>'1000','BTC'=>'0'],
        'markets'=>['BTC/USD'=>['tick_size'=>'0.01','amount_step'=>'0.00001',
            'minimum_amount'=>'0.001','minimum_cost'=>'1','period_ms'=>14400000,
            'evaluation_ms'=>4800000,'intelligence'=>['subscription'=>$sub1,
            'period'=>'4h','model_id'=>'00000000-0000-4000-8000-000000000003']]]]);
    $store->create($run,$settings);
    $manifest=$dir.'/paper/automatic-runs.json';
    $restore=static fn()=>Paths::atomicJson($manifest,['runs'=>[$run]]);
    $restore();
    $catalog=static function(bool $approved=true)use($sub1,$sub2):array {
        return ['api_version'=>1,'markets'=>[
            ['subscription_id'=>$sub1,'active'=>$approved,
                'exchange'=>['class'=>'cryptocom','name'=>'Crypto.com'],
                'symbol'=>'BTC/USD','period'=>'4h'],
            ['subscription_id'=>$sub2,'active'=>true,
                'exchange'=>['class'=>'cryptocom','name'=>'Crypto.com'],
                'symbol'=>'XRP/USD','period'=>'5m'],
        ]];
    };
    $server=static fn(bool $approved=true)=>new Server($config,
        static function($subscription,$resource)use($catalog,$approved):array {
            if($resource==='markets') { return $catalog($approved); }
            if($resource==='risk-factor') {return ['api_version'=>1,'risk_factor'=>'0.3','source'=>'questionnaire','algorithm_version'=>'questionnaire-risk-v1'];}
            throw new RuntimeException('Unexpected network operation');
        });
    $feed=static fn()=>throw new \ccxt\ExchangeError('cryptocom ');
    $retained=AutomaticSetup::discover($config,$server(),$feed);
    verdict(count($retained['plans'])===1 && $retained['plans'][0]['run_id']===$run
        && $store->automaticIds()===[$run],
        'Ambiguous public metadata failure retains the authorized existing plan');
    verdict(($retained['warnings'][0]['phase']??null)==='public_metadata'
        && ($retained['warnings'][0]['classification']??null)==='ambiguous_public_metadata'
        && ($retained['warnings'][0]['exception_class']??null)===\ccxt\ExchangeError::class,
        'Ambiguous exception is reported with phase and class');
    $first=$store->run($run);
    verdict($first['state']['sequence']===0,
        'Discovery does not mutate the existing financial ledger');
    $restore();
    $revoked=AutomaticSetup::discover($config,$server(false),$feed);
    verdict($revoked['plans']===[] && !in_array($run,$store->automaticIds(),true),
        'Revoked BTC subscription cannot retain the previous plan');
    $restore();
    $permanent=AutomaticSetup::discover($config,$server(),
        static fn()=>throw new \ccxt\ExchangeError('Invalid market identity'));
    verdict($permanent['plans']===[] && count($permanent['warnings'])===1,
        'Explicit metadata identity error cannot be silently retained');
    $restore();
    unlink($manifest);
    $historical=AutomaticSetup::discover($config,$server(),$feed);
    verdict($historical['plans']===[] && $store->run($run)===$first,
        'Missing active manifest cannot revive a historical run');
    echo json_encode(['suite'=>'m4-crypto-retention','checks'=>$checks,'status'=>'passed',
        'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    if($key===false) {putenv('TM4_CRYPTO_RETENTION_FIXTURE_KEY');}
    else {putenv('TM4_CRYPTO_RETENTION_FIXTURE_KEY='.$key);}
}
