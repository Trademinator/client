<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use Closure;
use RuntimeException;
use Throwable;
use React\Promise\PromiseInterface;
use Trademinator\Client\M1\{Database,Ledger};

use function React\Async\async;
use function React\Async\await;

/**
 * Shared financial preparation for normal M3 synchronization and M5 handoff.
 * The caller owns capture freshness and synchronization. This class owns the
 * existing accounting, historical valuation and managed-transfer rules.
 */
final class FinancialPreparation
{
    private readonly Accounting $accounting;
    private readonly Reconciler $reconciler;
    private array $priceTasks=[];
    private bool $closed=false;

    public function __construct(private readonly Database $db,private readonly array $settings,
        private readonly ?string $dataDir=null,private readonly ?CoinGeckoMappings $mappings=null,
        ?Reconciler $reconciler=null)
    {
        $this->accounting=new Accounting($db);
        $this->reconciler=$reconciler??new Reconciler($db);
        $this->reconciler->assertScope($db);
        $this->requireArchiveData();
    }

    /** Bind diagnostics to their disposable ledger and isolated archive directory. */
    public function assertScope(Database $db,?string $dataDir=null):void
    {
        if ($this->db!==$db) { throw new RuntimeException('Financial preparation ledger scope mismatch.'); }
        if ($dataDir!==null) {
            $expected=realpath($dataDir);
            $actual=$this->dataDir===null?false:realpath($this->dataDir);
            if ($expected===false || $actual===false || $actual!==$expected) {
                throw new RuntimeException('Financial preparation archive scope mismatch.');
            }
        }
    }

    /** A null public reader is for already prepared offline fixtures; no price is invented. */
    public function prepare(string $id,array $batch,array $account,?object $publicClient,
        ?Closure $progress=null,?Closure $compatible=null):PromiseInterface
    {
        return async(function()use($id,$batch,$account,$publicClient,$progress,$compatible):array {
            $this->requireOpen();
            $this->requireArchiveData();
            $batch=(new MovementDecisions($this->db))->prepare($id,$batch);
            (new MovementReviews($this->db))->observeLedgerMovements($id,$batch);
            (new TransferReviews($this->db))->observe($id,$batch);
            $this->stage($id,'inventory_validation',$progress);
            $this->reconciler->validateInventory($id,$batch,$account);
            if ($publicClient===null) { return $batch; }
            $this->stage($id,'deposit_pricing',$progress);
            $this->accounting->prepareMarkets($id,$batch);
            $prices=new Prices($publicClient,$account,$this->settings['timeout_ms'],$this->mappings);
            $this->priceTasks[$id]=$prices;
            try {
                $cache=new WorkCache($this->db,'deposit_pricing',['operations','markets','exchange_accounts']);
                $token=$cache->token([$id,$this->settings['accounts']]);
                $storedDeposits=$cache->get($id,$token);
                if ($storedDeposits===null) {
                    $quotes=[];
                    foreach ($this->settings['accounts'] as $other) {
                        if ($other['account_id']!==$id) { $quotes[]=$other['valuation_quote']; }
                    }
                    $sourceQuotes="SELECT quote_currency AS quote FROM markets WHERE base_currency=o.currency AND account_id<>o.account_id";
                    $params=[];
                    foreach (array_unique($quotes) as $quote) { $sourceQuotes.=' UNION SELECT ?';$params[]=$quote; }
                    $sql="SELECT o.* FROM operations o LEFT JOIN markets m ON m.id=o.market_id
                        WHERE o.account_id=? AND o.kind='deposit'
                        AND json_extract(o.metadata_json,'$.m3.transfer') IS NULL
                        AND json_extract(o.metadata_json,'$.m3.evidence.ndax_dust') IS NULL
                        AND (o.market_id IS NULL OR
                            ((json_extract(o.metadata_json,'$.m3.evidence.income') IS NOT NULL
                                OR json_extract(o.metadata_json,'$.m3.evidence.exchange_event') IS NOT NULL) AND o.price_basis IS NULL)
                            OR (json_extract(o.metadata_json,'$.m3.evidence.income') IS NULL
                                AND json_extract(o.metadata_json,'$.m3.evidence.exchange_event') IS NULL
                                AND EXISTS(SELECT 1 FROM ($sourceQuotes) q WHERE q.quote<>m.quote_currency
                                    AND json_extract(o.metadata_json,'$.m3.fx_rates.' || q.quote) IS NULL)))";
                    $storedDeposits=array_column($this->accounting->rows($sql,[$id,...$params]),null,'exchange_operation_id');
                    $cache->put($id,$token,$storedDeposits);
                }
                $deposits=[];
                $lookup=$this->db->pdo()->prepare("SELECT * FROM operations WHERE account_id=? AND exchange_operation_id=? AND kind='deposit'");
                foreach ($batch['operations'] as $op) {
                    if ($op['kind']!=='deposit' || isset($op['ndax_dust'])) { continue; }
                    $deposits[$op['id']]=$op;
                    if (!isset($storedDeposits[$op['id']])) {
                        $lookup->execute([$id,$op['id']]);$existing=$lookup->fetch();$lookup->closeCursor();
                        if ($existing) { $storedDeposits[$op['id']]=$existing; }
                    }
                }
                // Missing rates remain pending even outside the exchange overlap.
                // A newly discovered sender denomination invalidates this work set.
                foreach ($storedDeposits as $operationId=>$row) {
                    $deposits[$operationId]??=['id'=>$operationId,'currency'=>$row['currency'],
                        'timestamp'=>Numbers::ms($row['occurred_at'])];
                }
                // Currency attribution can register a market and advance our
                // own revision. Finish it before the first asynchronous price
                // read so a later external change cannot be rebased away.
                $depositMarkets=[];
                foreach ($deposits as $op) {
                    $existing=$storedDeposits[$op['id']]??null;
                    $meta=$existing===null?[]:Numbers::decode($existing['metadata_json'])['m3']??[];
                    if (isset($meta['transfer']) || isset($meta['evidence']['ndax_dust'])) { continue; }
                    $depositMarkets[$op['id']]=($existing['market_id']??null)!==null
                        ?$this->accounting->rows('SELECT * FROM markets WHERE id=? AND account_id=?',[$existing['market_id'],$id])[0]
                        :$this->accounting->currencyMarket($id,$op['currency'],$account);
                }
                $unchanged=FinancialGeneration::snapshot($this->db);
                $pricing=['deposits_total'=>count($deposits),'deposits_finished'=>0];
                $this->report($id,['stage'=>'deposit_pricing','pricing'=>$pricing],$progress);
                foreach ($deposits as $op) {
                    $this->requireOpen();
                    $pricing['deposit']=['ref'=>substr(hash('sha256',(string)$op['id']),0,16),
                        'currency'=>$op['currency'],'at_ms'=>$op['timestamp']];
                    $this->report($id,['stage'=>'deposit_pricing','pricing'=>$pricing],$progress);
                    try {
                        $existing=$storedDeposits[$op['id']]??null;
                        $meta=$existing===null?[]:Numbers::decode($existing['metadata_json'])['m3']??[];
                        if (isset($meta['transfer']) || isset($meta['evidence']['ndax_dust'])) { continue; }
                        $market=$depositMarkets[$op['id']]??null;
                        if ($market===null) { continue; }
                        $event=$op['exchange_event']??$meta['evidence']['exchange_event']??null;
                        $income=isset($op['income']) || isset($meta['evidence']['income']) || $event!==null;
                        if ($existing===null || ($income && $existing['price_basis']===null)) {
                            if (isset($event['debit'])) {
                                $debit=$event['debit'];
                                $rate=await($prices->estimate($debit['currency'],$market['quote_currency'],$debit['timestamp']));
                                if ($rate!==null) { $batch['movement_rates'][$op['id']]=$rate+['asset'=>$debit['currency']]; }
                            } else {
                                $batch['prices'][$op['id']]=await($prices->estimate($op['currency'],$market['quote_currency'],$op['timestamp']));
                            }
                        }
                        // Income belongs to receipt time; it is never a
                        // candidate for source-wallet transfer cost attribution.
                        if ($income) { continue; }
                        $otherAccounts=array_filter($this->settings['accounts'],static fn($a)=>$a['account_id']!==$id);
                        $sourceQuotes=array_merge(array_column($otherAccounts,'valuation_quote'),
                            array_column($this->accounting->rows('SELECT DISTINCT quote_currency FROM markets WHERE base_currency=? AND account_id<>?',[$op['currency'],$id]),'quote_currency'));
                        foreach (array_unique($sourceQuotes) as $sourceQuote) {
                            if ($sourceQuote===$market['quote_currency'] || isset($meta['fx_rates'][$sourceQuote])
                                || isset($batch['transfer_rates'][$op['id']][$sourceQuote])) { continue; }
                            $rate=await($prices->estimate($sourceQuote,$market['quote_currency'],$op['timestamp']));
                            if ($rate!==null) { $batch['transfer_rates'][$op['id']][$sourceQuote]=$rate; }
                        }
                    } finally {
                        ++$pricing['deposits_finished'];
                        $this->report($id,['stage'=>'deposit_pricing','pricing'=>$pricing],$progress);
                    }
                }
                if (!$compatible || !$compatible($id,$unchanged,FinancialGeneration::snapshot($this->db))) {
                    $this->assertUnchanged($id,$unchanged);
                }
            } finally {
                $prices->close();
                unset($this->priceTasks[$id]);
            }
            $this->requireOpen();
            return $batch;
        })();
    }

    /**
     * Finish transfer attribution before publishing the target revision.
     * A link may change several accounts, including an archived transfer chain.
     * Only this account has a freshly captured wallet; other accounts stay
     * invalidated until their own authoritative synchronization completes.
     */
    public function apply(string $id,array $batch,array $account,?Closure $progress=null,?FinancialLease $owner=null):array
    {
        $this->requireOpen();
        $this->requireArchiveData();
        $owner?->assertHeld($this->db,$id);
        $others=null;
        $before=$this->revisions();
        try {
            return $this->db->transaction(function()use($id,$batch,$account,$progress,$before,$owner,&$others):array {
                $profitUpgraded=ProfitUpgrade::apply($this->db,$this->dataDir,$this->settings);
                $this->stage($id,'reconcile_account',$progress);
                $result=$this->reconciler->apply($id,$batch,$account);
                $appliedRevision=$this->db->revision($id);
                $this->stage($id,'transfer_matching',$progress);
                $transfers=new Transfers($this->db,$this->settings,$this->dataDir);
                $links=$transfers->autoLink();
                $candidates=$transfers->candidates();
                $blocks=[];$blockedAccounts=[];
                foreach ($links as $link) {
                    if ($link['linked']??false) { continue; }
                    foreach ([$link['withdrawal']??'',$link['deposit']??''] as $operation) {
                        foreach ($this->accounting->rows('SELECT account_id,market_id FROM operations WHERE id=?',[$operation]) as $row) {
                            $blockedAccounts[$row['account_id']]=true;
                            if ($row['market_id']!==null) { $blocks[$row['market_id']]='transfer_investigation_required'; }
                        }
                    }
                }
                $this->stage($id,'final_reconciliation',$progress);
                if ($this->db->revision($id)!==$appliedRevision) {
                    // Reuses the captured wallet and prepared evidence, never
                    // makes a second history request or estimates a new price.
                    $result=$this->reconciler->apply($id,$batch,$account);
                }
                if (($result['invalidation_generation']??null)!==FinancialGeneration::current($this->db,$id)) {
                    throw new RuntimeException('Financial state changed during preparation.');
                }
                $final=(new Ledger($this->db))->accountState($id);
                $result['reconciled']=$result['reconciled'] && $final['reconciled'];
                $affected=[];
                foreach ($this->revisions() as $other=>$revision) {
                    if (($before[$other]??null)!==$revision) { $affected[]=$other; }
                }
                // BEGIN IMMEDIATE protects tentative changes. Acquire every
                // additional wallet before publishing or roll the whole write back.
                if ($owner && ($extra=array_diff($affected,[$id]))) {
                    $others=FinancialLease::acquire($this->db,$extra);
                }
                return $result+['profit'=>Profit::identity(),'profit_baseline_upgraded'=>$profitUpgraded,'transfer_links'=>$links,'transfer_candidates'=>$candidates,
                    'transfer_blocks'=>$blocks,'transfer_blocked_accounts'=>array_keys($blockedAccounts),
                    'affected_accounts'=>$affected,'prepared_revision'=>$final['revision']];
            });
        } catch (Throwable $error) {
            // The financial transaction rolls back, but stale readiness must
            // never survive a failed preparation attempt.
            $this->reconciler->invalidate($id);
            throw $error;
        } finally { $others?->close(); }
    }

    private function revisions():array
    {
        return array_map('intval',array_column($this->accounting->rows(
            'SELECT id,revision FROM exchange_accounts ORDER BY id'),'revision','id'));
    }

    private function assertUnchanged(string $account,array $expected):void
    {
        if ($expected!==FinancialGeneration::snapshot($this->db)) {
            $this->reconciler->invalidate($account);
            throw new RuntimeException('Financial state changed during preparation.');
        }
    }

    private function stage(string $account,string $stage,?Closure $progress):void
    {
        $this->report($account,['stage'=>$stage],$progress);
    }

    private function report(string $account,array $state,?Closure $progress):void
    {
        $unchanged=FinancialGeneration::snapshot($this->db);
        $progress?->__invoke($state);
        $this->assertUnchanged($account,$unchanged);
    }

    public function progress(string $account,?int $now=null):array
    {
        return isset($this->priceTasks[$account])?$this->priceTasks[$account]->progress($now):[];
    }

    private function requireOpen():void
    {
        if ($this->closed) { throw new RuntimeException('Financial preparation is closed.'); }
    }

    private function requireArchiveData():void
    {
        if ($this->dataDir===null && (new History($this->db,''))->hasArchives()) {
            throw new RuntimeException('Archived financial preparation requires the client data directory.');
        }
    }

    public function close():void
    {
        $this->closed=true;
        foreach ($this->priceTasks as $prices) { $prices->close(); }
        $this->priceTasks=[];
    }
}
