<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M3\CryptocomHistory;

/** Produces read-only evidence, NEVER a trading permission or a write probe. */
final class ReadOnlyQualification
{
    public function __construct(private readonly ExchangePort $exchange,private readonly Closure $snapshot) {}
    public function check(array $market,array $context):array
    {
        $m=Journal::market($market);
        $started=(int)floor(microtime(true)*1000);
        $rules=$this->exchange->rules($m);
        $open=$this->exchange->openOrders($m);
        foreach ($open as $id) {
            $row=$this->exchange->order($m,$id);
            if (($row['id']??null)!==$id || ($row['symbol']??null)!==$m['symbol']) {
                throw new RuntimeException('Order read-only identity check failed.');
            }
            $context['known_orders'][$id]=$m['symbol'];
        }
        $wallet=$this->exchange->balances($m);
        $batch=($this->snapshot)($m['account_id'],$context);
        if (($batch['complete']??null)!==true || !is_int($batch['started_at_ms']??null) || $batch['started_at_ms']<$started
            || !is_int($batch['at_ms']??null) || $batch['at_ms']<$batch['started_at_ms']
            || !is_array($batch['orders']??null) || !is_array($batch['trades']??null)
            || !is_array($batch['balances']??null) || !BalanceSnapshot::same($batch['balances'],$wallet)) {
            throw new RuntimeException('Read-only account history/balance evidence incomplete or changed.');
        }
        if ($m['exchange']==='kraken' && ($batch['kraken_trade_ledger_verified']??null)!==true) {
            throw new RuntimeException('Kraken requires verified actual trade ledger fee evidence.');
        }
        if ($m['exchange']==='cryptocom') {
            CryptocomHistory::requireSnapshot($batch,$context);
        }
        $known=array_column($batch['orders'],'id');
        $snapshotOpen=[];
        foreach ($batch['orders'] as $order) {
            if (($order['symbol']??null)===$m['symbol'] && in_array($order['status']??null,['open','partially_filled'],true)) {
                $snapshotOpen[]=(string)$order['id'];
            }
        }
        sort($open,SORT_STRING);sort($snapshotOpen,SORT_STRING);
        if ($open!==$snapshotOpen) { throw new RuntimeException('Market open-order evidence changed during read-only qualification.'); }
        $confirmedOpen=$this->exchange->openOrders($m);sort($confirmedOpen,SORT_STRING);
        if ($confirmedOpen!==$open || !BalanceSnapshot::same($this->exchange->balances($m),$wallet)) {
            throw new RuntimeException('Market orders or wallet changed after the account snapshot.');
        }
        foreach ($open as $id) {
            if (!in_array($id,$known,true)) { throw new RuntimeException('Read-only history omitted an observed order.'); }
        }
        // Expose counts and capability status, never private balances or trade details.
        return $m+['read_only_snapshot_verified'=>true,'order_evidence_count'=>count($batch['orders']),
            'trade_evidence_count'=>count($batch['trades']),'open_order_count'=>count($open),
            'buy_gtd'=>$rules['buy_gtd'],'highest_fee'=>$rules['highest_fee'],'fee_source'=>$rules['fee_source']??null,
            'market_status'=>$rules['market_status']??null,'fee_side_evidence'=>$rules['fee_side_evidence']??null,
            'fee_rounding_status'=>$rules['fee_rounding_status']??null,'live_fee_policy_ready'=>$rules['live_fee_policy_ready']??true,
            'trade_ledger_fee_verified'=>$batch['kraken_trade_ledger_verified']??null,
            'transfer_history_verified'=>$batch['kraken_transfer_history_verified']??null,
            'read_only_stage'=>'requires_operator_review','controlled_live'=>'not_run','live_execution_qualified'=>false]
            + ($m['exchange']==='kraken'?array_intersect_key($batch,array_flip([
                'kraken_funding_ledger_verified','kraken_ledger_entry_count','kraken_ledger_summary',
                'kraken_posting_check','kraken_posting_discrepancy_count','kraken_fork_checks',
                'kraken_staking_credit_count','kraken_fork_credit_count',
                'kraken_income_credit_count','kraken_ledger_review_count','kraken_ledger_reviews',
            ])):[])
            + ($m['exchange']==='cryptocom'?array_intersect_key($batch,array_flip([
                'cryptocom_history_coverage','cryptocom_trade_ledger_verified','cryptocom_ledger_entry_count',
                'cryptocom_funding_effects_verified','cryptocom_funding_verification',
                'cryptocom_funding_identity_verified',
            ])):[]);
    }
}
