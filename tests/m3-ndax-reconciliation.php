<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,Reconciler,Runtime,Settings};
use function React\Promise\resolve;

final class NdaxHistoryFixture
{
    public array $has = ['fetchDeposits'=>true,'fetchWithdrawals'=>true,'fetchOrderTrades'=>true];
    public int $lists=0, $details=0, $fills=0, $balances=0, $funding=0;
    public ?React\Promise\Deferred $pending = null;
    public ?bool $marketsLoading=false, $reloadingMarkets=false;
    public function __construct(public string $mode, public Closure $interrupt) {}
    public function load_markets():object {
        return resolve(['BTC/CAD'=>['symbol'=>'BTC/CAD','spot'=>true]]);
    }
    public function fetch_balance():object {
        ++$this->balances;
        $units=$this->mode==='wallet' && $this->balances>1?'2':'1';
        return resolve(['free'=>['BTC'=>$units],'used'=>['BTC'=>'0'],'total'=>['BTC'=>$units]]);
    }
    private function trade():array {
        return ['id'=>'T','order'=>'O','symbol'=>'BTC/CAD','side'=>'buy','amount'=>'1','price'=>'10',
            'cost'=>'10','timestamp'=>1700000000000];
    }
    public function fetch_my_trades():object {
        ++$this->lists;
        $trade=$this->trade();
        if ($this->lists>1 && $this->mode==='fee') { $trade['fee']=['currency'=>'BTC','cost'=>'0.001']; }
        if ($this->lists>1 && $this->mode==='during_scan') { ($this->interrupt)('foreign'); }
        return resolve([$trade]);
    }
    public function fetch_open_orders():object {
        return resolve($this->lists>1 && $this->mode==='open'
            ? [['id'=>'new','filled'=>'0','status'=>'open']+$this->trade()] : []);
    }
    public function fetch_order():object {
        ++$this->details;
        return resolve(['id'=>'O','filled'=>'1','status'=>'closed']+$this->trade());
    }
    public function fetch_order_trades():object {
        ++$this->fills;
        if ($this->mode==='async') {
            $this->pending=new React\Promise\Deferred();
            return $this->pending->promise()->then(fn()=>[$this->trade()]);
        }
        if (!in_array($this->mode,['clean','late','persistent','late_local'],true)) {
            ($this->interrupt)($this->mode);
        }
        return resolve([$this->trade()]);
    }
    public function fetch_ledger():object { return resolve([]); }
    public function fetch_deposits():object {
        ++$this->funding;
        $stale=$this->mode==='late' && $this->funding===1;
        return resolve([['id'=>$stale?'discard':'D','status'=>'ok','currency'=>'CAD',
            'amount'=>$stale?'99':'10','timestamp'=>1699999990000]]);
    }
    public function fetch_withdrawals():object {
        if (($this->mode==='late' && $this->funding===1) || $this->mode==='persistent') {
            ($this->interrupt)('foreign');
        }
        if ($this->mode==='unavailable') { throw new ccxt\ExchangeNotAvailable('ndax HTTP 404 Not Found'); }
        if ($this->mode==='late_local') { ($this->interrupt)('local'); }
        return resolve([]);
    }
    public function close():void {}
}

foreach (['async','unavailable','clean','foreign','during_scan','late','persistent','local','late_local','revision','membership','fee','open','wallet'] as $mode) {
    $db=new Database(':memory:');
    $ledger=new Ledger($db);
    $id=$ledger->createAccount('ndax','Target');
    $a=$ledger->createAccount('kraken','Other');
    $b=$ledger->createAccount('fixture','Another');
    $settings=Settings::validate(['accounts'=>[['account_id'=>$id,'valuation_quote'=>'CAD','history_since_ms'=>0,
        'api_key_env'=>'UNUSED_NDAX_KEY','secret_env'=>'UNUSED_NDAX_SECRET']]]);
    $reader=new NdaxHistoryFixture($mode,static function(string $reason) use ($id,$db,$ledger,$a,$b) {
        if ($reason==='membership') { $ledger->createAccount('fixture','New'); return; }
        if ($reason==='revision') { (new Accounting($db))->touch($a); return; }
        $guard=new Reconciler($db);
        if ($reason==='local') { $guard->invalidate($id); return; }
        $guard->invalidate($a);
        $guard->invalidate($b);
    });
    $updates=0;
    $client=new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
    $runtime=new Runtime($db,$settings,fn()=>$client,onWalletReview:static function() use (&$updates){ ++$updates; });
    $runtime->tick();
    if ($mode==='async') {
        ($reader->interrupt)('foreign');
        if ($updates || !$runtime->status()['accounts'][$id]['sync']['in_progress']) {
            throw new RuntimeException('Published a wallet during the order scan');
        }
        $reader->pending->resolve(null);
    }
    $state=$runtime->status()['accounts'][$id];
    $ok=in_array($mode,['async','clean','foreign','during_scan','late'],true);
    $ops=(new Accounting($db))->rows('SELECT exchange_operation_id FROM operations');
    if ($state['rest_ok']!==$ok || ($state['state']==='READY')!==$ok || $updates!==(int)$ok
        || $reader->details!==1 || $reader->fills!==1 || $ledger->accountState($id)['reconciled']!==$ok
        || array_column($ops,'exchange_operation_id')!==($ok?['deposit:D']:[])
        || ($ok && $reader->lists!==($mode==='clean'?1:2))
        || ($mode==='unavailable' && ($state['last_error']['http_status']??null)!==404)
        || ($mode==='late' && $reader->funding!==2)
        || ($mode==='persistent' && $reader->funding!==3)
        || (in_array($mode,['persistent','local','late_local','revision','membership'],true)
            && ($state['warning']!=='snapshot_superseded' || $state['failures']!==0))) {
        throw new RuntimeException("FAIL $mode ".json_encode([$state['warning'],$state['last_error']??null,$ops,$updates,$reader]));
    }
    $runtime->close();
    if ($mode === 'clean') {
        foreach (['clean', 'fee'] as $restart) {
            $reader->mode = $restart;
            $client = new CcxtAccount('ndax',$settings,$settings['accounts'][0],$reader);
            $runtime = new Runtime($db,$settings,fn()=>$client);
            $runtime->tick();
            $state = $runtime->status()['accounts'][$id];
            $expected = $restart === 'clean' ? 1 : 2;
            if ($reader->details !== $expected || $reader->fills !== $expected
                || $state['rest_ok'] !== ($restart === 'clean') || $reader->lists < 2) {
                throw new RuntimeException("FAIL restart $restart ".json_encode([$state['last_error']??null,$reader]));
            }
            $runtime->close();
        }
        echo "PASS unchanged restart skips both detail calls and changed fees force verification\n";
    }
    echo "PASS NDAX reconciliation $mode\n";
}
