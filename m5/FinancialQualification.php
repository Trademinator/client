<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\{Accounting,Reconciler,TransferReviews,MovementReviews,MovementDecisions};

/** Replays read-only account evidence using M3, exclusively on a disposable qualification ledger. */
final class FinancialQualification
{
    public function __construct(private readonly QualificationLedger $copy,private readonly ExchangePort $exchange,
        private readonly Closure $snapshot) {}

    public function check(array $market,array $settings,?Closure $progress=null):array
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
        $batch=null;
        $probe=new ReadOnlyQualification($this->exchange,function(string $accountId,array $context)use(&$batch,$progress,$db):array {
            $progress?->__invoke('account_history');
            $batch=(new MovementDecisions($db))->prepare($accountId,($this->snapshot)($accountId,$context));
            return $batch;
        });
        $progress?->__invoke('market_rules_and_wallet');
        $report=$probe->check($m,$context);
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
            return $report+['status'=>'needs_review','stage'=>$m['exchange']==='kraken'?'kraken_ledger_review':'movement_review',
                'source_ledger_modified'=>false,'isolated_replay'=>false,
                'm3_wallet_reconciled'=>false,'m3_inventory_balanced'=>null,
                'pending_movement_reviews'=>(new MovementReviews($db))->pending($id,1)['count'],
                'history_boundary_ms'=>$context['since_ms'],
                'transfer_evidence_count'=>count(array_filter($batch['operations'],static fn($op)=>!isset($op['income']) && !isset($op['exchange_event']))),
                'financial_replay'=>'not_run_unclassified_ledger_movements',
                'pricing_policy'=>'existing_ledger_basis_only','production_financial_preparation'=>'not_qualified',
                'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0];
        }
        // Existing deposit basis and links are retained in the copy. New price or
        // cross-account transfer evidence is deliberately NOT invented or fetched
        // by this diagnostic; production preparation is still a separate gate.
        $progress?->__invoke('m3_inventory_validation');
        $reconciler->validateInventory($id,$batch,$settings);
        $progress?->__invoke('m3_ledger_replay');
        $result=$reconciler->apply($id,$batch,$settings);
        $state=$ledger->accountState($id);
        $marketState=null;
        if ($registered!==null) { $marketState=$ledger->marketState($registered['id']); }
        $costKnown=$marketState!==null && $marketState['acquisition_cost_known']===true;
        $noUnmatched=$marketState!==null && bccomp($marketState['unmatched_sell_quantity'],'0',24)===0;
        $reconciled=($result['reconciled']??null)===true && $state['reconciled']===true;
        $unpriced=count(array_filter($state['markets'],static fn($s)=>!$s['acquisition_cost_known']));
        $pendingTransfers=(new TransferReviews($db))->pending($id,1)['count'];
        $pendingMovements=(new MovementReviews($db))->pending($id,1)['count'];
        $ready=$reconciled && ($registered['state']??null)==='ACTIVE' && $costKnown && $noUnmatched
            && $pendingMovements===0 && $pendingTransfers===0 && $unpriced===0
            && ($m['exchange']!=='kraken' || ($batch['kraken_transfer_history_verified']??null)===true);
        return $report+[
            'status'=>$ready?'read_only_evidence_passed':'needs_review',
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
            'markets_with_unknown_cost'=>$unpriced,'pending_transfer_reviews'=>$pendingTransfers,
            'pending_movement_reviews'=>$pendingMovements,
            'pricing_policy'=>'existing_ledger_basis_only','new_transfer_matching'=>'not_run',
            'production_financial_preparation'=>'not_qualified','exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0,
        ];
    }
}
