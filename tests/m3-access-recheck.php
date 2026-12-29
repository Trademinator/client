<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use React\Promise\Deferred;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Runtime,Settings,FinancialLease};
use function React\Promise\resolve;
use function React\Promise\reject;

$checks=0;
function accessCheck(bool $ok,string $label):void {
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    ++$checks;echo "PASS $label\n";
}
function accessRefuse(callable $f,string $code):void {
    try { $f(); } catch (RuntimeException $e) { accessCheck($e->getMessage()===$code,'Access retry rejected: '.$code);return; }
    throw new RuntimeException('Expected '.$code);
}
final class AccessReader {
    public int $calls=0,$closes=0;
    public array $batches=[],$watches=[];
    public bool $watch=false;
    public Deferred $wallet;
    public function __construct() { $this->wallet=new Deferred; }
    public function wsCapabilities():array { return $this->watch?['balance','orders','ticker']:[]; }
    public function watch($channel,$symbol):object { $d=new Deferred;$this->watches[$channel]=$d;return $d->promise(); }
    public function wallet():object { return $this->wallet->promise(); }
    public function snapshot($context):object {
        ++$this->calls;$batch=array_shift($this->batches);
        return $batch instanceof Deferred?$batch->promise():($batch instanceof Throwable?reject($batch):resolve($batch));
    }
    public function resetRest():void {}
    public function resetWebSocket():void {}
    public function close():void { ++$this->closes; }
}

$db=new Database(':memory:');$ledger=new Ledger($db);
$id=$ledger->createAccount('cryptocom','Blocked',null,['USD'=>'100']);
$peer=$ledger->createAccount('kraken','Unaffected',null,['USD'=>'100']);
$market=$ledger->registerMarket($id,'BTC/USD','BTC','USD');
$peerMarket=$ledger->registerMarket($peer,'BTC/USD','BTC','USD');
$db->pdo()->exec("UPDATE markets SET state='ACTIVE'");
$settings=Settings::validate(['accounts'=>array_map(fn($id)=>['account_id'=>$id,
    'api_key_env'=>'OFFLINE_KEY','secret_env'=>'OFFLINE_SECRET','history_since_ms'=>0],[$id,$peer])]);
$now=(int)floor(microtime(true)*1000);
$good=['at_ms'=>$now,'since_ms'=>0,'complete'=>true,'orders'=>[],'trades'=>[],'operations'=>[],
    'prices'=>[],'balances'=>['USD'=>['total'=>'100','free'=>'100','used'=>'0']]];
$old=new AccessReader;$old->watch=true;
$old->batches=[new ccxt\AuthenticationError('SECRET_OLD_IP')];
$next=new AccessReader;$pending=new Deferred;$next->batches=[$pending];
$other=new AccessReader;$other->batches=[$good];
$factoryCalls=[];$readers=[$id=>[$old,$next],$peer=>[$other]];
$runtime=new Runtime($db,$settings,function($exchange,$s,$a)use(&$readers,&$factoryCalls) {
    $factoryCalls[]=$a['account_id'];return array_shift($readers[$a['account_id']]);
});
$runtime->tick($now);
accessCheck($runtime->status()['accounts'][$id]['state']==='AUTH_BLOCKED','Initial authentication failure blocks the account');
accessCheck($runtime->ready($peerMarket)['ready'],'Peer starts normally');
$request=['account'=>$id,'action'=>'recheck_access','confirm'=>true];
$call=fn($args)=>$runtime->reviews('reviews.action',$args);
accessRefuse(fn()=>$call(['confirm'=>false]+$request),'confirmation_required');
accessRefuse(fn()=>$call(['account'=>'unknown']+$request),'review_unavailable');
accessRefuse(fn()=>$call(['account'=>$peer]+$request),'review_unavailable');
accessRefuse(fn()=>$call(['action'=>'refresh']+$request),'review_unavailable');
// A snapshot or weekly audit still in flight must finish before its reader can be replaced.
foreach (['tasks','audits'] as $field) {
    $property=new ReflectionProperty($runtime,$field);$property->setValue($runtime,[$id=>true]);
    accessRefuse(fn()=>$call($request),'review_busy');$property->setValue($runtime,[]);
}
$held=FinancialLease::acquire($db,[$id]);
accessRefuse(fn()=>$call($request),'review_busy');$held->close();
// Model a wallet request already in flight when the original auth failure arrived.
$poll=new ReflectionMethod($runtime,'poll');$poll->invoke($runtime,$id,$now);
$before=$runtime->status()['accounts'][$peer];$peerRevision=$db->revision($peer);
accessCheck($call($request)===['scheduled'=>true,'state'=>'RECONCILING'],'Recheck schedules only the selected account');
accessCheck($factoryCalls===[$id,$peer,$id] && $old->closes===1 && $other->closes===0,'Only the failed reader is replaced');
accessCheck($runtime->status()['accounts'][$peer]===$before && $db->revision($peer)===$peerRevision,'Peer state and ledger revision are unchanged');
accessCheck(!$runtime->ready($market)['ready'] && $runtime->status()['accounts'][$id]['cursor_ms']===null,'Recheck never grants readiness and requires full reconciliation');
accessRefuse(fn()=>$call($request),'review_unavailable');
$poll->invoke($runtime,$id,$now);
$polls=new ReflectionProperty($runtime,'polls');
$newPoll=$polls->getValue($runtime)[$id];
$old->wallet->reject(new ccxt\PermissionDenied('SECRET_RETIRED_WALLET'));
$old->watches['orders']->reject(new ccxt\PermissionDenied('SECRET_RETIRED_SOCKET'));
$old->watches['balance']->resolve(['USD'=>['total'=>'999']]);
$old->watches['ticker']->resolve(['symbol'=>'BTC/USD','last'=>'999','timestamp'=>$now]);
accessCheck($runtime->status()['accounts'][$id]['state']==='RECONCILING'
    && $polls->getValue($runtime)[$id]===$newPoll
    && $runtime->status()['accounts'][$id]['quotes']===[], 'Retired wallet and WebSocket callbacks cannot corrupt the replacement');
$runtime->tick($now+1);
accessCheck($next->calls===1 && $other->calls===1 && !$runtime->ready($market)['ready'],'Only the selected account starts a new capture; pending reads remain blocked');
$pending->resolve($good);
accessCheck($runtime->ready($market)['ready'],'Fresh authoritative reconciliation can restore readiness');
$next->wallet->reject(new ccxt\PermissionDenied('SECRET_CURRENT_PERMISSION'));
accessCheck($runtime->status()['accounts'][$id]['state']==='AUTH_BLOCKED' && !$runtime->ready($market)['ready'],'Current connection permission rejection still blocks trading');
accessRefuse(fn()=>$call($request),'review_busy');
accessCheck($runtime->reviews('reviews.account',['account'=>$id])['access_recheck_wait_ms']>0,'Cooldown is visible to the UI');
accessCheck(!str_contains(json_encode($runtime->status()),'SECRET_'),'Diagnostics never expose raw authentication responses');
$runtime->close();

// Initialization can fail before a reader exists. Retry still uses the configured credential bindings.
foreach ([true,false] as $recover) {
    $attempts=0;$reader=new AccessReader;$reader->batches=[$good];
    $single=$settings;$single['accounts']=[$settings['accounts'][0]];
    $runtime=new Runtime($db,$single,function($e,$s,$a)use(&$attempts,$recover,$reader,$single) {
        accessCheck($a===$single['accounts'][0],'Configured credential bindings are preserved');
        if (++$attempts===1 || !$recover) { throw new ccxt\AuthenticationError('SECRET_MISSING_KEY'); }
        return $reader;
    });
    $result=$runtime->reviews('reviews.action',$request);
    accessCheck($result['scheduled']===$recover && !$runtime->ready($market)['ready'],'Initialization retry remains fail closed');
    if ($recover) {
        $runtime->tick($now);
        accessCheck($runtime->ready($market)['ready'],'Corrected initialization completes normal reconciliation');
    } else {
        $runtime->tick($now+600000);
        accessCheck($attempts===2 && $runtime->status()['accounts'][$id]['state']==='AUTH_BLOCKED','Rejected credentials do not trigger automatic retry storms');
        accessRefuse(fn()=>$runtime->reviews('reviews.action',$request),'review_busy');
    }
    $runtime->close();
}
echo "Access recheck passed $checks checks; no network requests.\n";
