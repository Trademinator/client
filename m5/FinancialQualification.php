<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\{Accounting,Reconciler,TransferReviews,MovementReviews,MovementDecisions,FinancialGeneration,FinancialLease,FinancialPreparation};
use function React\Async\await;

/** Replays read-only account evidence using M3, exclusively on a disposable qualification ledger. */
final class FinancialQualification
{
    public function __construct(private readonly QualificationLedger $copy,private readonly ExchangePort $exchange,
        private readonly Closure $snapshot,private readonly ?FinancialPreparation $preparation=null,
        private readonly ?object $publicClient=null) {}

    public function check(array $market,array $settings,?Closure $progress=null):array
    {
        $this->preparation?->assertScope($this->copy->database(),$this->copy->dataDirectory());
        $lease=$this->preparation===null?null:FinancialLease::acquire($this->copy->database());
        try { return $this->inspect($market,$settings,$progress); }
        finally { $lease?->close(); }
    }

    private function inspect(array $market,array $settings,?Closure $progress):array
    {
        $m=Journal::market($market);$id=$m['account_id'];$db=$this->copy->database();
        $ledger=new Ledger($db);$accounting=new Accounting($db);$reconciler=new Reconciler($db);
        $account=$accounting->rows('SELECT exchange FROM exchange_accounts WHERE id=?',[$id])[0]??null;
        if (($settings['account_id']??null)!==$id || ($account['exchange']??null)!==$m['exchange']) {
            throw new RuntimeException('Qualification requires an existing, correctly scoped ledger account.');
        }
        $registered=$accounting->rows('SELECT id,state FROM markets WHERE account_id=? AND symbol=?',[$id,$m['symbol']])[0]??null;
        $context=$reconciler->context($id,$settings);
        $context['transfer_since_ms']=$context['since_ms'];
        $context['symbols']=array_values(array_unique([...$context['symbols'],$m['symbol']]));
        $generation=$this->preparation===null?null:FinancialGeneration::snapshot($db);
        $batch=null;
        $probe=new ReadOnlyQualification($this->exchange,function(string $accountId,array $context)use(&$batch,$progress,$db):array {
            $progress?->__invoke('account_history');
            $batch=(new MovementDecisions($db))->prepare($accountId,($this->snapshot)($accountId,$context));
            return $batch;
        });
        $progress?->__invoke('market_rules_and_wallet');
        $report=$probe->check($m,$context);
        if ($generation!==null && $generation!==FinancialGeneration::snapshot($db)) {
            throw new RuntimeException('Financial evidence changed during snapshot capture.');
        }
        $preparationReport=$this->preparation===null?[]:[
            'financial_preparation'=>'needs_review','financial_preparation_scope'=>'isolated_copy',
            'pricing_policy'=>'shared_m3_historical_valuation','new_transfer_matching'=>'not_run',
            'production_financial_preparation'=>'not_qualified',
        ];
        if (isset($batch['movement_input'])) {
            $report['movement_proposals']=array_slice($batch['movement_proposals'],0,100);
            $report['movement_proposal_count']=count($batch['movement_proposals']);
            $report['operator_confirmed_postings']=$batch['operator_confirmed_postings'];
        }
        if (!is_array($batch['operations']??null)) { throw new RuntimeException('Account transfer evidence is incomplete.'); }
        // Surface ALL ambiguous Kraken ledger rows before M3's deliberate
        // fail-closed unclassified-movement gate. No partial financial replay.
        if (($m['exchange']==='kraken' && ($batch['kraken_ledger_review_count']??0)>0)
            || (isset($batch['movement_input']) && $batch['unclassified_movements']!==[])) {
            (new MovementReviews($db))->observeLedgerMovements($id,$batch);
            return array_replace($report,['status'=>'needs_review','stage'=>$m['exchange']==='kraken'?'kraken_ledger_review':'movement_review',
                'source_ledger_modified'=>false,'isolated_replay'=>false,
                'm3_wallet_reconciled'=>false,'m3_inventory_balanced'=>null,
                'pending_movement_reviews'=>(new MovementReviews($db))->pending($id,1)['count'],
                'history_boundary_ms'=>$context['since_ms'],
                'transfer_evidence_count'=>count(array_filter($batch['operations'],static fn($op)=>!isset($op['income']) && !isset($op['exchange_event']))),
                'financial_replay'=>'not_run_unclassified_ledger_movements',
                'pricing_policy'=>'existing_ledger_basis_only','production_financial_preparation'=>'not_qualified',
                'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],$preparationReport);
        }
        // The original evidence-only diagnostic retains stored basis. The explicit
        // preparation diagnostic runs the shared pipeline on this same private copy.
        if ($this->preparation===null) {
            $progress?->__invoke('m3_inventory_validation');
            $reconciler->validateInventory($id,$batch,$settings);
            $progress?->__invoke('m3_ledger_replay');
            $result=$reconciler->apply($id,$batch,$settings);
        } else {
            $lastStage=null;
            $notify=static function(array $state)use($progress,&$lastStage):void {
                $stage='m3_'.$state['stage'];
                if ($stage!==$lastStage) { $lastStage=$stage;$progress?->__invoke($stage); }
            };
            $batch=await($this->preparation->prepare($id,$batch,$settings,$this->publicClient,$notify));
            $result=$this->preparation->apply($id,$batch,$settings,$notify);
            if (($result['invalidation_generation']??null)!==FinancialGeneration::current($db,$id)) {
                throw new RuntimeException('Financial evidence changed during final reconciliation.');
            }
            // Historical lookups may take time. Reconfirm actual exchange state
            // after preparation, as the production execution coordinator does.
            $progress?->__invoke('m3_wallet_confirmation');
            $finalGeneration=FinancialGeneration::snapshot($db);
            $expectedOpen=[];
            foreach ($batch['orders'] as $order) {
                if (($order['symbol']??null)===$m['symbol'] && in_array($order['status']??null,['open','partially_filled'],true)) {
                    $expectedOpen[]=(string)$order['id'];
                }
            }
            $actualOpen=$this->exchange->openOrders($m);
            sort($expectedOpen,SORT_STRING);sort($actualOpen,SORT_STRING);
            $wallet=$this->exchange->balances($m);
            if ($actualOpen!==$expectedOpen || !BalanceSnapshot::same($wallet,$batch['balances'])
                || $finalGeneration!==FinancialGeneration::snapshot($db)) {
                $reconciler->invalidate($id);
                throw new RuntimeException('Exchange wallet or orders changed during financial preparation.');
            }
        }
        $state=$ledger->accountState($id);
        $marketState=null;
        if ($registered!==null) { $marketState=$ledger->marketState($registered['id']); }
        $costKnown=$marketState!==null && $marketState['acquisition_cost_known']===true;
        $noUnmatched=$marketState!==null && bccomp($marketState['unmatched_sell_quantity'],'0',24)===0;
        $reconciled=($result['reconciled']??null)===true && $state['reconciled']===true;
        // A conversion hold is scoped to the received currency. Independent
        // unknown lot costs retain the original account-wide qualification gate.
        $unpriced=count(array_filter($state['markets'],static fn($s)=>!$s['acquisition_cost_known']
            && array_filter($s['lots'],static fn($lot)=>$lot['acquisition_cost']===null)));
        $held=count(array_filter($state['markets'],static fn($s)=>!$s['acquisition_cost_known']))-$unpriced;
        $pendingTransfers=(new TransferReviews($db))->pending($id,1)['count'];
        $pendingMovements=(new MovementReviews($db))->pending($id,1)['count'];
        $ready=$reconciled && ($registered['state']??null)==='ACTIVE' && $costKnown && $noUnmatched
            && $pendingMovements===0 && $pendingTransfers===0 && $unpriced===0
            && ($this->preparation===null || $marketState['open_orders']===0)
            && !isset($result['transfer_blocks'][$registered['id']??''])
            && !in_array($id,$result['transfer_blocked_accounts']??[],true)
            && ($m['exchange']!=='kraken' || ($batch['kraken_transfer_history_verified']??null)===true);
        if ($this->preparation!==null) {
            $preparationReport=array_replace($preparationReport,[
                'financial_preparation'=>$ready?'passed':'needs_review',
                'new_transfer_matching'=>'completed',
                'transfer_links_created'=>count(array_filter($result['transfer_links']??[],static fn($link)=>($link['linked']??false)===true && !($link['idempotent']??false))),
                'transfer_candidate_count'=>count($result['transfer_candidates']??[]),
                'transfer_block_count'=>count($result['transfer_blocks']??[]),
                'affected_account_count'=>count($result['affected_accounts']??[]),
                'financial_handoff'=>'shared_lease_and_generation_verified',
                'wallet_confirmed_after_preparation'=>true,
                'production_financial_preparation'=>$ready?'verified_in_isolated_copy':'not_qualified',
            ]);
        }
        return array_replace($report,[
            'status'=>$ready?($this->preparation===null?'read_only_evidence_passed':'financial_preparation_passed'):'needs_review',
            'source_ledger_modified'=>false,'isolated_replay'=>true,
            'history_boundary_ms'=>$context['since_ms'],
            'transfer_evidence_count'=>count(array_filter($batch['operations'],static fn($op)=>!isset($op['income']) && !isset($op['exchange_event']))),
            'historical_orders_count'=>$batch['history_only_orders']??0,
            'partial_order_count'=>count(array_filter($batch['orders'],static fn($o)=>isset($o['amount'],$o['filled'])
                && bccomp($o['filled'],'0',24)>0 && bccomp($o['filled'],$o['amount'],24)<0)),
            'm3_wallet_reconciled'=>$reconciled,
            'm3_inventory_balanced'=>$state['inventory_balanced'],
            'wallet_discrepancy_count'=>count($result['discrepancies']??[]),
            'market_registered'=>$registered!==null,'market_state'=>$registered['state']??null,
            'market_acquisition_cost_known'=>$costKnown,'market_no_unmatched_sells'=>$noUnmatched,
            'markets_with_unknown_cost'=>$unpriced,'markets_pending_conversion_cost'=>$held,'pending_transfer_reviews'=>$pendingTransfers,
            'pending_movement_reviews'=>$pendingMovements,
            'pricing_policy'=>'existing_ledger_basis_only','new_transfer_matching'=>'not_run',
            'production_financial_preparation'=>'not_qualified','exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0,
        ],$preparationReport);
    }
}
