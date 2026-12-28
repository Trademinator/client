<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{CcxtAccount,Runtime,Settings};
use function React\Async\await;
use function React\Promise\resolve;

function wsCheck(bool $ok,string $label):void {
    if(!$ok){throw new RuntimeException($label);}
    echo 'PASS '.$label.PHP_EOL;
}

final class ReconnectFixture {
    public array $pending=[];
    public int $resets=0,$starts=0;
    public bool $throw=false;
    public function wsCapabilities():array{return ['balance','orders','trades','ticker'];}
    public function watch(string $channel,?string $symbol):PromiseInterface {
        ++$this->starts;
        if($this->throw){throw new RuntimeException('offline');}
        $d=new Deferred();$this->pending[]=$d;return $d->promise();
    }
    public function resetWebSocket():void {
        ++$this->resets;$old=$this->pending;$this->pending=[];
        // Closing a shared CCXT socket rejects sibling subscriptions synchronously.
        foreach(array_slice($old,0,2) as $d){$d->reject(new RuntimeException('closed sibling'));}
    }
    public function resetRest():void{}
    public function close():void{}
}

$db=new Database(':memory:');$ledger=new Ledger($db);
$id=$ledger->createAccount('kraken','Reconnect fixture',null,['USD'=>'100']);
$market=$ledger->registerMarket($id,'BTC/USD','BTC','USD');
$db->pdo()->exec("UPDATE markets SET state='ACTIVE'");
$settings=Settings::validate(['accounts'=>[['account_id'=>$id,'history_since_ms'=>0,
    'api_key_env'=>'OFFLINE_KEY','secret_env'=>'OFFLINE_SECRET']]]);
$fixture=new ReconnectFixture();$events=[];
$runtime=new Runtime($db,$settings,fn()=>$fixture,function($l,$e)use(&$events){$events[]=$e;});
$now=(int)floor(microtime(true)*1000);
$runtime->tick($now,true);
wsCheck($fixture->starts===4,'All four account channels start');
$old=$fixture->pending;
$old[0]->reject(new RuntimeException('connection lost'));
wsCheck($fixture->resets===1,'One connection failure resets the shared transport exactly once');
wsCheck(count(array_filter($events,fn($e)=>$e==='exchange_websocket_unavailable'))===1,'Sibling rejections emit one reconnect warning');
$due=max(array_column($runtime->status()['accounts'][$id]['ws'],'due'));
$runtime->tick($due-1,true);
wsCheck($fixture->starts===4,'Whole account respects reconnect backoff');
$runtime->tick($due+1,true);
wsCheck($fixture->starts===8,'All channels resume after backoff');
wsCheck(!$runtime->ready($market)['ready'],'Reconnect never grants financial readiness');
// An old completion must not erase a replacement watcher or update balances.
$watchers=new ReflectionProperty($runtime,'watchers');
$before=$runtime->status()['accounts'][$id]['event_sequence'];
$old[3]->resolve(['symbol'=>'BTC/USD','last'=>'100','timestamp'=>$now]);
$old[2]->reject(new RuntimeException('late old failure'));
wsCheck(count($watchers->getValue($runtime)[$id])===4
    && $fixture->resets===1 && $runtime->status()['accounts'][$id]['quotes']===[]
    && $runtime->status()['accounts'][$id]['event_sequence']===$before,'Retired callbacks cannot change replacement watchers');
for($i=0;$i<100;++$i){
    $fixture->pending[0]->reject(new RuntimeException('offline'));
    $due=max(array_column($runtime->status()['accounts'][$id]['ws'],'due'));
    $runtime->tick($due+1,true);
}
wsCheck($fixture->resets===101 && count($watchers->getValue($runtime)[$id])===4,'100 reconnect cycles retain one watcher per channel');
$fixture->pending[0]->reject(new ccxt\PermissionDenied('SECRET_PERMISSION_PAYLOAD'));
$starts=$fixture->starts;$runtime->tick($due+60000,true);
wsCheck($runtime->status()['accounts'][$id]['state']==='AUTH_BLOCKED' && $fixture->starts===$starts,
    'Permission rejection blocks retries and trading');
wsCheck(!str_contains(json_encode($runtime->status()),'SECRET_PERMISSION_PAYLOAD'),'Permission diagnostics omit raw payloads');
$runtime->close();

$fixture=new ReconnectFixture();$fixture->throw=true;
$runtime=new Runtime($db,$settings,fn()=>$fixture);
$runtime->tick($now,true);
wsCheck($fixture->starts===1 && $fixture->resets===1,'Synchronous failure applies account-wide backoff before other channels start');
$runtime->close();

$fixture=new ReconnectFixture();$runtime=new Runtime($db,$settings,fn()=>$fixture);
$runtime->tick($now,true);$lateAuth=$fixture->pending[2];
$fixture->pending[0]->reject(new RuntimeException('transport failed first'));
$due=max(array_column($runtime->status()['accounts'][$id]['ws'],'due'));
$runtime->tick($due+1,true);$starts=$fixture->starts;
$lateAuth->reject(new ccxt\PermissionDenied('SECRET_LATE_PERMISSION'));
$runtime->tick($due+60000,true);
wsCheck($runtime->status()['accounts'][$id]['state']==='AUTH_BLOCKED' && $fixture->starts===$starts
    && !$runtime->ready($market)['ready'],'Late permission denial from retired connection still blocks account');
wsCheck(!str_contains(json_encode($runtime->status()),'SECRET_LATE_PERMISSION'),'Late permission diagnostics omit raw response');
$runtime->close();

final class CatalogueRest extends ccxt\async\kraken {
    public int $loads=0;
    public Deferred $catalogue;
    public function __construct(){parent::__construct(['number'=>'strval']);$this->catalogue=new Deferred();}
    public function load_markets($reload=false,$params=[]){++$this->loads;return $this->catalogue->promise();}
}
final class CataloguePro extends ccxt\pro\kraken {
    public int $shares=0,$watches=0;
    public bool $hold=false;
    public int $cancelled=0;
    public function set_markets_from_exchange(mixed $sourceExchange){++$this->shares;return parent::set_markets_from_exchange($sourceExchange);}
    public function watch_ticker(?string $symbol=null,$params=[]):PromiseInterface {
        ++$this->watches;
        if($this->hold) {
            return (new Deferred(function(){++$this->cancelled;throw new RuntimeException('retired subscription');}))->promise();
        }
        return $this->load_markets()->then(fn()=>['symbol'=>$symbol]);
    }
    public function fetch_markets($params=[]):PromiseInterface {throw new LogicException('WebSocket attempted a duplicate catalogue fetch');}
    public function fetch_currencies($params=[]):PromiseInterface {throw new LogicException('WebSocket attempted duplicate currencies');}
}
$rest=new CatalogueRest();$pro=new CataloguePro(['number'=>'strval']);
$account=new CcxtAccount('kraken',$settings,$settings['accounts'][0],$rest,$pro);
$pending=$account->watch('ticker','BTC/USD');
$concurrent=$account->watch('ticker','BTC/USD');
wsCheck($pro->watches===0,'WebSocket waits for the REST catalogue before subscribing');
$rest->set_markets([['id'=>'XXBTZUSD','symbol'=>'BTC/USD','base'=>'BTC','quote'=>'USD',
    'type'=>'spot','spot'=>true,'active'=>false,'precision'=>['amount'=>'0.00000001','price'=>'0.1'],
    'limits'=>['amount'=>['min'=>'0.0001']],'info'=>['wsname'=>'XBT/USD']],
    ['id'=>'history-only','symbol'=>'BTC/USD:USD','base'=>'BTC','quote'=>'USD','settle'=>'USD',
        'type'=>'swap','spot'=>false,'swap'=>true,'active'=>false,'info'=>['wsname'=>'history-only']]]);
$rest->catalogue->resolve($rest->markets);
await($pending);await($concurrent);
wsCheck($pro->shares===1 && $pro->markets===$rest->markets && $pro->currencies===$rest->currencies,
    'Account WebSocket shares complete REST metadata, including inactive state and exact precision');
wsCheck(isset($pro->markets['BTC/USD:USD']) && $pro->watches===2,'Concurrent watches share once without filtering non-spot history');
await($account->watch('ticker','BTC/USD'));
wsCheck($pro->shares===1,'Shared catalogue is initialized only once per connection');
$pro->hold=true;$cancelled=null;
$held=$account->watch('ticker','BTC/USD');$held->then(null,function($e)use(&$cancelled){$cancelled=$e;});
$oldPro=$pro;$account->resetWebSocket();
wsCheck($oldPro->cancelled===1 && $cancelled instanceof RuntimeException,'Retirement cancels subscriptions still awaiting authentication or socket data');
wsCheck($oldPro->markets===null && $oldPro->marketsLoading===null,'Retired CCXT connection releases catalogue and cached loading promise');
wsCheck(count($rest->markets)===2 && $rest->markets['BTC/USD']['precision']['price']==='0.1','Retiring a WebSocket does not alter REST metadata');
$prop=new ReflectionProperty($account,'pro');$replacement=$prop->getValue($account);
// The production replacement is the real installed CCXT Kraken Pro client.
wsCheck($replacement->markets===$rest->markets,'Replacement reuses REST catalogue without a new network request');
$start=memory_get_usage(false);$peak=$start;
for($i=0;$i<100;++$i){
    await($prop->getValue($account)->load_markets());
    $account->resetWebSocket();$peak=max($peak,memory_get_usage(false));
}
wsCheck($peak-$start<8*1024*1024,'100 real CCXT replacements have bounded retained memory throughout the loop');
echo 'Reconnect retained-memory growth: '.max(0,$peak-$start)." bytes\n";
$account->close();

$rest=new CatalogueRest();$pro=new CataloguePro(['number'=>'strval']);
$account=new CcxtAccount('kraken',$settings,$settings['accounts'][0],$rest,$pro);
$error=null;$pending=$account->watch('ticker','BTC/USD');$pending->then(null,function($e)use(&$error){$error=$e;});
$restSettled=false;$rest->catalogue->promise()->then(function()use(&$restSettled){$restSettled=true;});
$account->resetWebSocket();$rest->catalogue->resolve([]);
wsCheck($error instanceof RuntimeException && $pro->watches===0 && $restSettled,'Retired metadata wait cannot open a socket or cancel the shared REST load');
$account->close();

$rest=new CatalogueRest();$pro=new CataloguePro(['number'=>'strval']);
$account=new CcxtAccount('kraken',$settings,$settings['accounts'][0],$rest,$pro);
$error=null;$pending=$account->watch('ticker','BTC/USD');$pending->then(null,function($e)use(&$error){$error=$e;});
$denied=new ccxt\PermissionDenied('fixture');$rest->catalogue->reject($denied);
wsCheck($error===$denied && $pro->watches===0,'Metadata permission failure propagates without subscribing');
$account->close();
echo "Account WebSocket memory checks passed; no external requests or orders.\n";
