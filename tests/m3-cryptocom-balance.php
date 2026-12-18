<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use React\Promise\Deferred;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{CryptocomBalance,FinancialGeneration,Runtime,Settings};

function verifyBalance(bool $ok,string $label):void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

// Exercise the installed CCXT parser without opening a socket.
$parser=new ccxt\pro\cryptocom(['number'=>'strval','newUpdates'=>true]);
$client=new class extends ccxt\pro\Client {
    public array $latest=[];
    public function __construct() {}
    public function resolve($result,$message_hash) { $this->latest=$result; }
};
$message=static function(string $quantity='100',string $held='0',string $valuation='100')use($parser,$client):array {
    $parser->handle_balance($client,['subscription'=>'user.balance','data'=>[[
        'total_borrow'=>'0','position_balances'=>[['instrument_name'=>'USD','quantity'=>$quantity,
            'reserved_qty'=>$held,'market_value'=>$valuation]]]]]);
    return $client->latest;
};
$first=$message();
$same=$message('100.000','0.0000','101.77');
$units=CryptocomBalance::units($first);
verifyBalance($units!==null && $units===CryptocomBalance::units($same),'CCXT valuation and decimal padding do not change spot units');
$partial=$first;unset($partial['used']);
$borrowed=$first;$borrowed['info'][0]['total_borrow']='1';
$extra=$first;$extra['total']['ETH']='1';
$conflict=$first;$conflict['info'][0]['position_balances'][0]['quantity']='99';
foreach ([$partial,$borrowed,$extra,$conflict,[],null] as $bad) {
    verifyBalance(CryptocomBalance::units($bad)===null,'Unverifiable payload cannot qualify as an unchanged spot wallet');
}

final class BalanceStreamFixture {
    public Deferred $pending;
    public Deferred $event;
    public function __construct(private bool $stream) { $this->pending=new Deferred(); }
    public function wsCapabilities():array { return $this->stream?['balance']:[]; }
    public function watch(string $channel,?string $symbol):object {
        $this->event=new Deferred();return $this->event->promise();
    }
    public function snapshot(array $context):object { return $this->pending->promise(); }
    public function resetWebSocket():void {}
    public function resetRest():void {}
    public function close():void {}
}
$db=new Database(':memory:');$ledger=new Ledger($db);
$ndax=$ledger->createAccount('ndax','History');
$crypto=$ledger->createAccount('cryptocom','Spot',null,['USD'=>'100']);
$settings=Settings::validate(['accounts'=>array_map(fn($id)=>['account_id'=>$id,'history_since_ms'=>0,
    'api_key_env'=>'FIXTURE_KEY','secret_env'=>'FIXTURE_SECRET'],[$ndax,$crypto])]);
$history=new BalanceStreamFixture(false);$stream=new BalanceStreamFixture(true);
$runtime=new Runtime($db,$settings,fn($exchange)=>$exchange==='ndax'?$history:$stream);
$now=(int)floor(microtime(true)*1000);
$batch=['complete'=>true,'since_ms'=>0,'started_at_ms'=>$now,'at_ms'=>$now+500,'orders'=>[],'trades'=>[],
    'operations'=>[],'balances'=>[],'prices'=>[],'markets'=>[]];
$runtime->tick($now,true);
$stream->event->resolve($first);
$runtime->tick($now+1000);
$generation=FinancialGeneration::snapshot($db);
for ($i=0;$i<405;++$i) {
    $stream->event->resolve($same);
    $runtime->tick($now+2000+$i*100,true);
}
$status=$runtime->status()['accounts'][$crypto];
verifyBalance($status['balance_events']['repeated']===405 && $status['event_sequence']===1
    && $generation===FinancialGeneration::snapshot($db),'405 repeated balance notifications preserve the financial generation');
$history->pending->resolve($batch);
verifyBalance($runtime->status()['accounts'][$ndax]['rest_ok'],'NDAX can finish its pending history read during repeated Crypto.com valuations');
$runtime->tick($now+50000);
$stream->event->resolve($same);
$batch['balances']=$units;
$stream->pending->resolve($batch);
verifyBalance($runtime->status()['accounts'][$crypto]['rest_ok'],'Crypto.com completes its own authoritative reconciliation');
$runtime->tick($now+51000,true);
$stream->event->resolve($message('100','1'));
$status=$runtime->status()['accounts'][$crypto];
verifyBalance(!$status['rest_ok'] && $status['balance_events']['changed']===1
    && !$ledger->accountState($crypto)['reconciled'],'Reservation changes invalidate readiness even when totals match');
$runtime->tick($now+52000,true);
$stream->event->resolve($message('100.000000000000000001','1'));
verifyBalance($runtime->status()['accounts'][$crypto]['balance_events']['changed']===2,'Small exact quantity changes are preserved');
$runtime->tick($now+53000,true);
$stream->event->resolve($partial);
$runtime->tick($now+54000,true);
$stream->event->resolve($message('100.000000000000000001','1'));
$status=$runtime->status()['accounts'][$crypto];
verifyBalance($status['balance_events']['unverified']===1 && $status['balance_events']['initial']===2
    && $status['event_sequence']===5,'Incomplete updates clear the comparison baseline');
$runtime->tick($now+55000,true);
$stream->event->reject(new RuntimeException('Offline fixture'));
$runtime->tick($now+100000,true);
$stream->event->resolve($message('100.000000000000000001','1'));
verifyBalance($runtime->status()['accounts'][$crypto]['balance_events']['initial']===3,'Reconnect requires fresh initial evidence');
$runtime->close();

// The first real-world probe received a one-row account with no position rows
// and no unified fields. Use a fresh parser because CCXT retains prior currencies.
$emptyParser=new ccxt\pro\cryptocom(['number'=>'strval','newUpdates'=>true]);
$notice=static function(array $extra=[])use($emptyParser,$client):array {
    $emptyParser->handle_balance($client,['subscription'=>'user.balance','data'=>[$extra+[
        'position_balances'=>[],'total_borrow'=>'0','has_risk'=>false,'is_liquidating'=>false]]]);
    return $client->latest;
};
$empty=$notice();
verifyBalance(array_keys($empty)===['info'] && CryptocomBalance::units($empty)===null
    && CryptocomBalance::emptyFingerprint($empty)!==null,'Actual CCXT empty notification is never a wallet balance');
foreach ([$empty+['total'=>[]],$empty+['USD'=>[]],$notice(['has_risk'=>true]),$notice(['total_borrow'=>'1']),
    $notice(['is_liquidating'=>true]),['info'=>[[]]],['info'=>[[],[]]],$partial,$first] as $bad) {
    verifyBalance(CryptocomBalance::emptyFingerprint($bad)===null,'Only clean info-only empty notices may coalesce');
}
$db=new Database(':memory:');$ledger=new Ledger($db);
$ndax=$ledger->createAccount('ndax','Long snapshot');
$crypto=$ledger->createAccount('cryptocom','No positions');
$settings=Settings::validate(['accounts'=>array_map(fn($id)=>['account_id'=>$id,'history_since_ms'=>0,
    'api_key_env'=>'FIXTURE_KEY','secret_env'=>'FIXTURE_SECRET'],[$ndax,$crypto])]);
$history=new BalanceStreamFixture(false);$stream=new BalanceStreamFixture(true);
$runtime=new Runtime($db,$settings,fn($exchange)=>$exchange==='ndax'?$history:$stream);
$now=(int)floor(microtime(true)*1000);
$runtime->tick($now,true);
$stream->event->resolve($empty);
$runtime->tick($now+1000);
$generation=FinancialGeneration::snapshot($db);
for ($i=1;$i<507;++$i) {
    $stream->event->resolve($notice(['timestamp'=>$now+$i]));
    $runtime->tick($now+2000+$i*100,true);
}
$status=$runtime->status()['accounts'][$crypto];
verifyBalance($status['event_sequence']===1 && $status['balance_events']['empty_notice']===1
    && $status['balance_events']['empty_repeated']===506 && $status['balance_events']['unverified']===0
    && !$status['rest_ok'] && $status['at_ms']===null && $generation===FinancialGeneration::snapshot($db),
    '507 empty notifications invalidate once and never grant readiness');
$batch['balances']=[];
$history->pending->resolve($batch);
verifyBalance($runtime->status()['accounts'][$ndax]['rest_ok'],'Empty repeats allow NDAX to finish its history read');
$runtime->tick($now+54000);
$stream->event->resolve($empty);
$stream->pending->resolve($batch);
$status=$runtime->status()['accounts'][$crypto];
verifyBalance($status['rest_ok'],'Crypto.com still requires an independent complete REST snapshot');
$runtime->tick($now+55000,true);
$stream->event->resolve($empty);
$after=$runtime->status()['accounts'][$crypto];
verifyBalance($after['rest_ok'] && $after['at_ms']===$status['at_ms'] && $after['event_sequence']===1,
    'Empty repeat does not refresh or invalidate a confirmed empty REST wallet');
$runtime->tick($now+56000,true);
$stream->event->resolve($notice(['total_cash_balance'=>'1']));
verifyBalance(!$runtime->status()['accounts'][$crypto]['rest_ok'],'Changed account evidence breaks the empty streak');
$runtime->tick($now+57000,true);
$stream->event->resolve($first);
$runtime->tick($now+58000,true);
$stream->event->resolve($empty);
verifyBalance($runtime->status()['accounts'][$crypto]['event_sequence']===4,'Both transitions between empty and funded invalidate');
$runtime->tick($now+59000,true);
$stream->event->resolve($partial);
$runtime->tick($now+60000,true);
$stream->event->resolve($empty);
verifyBalance($runtime->status()['accounts'][$crypto]['event_sequence']===6,'Malformed payload cannot bridge empty streaks');
$runtime->close();

// A funded REST wallet wins over empty notifications, including a previously seen one.
$db=new Database(':memory:');$ledger=new Ledger($db);
$crypto=$ledger->createAccount('cryptocom','Funded wallet',null,['USD'=>'100']);
$settings=Settings::validate(['accounts'=>[['account_id'=>$crypto,'history_since_ms'=>0,
    'api_key_env'=>'FIXTURE_KEY','secret_env'=>'FIXTURE_SECRET']]]);
$stream=new BalanceStreamFixture(true);
$runtime=new Runtime($db,$settings,fn()=>$stream);
$now=(int)floor(microtime(true)*1000);
$runtime->tick($now,true);
$stream->event->resolve($empty);
$runtime->tick($now+1000);
$batch['balances']=$units;
$stream->pending->resolve($batch);
$funded=$runtime->status()['accounts'][$crypto];
verifyBalance($funded['rest_ok'] && $funded['balances']===$units,'REST can independently confirm a funded account');
$stream->event->resolve($empty);
$after=$runtime->status()['accounts'][$crypto];
verifyBalance(!$after['rest_ok'] && $after['balances']===$units && $after['balance_events']['empty_notice']===2,
    'An empty frame after funded REST requires confirmation and never erases holdings');
$runtime->close();
