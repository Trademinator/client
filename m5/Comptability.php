<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\Accounting;
use Trademinator\Client\M3\CryptocomHistory;
use Trademinator\Client\M3\Reconciler;
use Trademinator\Client\M3\{CoinGeckoMappings,FinancialGeneration,FinancialLease,FinancialPreparation,MovementDecisions,Settings,TransferReviews,MovementReviews};
use function React\Async\await;

/**
 * Shared M3 financial preparation with fresh exchange evidence and exclusive
 * ownership through evaluation. No exchange writes or authorization are supplied here.
 */
final class Comptability implements StrategyAccountingPort, ProfitAccountingPort
{
    private readonly Reconciler $reconciler;
    private readonly Accounting $accounting;
    private readonly Ledger $ledger;
    private readonly FinancialPreparation $preparation;
    private array $verified=[];
    private array $ownWriteInvalidation=[];
    private ?FinancialLease $ownership=null;
    private ?CcxtSnapshot $ownedReader=null;
    private bool $reconciling=false;
    public function __construct(private readonly Database $db,private readonly array $settings,private readonly Closure $snapshot,
        ?FinancialPreparation $preparation=null,private readonly ?object $publicClient=null,
        private readonly bool $recoveryOnly=false,private readonly int $historyOverlapMs=300000)
    {
        $this->reconciler=new Reconciler($db);$this->accounting=new Accounting($db);$this->ledger=new Ledger($db);
        // The three-argument constructor remains useful for fully prepared offline
        // snapshots. Production callers supply all managed-account transfer settings.
        $this->preparation=$preparation??new FinancialPreparation($db,
            array_replace(Settings::validate([]),['accounts'=>[$settings]]),reconciler:$this->reconciler);
    }

    public static function create(Database $db,array $exchangeSettings,array $account,?string $dataDir=null,
        ?CoinGeckoMappings $mappings=null,bool $recoveryOnly=false):self
    {
        $exchange=(new Accounting($db))->rows('SELECT exchange FROM exchange_accounts WHERE id=?',[$account['account_id']??''])[0]['exchange']??null;
        if (!is_string($exchange)) { throw new RuntimeException('M3 accounting scope mismatch.'); }
        $preparation=new FinancialPreparation($db,$exchangeSettings,$dataDir,$mappings);
        $reader=CcxtSnapshot::create($exchange,$exchangeSettings,$account,$dataDir);
        $bridge=new self($db,$account,Closure::fromCallable($reader),$preparation,$reader->publicClient(),$recoveryOnly,$exchangeSettings['overlap_ms']??300000);
        $bridge->ownedReader=$reader;
        return $bridge;
    }

    public function assertStrategyScope(StrategyLedger $ledger):void
    {
        if ($this->recoveryOnly) { throw new RuntimeException('Recovery accounting cannot prepare new decisions.'); }
        $ledger->assertScope($this->db);
    }

    public function assertEvaluationScope(array $market):void
    {
        if ($this->recoveryOnly) { throw new RuntimeException('Recovery accounting cannot evaluate new orders.'); }
        $this->market($market);
    }

    public function withOwnership(array $market,callable $work):mixed
    {
        $m=$this->market($market);
        if (($this->settings['account_id']??null)!==$m['account_id'] || $this->ownership!==null) {
            throw new RuntimeException('M3 financial preparation ownership conflict.');
        }
        $lease=FinancialLease::acquire($this->db,[$m['account_id']]);
        $this->ownership=$lease;
        $this->verified=$this->ownWriteInvalidation=[];
        try { return $work(); }
        catch (\Throwable $error) { $this->verified=$this->ownWriteInvalidation=[];throw $error; }
        finally { $this->ownership=null;$lease->close(); }
    }

    private function market(array $m): array
    {
        $row=$this->accounting->rows('SELECT m.* FROM markets m JOIN exchange_accounts a ON a.id=m.account_id
            WHERE m.account_id=? AND a.exchange=? AND m.symbol=?',[$m['account_id'],$m['exchange'],$m['symbol']])[0]??null;
        $states=$this->recoveryOnly?['ACTIVE','STOPPING']:['ACTIVE'];
        if ($row===null || !in_array($row['state'],$states,true)) { throw new RuntimeException('Live operation requires its registered market state.'); }
        return $row;
    }

    public function reconcile(array $market,array $exchangeIds,int $afterMs,array $retained=[],?Journal $journal=null): array
    {
        if ($this->reconciling) { throw new RuntimeException('Financial reconciliation is already in progress.'); }
        if ($this->ownership===null) {
            return $this->withOwnership($market,fn():array=>$journal===null
                ?$this->reconcile($market,$exchangeIds,$afterMs,$retained)
                :$journal->locked($market,fn():array=>$this->reconcile($market,$exchangeIds,$afterMs,$retained,$journal)));
        }
        $this->reconciling=true;
        try { return $this->reconcileOwned($market,$exchangeIds,$afterMs,$retained,$journal); }
        finally { $this->reconciling=false; }
    }

    private function reconcileOwned(array $market,array $exchangeIds,int $afterMs,array $retained,?Journal $journal):array
    {
        $this->ownership->assertHeld($this->db);
        $m=$this->market($market);$account=$m['account_id'];
        if (($this->settings['account_id']??null)!==$account) { throw new RuntimeException('M3 accounting scope mismatch.'); }
        unset($this->verified[$account],$this->ownWriteInvalidation[$account]);
        $this->reconciler->invalidate($account);
        $capturedGeneration=FinancialGeneration::snapshot($this->db);
        $scan=$journal?->closureCandidates($market);
        $candidates=array_column($scan['rows']??[],null,'order_id');$receipts=[];
        $context=$this->reconciler->context($account,$this->settings);
        $context['reader_identity']=$this->ownedReader?->historyIdentity()??'offline';
        $context=\Trademinator\Client\M3\HistoryWatermark::context($this->db,$account,$context,$this->settings,
            $this->recoveryOnly || ($this->ownedReader!==null && !$this->ownedReader->canUseTradeOverlap()),$this->historyOverlapMs);
        foreach ($exchangeIds as $id) {
            if (isset($context['known_orders'][$id]) && $context['known_orders'][$id]!==$m['symbol']) {
                throw new RuntimeException('Exchange order identity conflicts with M3 account scope.');
            }
            $context['known_orders'][$id]=$m['symbol'];
        }
        if(!$this->recoveryOnly){$context['terminal_match']=fn(string $order,string $symbol,array $fills)=>$this->reconciler->matchingFill($account,$order,$symbol,$fills);}
        $batch=($this->snapshot)($account,$context);
        if ($capturedGeneration!==FinancialGeneration::snapshot($this->db)) {
            throw new RuntimeException('Financial evidence changed during snapshot capture.');
        }
        $batch=(new MovementDecisions($this->db))->prepare($account,$batch);
        if (($batch['complete']??null)!==true || !is_int($batch['started_at_ms']??null)
            || $batch['started_at_ms']<$afterMs || !is_int($batch['at_ms']??null) || $batch['at_ms']<$batch['started_at_ms']
            || !is_array($batch['orders']??null)) {
            throw new RuntimeException('Fresh complete M3 account snapshot required after cancellation.');
        }
        if ($market['exchange']==='kraken' && (($batch['kraken_trade_ledger_verified']??null)!==true
            || ($batch['kraken_transfer_history_verified']??null)!==true)) {
            throw new RuntimeException('Kraken requires verified trade ledger fees and transfer history for live reconciliation.');
        }
        if ($market['exchange']==='cryptocom') {
            CryptocomHistory::requireSnapshot($batch,$context);
        }
        $terminal=[];$verifiedOpen=[];
        foreach ($batch['orders'] as $order) {
            if (($order['symbol']??null)!==$m['symbol']) { continue; }
            if (in_array($order['status']??null,['open','partially_filled'],true)) {
                $id=$order['id'];
                $expected=$retained[$id]??null;
                if (!$expected || isset($verifiedOpen[$id])) { throw new RuntimeException('Unexpected open market order.'); }
                foreach (['id','symbol','side','type','status','amount','price','filled'] as $key) {
                    if (!isset($expected[$key]) || ($order[$key]??null)!==$expected[$key]) {
                        throw new RuntimeException('Order changed during retained-order verification.');
                    }
                }
                $verifiedOpen[$id]=true;
            }
            if (in_array($order['status']??null,['filled','cancelled','expired','rejected'],true)) {
                $terminal[(string)$order['id']]=true;
                $candidate=$candidates[$order['id']]??null;
                if ($candidate && ($order['type']??null)==='LIMIT' && strtolower($order['side']??'')===$candidate['side']
                    && is_string($order['price']??null) && bccomp($order['price'],$candidate['price'],24)===0
                    && (($order['client_order_id']??null)===null || $candidate['client_id']===null || $order['client_order_id']===$candidate['client_id'])) {
                    $receipts[$order['id']]=$order['status'];
                }
            }
        }
        if (array_diff_key($retained,$verifiedOpen) || array_intersect_key($terminal,$verifiedOpen)) {
            throw new RuntimeException('Open order evidence is incomplete or conflicting.');
        }
        foreach ($exchangeIds as $id) {
            if (!isset($terminal[$id]) && !isset($verifiedOpen[$id])) { throw new RuntimeException('M3 snapshot lacks terminal evidence for an observed exchange order.'); }
        }
        $batch=await($this->preparation->prepare($account,$batch,$this->settings,$this->publicClient));
        $this->ownership->assertHeld($this->db);
        $result=$this->preparation->apply($account,$batch,$this->settings,null,$this->ownership);
        $state=$this->ledger->marketState($m['id']);
        if (($result['reconciled']??null)!==true || !$this->ledger->accountState($account)['reconciled']
            || $state['open_orders']!==count($verifiedOpen) || !$state['acquisition_cost_known'] || bccomp($state['unmatched_sell_quantity'],'0',24)!==0
            || isset($result['transfer_blocks'][$m['id']])
            || in_array($account,$result['transfer_blocked_accounts']??[],true)
            || (new TransferReviews($this->db))->pending($account,1)['count']!==0
            || (new MovementReviews($this->db))->pending($account,1)['count']!==0) {
            throw new RuntimeException('M3 accounting is not ready for a market signal.');
        }
        if (($result['invalidation_generation']??null)!==FinancialGeneration::current($this->db,$account)) {
            throw new RuntimeException('Financial evidence changed during final reconciliation.');
        }
        $verifiedGeneration=FinancialGeneration::snapshot($this->db);
        $this->db->transaction(function()use($account,$context,$batch,$verifiedGeneration):void{
            $this->ownership->assertHeld($this->db);
            if($verifiedGeneration!==FinancialGeneration::snapshot($this->db) || !$this->ledger->accountState($account)['reconciled']){throw new RuntimeException('Reconciliation changed before recording history coverage.');}
            \Trademinator\Client\M3\HistoryWatermark::remember($this->db,$account,$context,$batch);
        });
        if($verifiedGeneration!==FinancialGeneration::snapshot($this->db)){throw new RuntimeException('Financial evidence changed while recording history coverage.');}
        $this->verified[$account]=$verifiedGeneration;
        if ($journal!==null) {
            // A current READY account alone does not certify historical orders: only terminal
            // identities explicitly present in this successfully applied snapshot receive receipts.
            $journal->recordClosures($market,$scan,$receipts,$batch['at_ms'],$this->verified[$account][$account],fn()=>$this->assertCurrent($market));
        }
        $this->ownedReader?->acceptCapture($batch);
        return ['reconciled'=>true,'balances'=>$result['balances'],'at_ms'=>$batch['at_ms'],
            'financial_preparation'=>'shared_m3_completed'];
    }

    public function invalidate(array $market): void
    {
        $account=$this->market($market)['account_id'];
        if (isset($this->verified[$account])) { $this->assertCurrent($market); }
        $generation=$this->reconciler->invalidate($account,$this->verified[$account][$account]['generation']??null);
        if (isset($this->verified[$account])) {
            // Adopt only our exact invalidation, never a later WebSocket event.
            $this->verified[$account][$account]['generation']=$generation;
            $this->ownWriteInvalidation[$account]=true;
        }
    }

    public function assertCurrent(array $market): void
    {
        $account=$this->market($market)['account_id'];
        $this->ownership?->assertHeld($this->db);
        if (($this->verified[$account]??null)!==FinancialGeneration::snapshot($this->db)
            || (!isset($this->ownWriteInvalidation[$account]) && !$this->ledger->accountState($account)['reconciled'])) {
            throw new RuntimeException('Comptability changed during the live evaluation.');
        }
    }

    public function close():void
    {
        $this->preparation->close();$this->ownedReader?->close();
        $this->ownership?->close();$this->ownership=null;
        $this->verified=$this->ownWriteInvalidation=[];
    }

    public function sellCapacity(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase): string
    {
        return $this->sellDecision($market,$price,$rules,$minimumProfit,$reservedBase)['sell_quantity'];
    }

    public function sellDecision(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase): array
    {
        $this->assertEvaluationScope($market);
        $this->assertCurrent($market);
        $m=$this->market($market);
        return $this->accounting->profitableSellDecision($m['account_id'],$m['id'],$price,Rules::sizingFee($rules,$price),
            $rules['fee_asset']==='either'?'either':Rules::feeAsset($rules,'sell'),$minimumProfit,$reservedBase);
    }
}
