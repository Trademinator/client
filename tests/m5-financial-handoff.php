<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\{Accounting,FinancialGeneration,FinancialLease,FinancialPreparationBusy,Reconciler};
use Trademinator\Client\M5\{Authorization,Comptability,ExchangePort,Execution,Journal,Qualification};

$checks=0;
function handoffCheck(bool $ok,string $message):void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
function handoffRejects(callable $work,string $message,?string $class=null):void
{
    try { $work(); }
    catch (Throwable $error) {
        if ($class!==null && !($error instanceof $class)) { throw $error; }
        handoffCheck(true,$message);return;
    }
    handoffCheck(false,$message);
}

/** Offline venue only: hooks represent callbacks arriving while a read is in flight. */
final class HandoffExchange implements ExchangePort
{
    public array $events=[],$orders=[],$submissions=[];
    public ?Closure $afterRead=null;
    public bool $dynamicMinimum=false;
    public bool $denyBackup=false;
    public int $walletReads=0,$ruleReads=0;
    public array $wallet=['USD'=>['free'=>'100','used'=>'0','total'=>'100']];

    private function observed(string $phase,int $count=0):void
    {
        $this->events[]=$phase;
        if ($this->afterRead!==null) { ($this->afterRead)($phase,$count); }
    }
    public function rules(array $market):array
    {
        $this->observed('rules',++$this->ruleReads);
        return ['tick_size'=>'0.01','amount_step'=>'0.1','minimum_amount'=>'0.1',
            'minimum_cost'=>'1','highest_fee'=>'0.005','fee_asset'=>'quote','buy_gtd'=>false]
            +($this->dynamicMinimum?['minimum_price_basis'=>'limit_or_best_ask_buy','best_ask'=>'2']:[]);
    }
    public function openOrders(array $market):array
    {
        $ids=[];
        foreach ($this->orders as $id=>$order) {
            if ($order['symbol']===$market['symbol'] && $order['status']==='open') { $ids[]=$id; }
        }
        $this->observed('open');
        return $ids;
    }
    public function order(array $market,string $id):array
    {
        $row=$this->orders[$id]??throw new RuntimeException('Unknown offline order.');
        $this->observed('order');
        return $row;
    }
    public function cancel(array $market,string $id):void
    {
        $this->events[]='cancel';
        $this->orders[$id]['status']='cancelled';
    }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array
    {
        $this->observed('submission_read');
        if ($beforeWrite===null) { throw new RuntimeException('Missing offline financial handoff guard.'); }
        $beforeWrite();
        if ($this->denyBackup && $order['role']==='backup') { return ['backup_result'=>'single_order']; }
        $id='offline-order-'.(count($this->submissions)+1);
        $this->submissions[]=$order;$this->events[]='submit';
        $this->orders[$id]=['id'=>$id,'symbol'=>$market['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','status'=>'open','amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
        return ['id'=>$id];
    }
    public function balances(array $market):array
    {
        $this->observed('wallet',++$this->walletReads);
        return $this->wallet;
    }
}

function handoffFixture(string $directory,?Closure $duringSnapshot=null):array
{
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $account=$ledger->createAccount('fixture','M5 handoff','10000000-0000-4000-8000-000000000001',['USD'=>'100']);
    $other=$ledger->createAccount('fixture','Other managed account','10000000-0000-4000-8000-000000000002');
    $marketId=$ledger->registerMarket($account,'XRP/USD','XRP','USD');
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE' WHERE id=?")->execute([$marketId]);
    $market=['account_id'=>$account,'exchange'=>'fixture','symbol'=>'XRP/USD'];
    $now=1797300000000;
    $venue=new HandoffExchange();
    $snapshot=static function(string $id,array $context)use($db,$account,$venue,$now,$duringSnapshot):array {
        if ($duringSnapshot!==null) { $duringSnapshot($db,$account); }
        return ['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'since_ms'=>$context['since_ms'],
            'orders'=>[],'trades'=>[],'operations'=>[],'markets'=>[],'prices'=>[],'balances'=>$venue->wallet];
    };
    $bridge=new Comptability($db,['account_id'=>$account,'history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]],$snapshot);
    $journal=new Journal($directory);
    $authorization=new Authorization(['enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>[$market]]);
    $qualification=new Qualification([$market+['offline'=>true,'read_only'=>true,'controlled_live'=>true]]);
    $execution=new Execution($journal,$venue,$bridge,$authorization,$qualification,static fn():int=>$now);
    $consult=static function()use($venue,$now):array {
        $venue->events[]='server';
        return ['eligible'=>true,'action'=>'buy','expires_at_ms'=>$now+60000];
    };
    $strategy=static fn():array=>[
        'main'=>['price'=>'2','risk_factor'=>'0.5','quote_markets'=>1,'liquidity_cap'=>'15','minimum_profit'=>'0'],
        'backup'=>['price'=>'1.99','risk_factor'=>'0.5','quote_markets'=>1,'liquidity_cap'=>'100','minimum_profit'=>'0'],
    ];
    return compact('db','ledger','account','other','market','now','venue','bridge','journal','execution','consult','strategy');
}

$directory=sys_get_temp_dir().'/tm-financial-handoff-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($directory);
try {
    $memory=new Database(':memory:');$independent=new Database(':memory:');
    $lease=FinancialLease::acquire($memory);
    handoffRejects(fn()=>FinancialLease::acquire($memory),'same-process async callers cannot reenter another financial owner',FinancialPreparationBusy::class);
    $otherLease=FinancialLease::acquire($independent);$otherLease->close();
    handoffCheck(true,'independent in-memory ledgers do not share ownership');
    $lease->close();
    handoffRejects(fn()=>$lease->assertHeld($memory),'released ownership cannot be reused');
    $lease=FinancialLease::acquire($memory);$lease->close();
    handoffCheck(true,'released ledger can be acquired again');

    $disk=new Database($directory.'/client.sqlite');
    $account=(new Ledger($disk))->createAccount('fixture','Shared file','10000000-0000-4000-8000-000000000003');
    $secondHandle=new Database($directory.'/client.sqlite');
    $lease=FinancialLease::acquire($disk);
    handoffRejects(fn()=>FinancialLease::acquire($secondHandle),'independent database handles contend for the same file lease',FinancialPreparationBusy::class);
    $lease->assertHeld($secondHandle);
    handoffCheck(true,'explicit lease capability recognizes the same canonical ledger');
    if (PHP_OS_FAMILY!=='Windows' && function_exists('proc_open')) {
        // A separate PHP process uses the exact lock file: process-local flags cannot satisfy this check.
        $probe='require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).';require '
            .var_export(dirname(__DIR__).'/m1/bootstrap.php',true).';'
            .'$db=new \Trademinator\Client\M1\Database($argv[1]);'
            .'try{$lease=\Trademinator\Client\M3\FinancialLease::acquire($db);$lease->close();exit(1);}'
            .'catch(\Trademinator\Client\M3\FinancialPreparationBusy){exit(0);}';
        $process=proc_open([PHP_BINARY,'-r',$probe,$directory.'/client.sqlite'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($process)) { throw new RuntimeException('Cannot start ownership fixture process.'); }
        fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        handoffCheck(proc_close($process)===0 && $stdout==='' && $stderr==='','financial ownership is exclusive across processes');
    }
    $lease->close();
    $revision=$disk->revision($account);
    $nonce=(new Reconciler($disk))->invalidate($account);
    handoffCheck($nonce!=='' && $nonce===FinancialGeneration::current($secondHandle,$account)
        && $disk->revision($account)===$revision,'private-event invalidation changes a shared generation without fabricating financial activity');
    $next=(new Reconciler($secondHandle))->invalidate($account);
    handoffCheck($next!==$nonce && $next===FinancialGeneration::current($disk,$account),'an exact own invalidation receipt cannot absorb a later external event');
    handoffRejects(fn()=>(new Reconciler($disk))->invalidate($account,$nonce),
        'compare-and-advance rejects an invalidation using obsolete evidence');
    handoffCheck(FinancialGeneration::current($secondHandle,$account)===$next,
        'rejected stale invalidation cannot erase the external event');
    $owned=(new Reconciler($disk))->invalidate($account,$next);
    handoffCheck($owned!==$next && $owned===FinancialGeneration::current($secondHandle,$account),
        'current evidence permits an exact owned invalidation');
    $batch=['complete'=>true,'at_ms'=>1,'orders'=>[],'trades'=>[],'operations'=>[],'balances'=>[],'prices'=>[],'markets'=>[]];
    $result=(new Reconciler($disk))->apply($account,$batch,['history_since_ms'=>0,'valuation_quote'=>'USD','currency_markets'=>[]]);
    handoffCheck($result['reconciled'] && $result['invalidation_generation']===FinancialGeneration::current($secondHandle,$account),
        'reconciliation returns its exact final invalidation generation');

    $f=handoffFixture($directory.'/busy');
    $lease=FinancialLease::acquire($f['db']);
    try {
        handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
            'M3 ownership defers M5 evaluation',FinancialPreparationBusy::class);
        handoffCheck($f['venue']->events===[] && $f['journal']->state($f['market'])===null,
            'busy handoff performs no exchange I/O and creates no uncertainty marker');
    } finally { $lease->close();$f['bridge']->close(); }

    $f=handoffFixture($directory.'/snapshot-event',static function(Database $db,string $account):void {
        (new Reconciler($db))->invalidate($account);
    });
    handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
        'invalidation during capture discards a financially unchanged snapshot');
    handoffCheck($f['venue']->submissions===[] && !in_array('server',$f['venue']->events,true)
        && !$f['ledger']->accountState($f['account'])['reconciled'],'interrupted capture cannot authorize a signal or replay');
    $released=FinancialLease::acquire($f['db']);$released->close();$f['bridge']->close();
    handoffCheck(true,'failed evaluation releases ownership for the next synchronization');

    $f=handoffFixture($directory.'/snapshot-revision',static function(Database $db,string $account):void {
        (new Accounting($db))->touch('10000000-0000-4000-8000-000000000002');
    });
    handoffRejects(fn()=>$f['bridge']->reconcile($f['market'],[],$f['now']),
        'a managed counterparty revision during capture invalidates the handoff');
    $f['bridge']->close();

    foreach ([
        ['wallet',1,'reconciliation-wallet',false,false],
        ['rules',1,'before-signal',false,false],
        ['wallet',2,'before-main',true,false],
        ['rules',2,'fresh-minimum-rule',true,true],
        ['submission_read',0,'adapter-preflight',true,false],
    ] as [$phase,$number,$label,$serverExpected,$dynamicMinimum]) {
        $f=handoffFixture($directory.'/'.$label);$f['venue']->dynamicMinimum=$dynamicMinimum;
        $f['venue']->afterRead=static function(string $read,int $count)use($phase,$number,$f):void {
            if ($read===$phase && $count===$number) { (new Reconciler($f['db']))->invalidate($f['account']); }
        };
        handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
            'external invalidation after '.$label.' read blocks submission');
        handoffCheck($f['venue']->submissions===[] && in_array('server',$f['venue']->events,true)===$serverExpected,
            $label.' race preserves signal ordering and writes no order');
        $f['bridge']->close();
    }

    $f=handoffFixture($directory.'/other-account');
    $f['venue']->afterRead=static function(string $phase,int $count)use($f):void {
        if ($phase==='wallet' && $count===2) { (new Accounting($f['db']))->touch($f['other']); }
    };
    handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
        'another managed account revision after pricing blocks the submission');
    handoffCheck($f['venue']->submissions===[],'cross-account cost provenance changes cannot reuse a previous stamp');
    $f['bridge']->close();

    $snapshotOwned=false;
    $f=handoffFixture($directory.'/main-backup',static function(Database $db,string $account)use(&$snapshotOwned):void {
        try { $unexpected=FinancialLease::acquire($db);$unexpected->close(); }
        catch (FinancialPreparationBusy) { $snapshotOwned=true; }
    });
    $readOwned=true;
    $f['venue']->afterRead=static function(string $phase,int $count)use($f,&$readOwned):void {
        try { $unexpected=FinancialLease::acquire($f['db']);$unexpected->close();$readOwned=false; }
        catch (FinancialPreparationBusy) {}
    };
    $result=$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']);
    handoffCheck($result['status']==='submitted' && count($f['venue']->submissions)===2,
        'owned Main invalidation still permits a correctly reserved Backup');
    handoffCheck($snapshotOwned && $readOwned,'financial ownership covers snapshot capture and every exchange readback');
    handoffCheck(!$f['ledger']->accountState($f['account'])['reconciled'],
        'own submission invalidation leaves the ledger unverified until the next authoritative snapshot');
    $released=FinancialLease::acquire($f['db']);$released->close();$f['bridge']->close();

    $f=handoffFixture($directory.'/backup-denied');
    $f['venue']->denyBackup=true;
    $result=$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']);
    handoffCheck($result['backup_result']==='single_order' && $f['journal']->state($f['market'])['phase']==='awaiting_evaluation'
        && $f['journal']->state($f['market'])['exchange_ids']===['offline-order-1']
        && $f['venue']->openOrders($f['market'])===['offline-order-1'],'Definitive Backup rejection preserves Main without inventing an exchange ID');
    $f['bridge']->close();

    $f=handoffFixture($directory.'/backup-unknown');
    $f['venue']->afterRead=static function(string $phase)use($f):void {
        if ($phase==='order' && count($f['venue']->submissions)===2) { throw new RuntimeException('Lost Backup readback'); }
    };
    handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
        'Unknown Backup write enters reconciliation');
    $f['venue']->afterRead=null;
    handoffRejects(fn()=>$f['execution']->recover($f['market']),'A snapshot missing retained Main cannot release the uncertainty fence');
    handoffCheck($f['venue']->openOrders($f['market'])===['offline-order-1'] && $f['journal']->state($f['market'])['phase']==='uncertain',
        'Backup recovery preserves Main while awaiting authoritative history');
    $f['bridge']->close();

    $f=handoffFixture($directory.'/backup-interruption');
    $f['venue']->afterRead=static function(string $phase,int $count)use($f):void {
        if ($phase==='order') { (new Reconciler($f['db']))->invalidate($f['account']); }
    };
    handoffRejects(fn()=>$f['execution']->evaluate($f['market'],$f['now'],$f['now']+60000,$f['consult'],$f['strategy']),
        'external invalidation after Main acceptance blocks Backup');
    $state=$f['journal']->state($f['market']);
    handoffCheck(count($f['venue']->submissions)===1 && $state['phase']==='uncertain'
        && $state['exchange_ids']===['offline-order-1'],'interrupted Main acceptance retains its exchange ID for recovery');
    $f['bridge']->close();

    echo json_encode(['suite'=>'m5-financial-handoff','status'=>'passed','checks'=>$checks,
        'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_UNESCAPED_SLASHES).PHP_EOL;
} finally {
    // Windows requires both ledger handles and the fixture's journal to close before cleanup.
    unset($f,$lease,$released,$disk,$secondHandle);
    gc_collect_cycles();
    Backup::removeTree($directory);
}
