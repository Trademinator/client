<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;

/** Candidate descriptions only. No rule in this class approves a posting. */
final class MovementProposals
{
    /** Returns private evidence, never send it to status/log/qualification output. */
    public static function discover(string $account,string $exchange,array $batch): array
    {
        $scope=$batch['movement_scope']??[];
        if (($batch['complete']??null)!==true || ($scope['account']??null)!==$account
            || ($scope['exchange']??null)!==$exchange || ($scope['since_ms']??null)!==0) {
            return [];
        }
        $rows=$batch['unclassified_movements']??[];
        $seen=$eligible=$groups=[];
        foreach ($rows as $row) {
            $source=$row['source_ref']??'';
            if (!is_string($source) || !preg_match('/^[a-f0-9]{64}$/D',$source) || isset($seen[$source])) {
                throw new RuntimeException('Invalid or duplicate movement evidence.');
            }
            $seen[$source]=true;
            if (($row['kind']??null)!=='transfer' || ($row['fee_present']??null)!==false
                || !in_array($row['direction']??null,['in','out'],true)
                || !preg_match('/^[a-f0-9]{64}$/D',$row['reference_hash']??'')
                || str_contains(Normalize::currency($row['currency']),'.')
                || bccomp(Numbers::decimal($row['amount']),'0',24)<=0) { continue; }
            Normalize::timestamp($row);
            if (($row['reference_group_size']??null)===2) {
                $groups[$row['reference_hash']][]=$row;
            } elseif (($row['reference_group_size']??null)===1) { $eligible[]=$row; }
        }
        $events=[];
        if ($exchange==='kraken') {
            if (($batch['kraken_funding_ledger_verified']??false)!==true
                || ($batch['kraken_trade_ledger_verified']??false)!==true
                || ($batch['kraken_posting_check']??null)!=='matched_from_zero'
                || ($batch['kraken_posting_discrepancy_count']??null)!==0
                || ($batch['kraken_ledger_review_count']??null)!==count($rows)) { return []; }
            $events=self::kraken($rows,$eligible,$batch['kraken_fork_checks']??[]);
        } else {
            // Unified CCXT ledger fallback. Never pair by currency and timing alone.
            foreach ($groups as $pair) {
                if (count($pair)!==2) { continue; }
                [$a,$b]=$pair;
                [$out,$in]=$a['direction']==='out'?[$a,$b]:[$b,$a];
                if ($out['direction']!=='out' || $in['direction']!=='in' || $out['currency']===$in['currency']
                    || $out['timestamp']>$in['timestamp']) { continue; }
                $events[]=self::event('conversion','shared_ledger_reference',[$out,$in],['shared_reference'=>true]);
            }
        }
        $result=$used=[];
        foreach ($events as $candidate) {
            foreach ($candidate['postings'] as $row) {
                if (isset($used[$row['source_ref']])) { throw new RuntimeException('Overlapping movement proposals.'); }
                $used[$row['source_ref']]=true;
            }
            $event=['version'=>1,'account'=>$account,'exchange'=>$exchange]+$candidate;
            $result[hash('sha256',Numbers::json($event))]=$event;
        }
        ksort($result);
        return $result;
    }

    private static function event(string $kind,string $rule,array $rows,array $facts): array
    {
        return ['kind'=>$kind,'rule'=>$rule,'facts'=>$facts+[
            'basis_policy'=>$kind==='hard_fork'?'market_value_at_receipt':'debited_value_per_net_unit',
            'fee_policy'=>'use_posted_amounts_once',
        ],'postings'=>$rows];
    }

    private static function kraken(array $all,array $rows,array $checks): array
    {
        $events=[];
        // Dates delimit candidate searches. Kraken's notices do not link the
        // individual entries. Require the operator to verify BOTH legs.
        foreach ([
            ['BSV','BTC','2019-12-07','2019-12-09',60000,'conversion','kraken_bsv_delisting'],
            ['ETHW','USDC','2026-03-01','2026-03-15',7*86400000,'liquidation','kraken_ethw_delisting'],
        ] as [$sold,$received,$start,$end,$span,$kind,$rule]) {
            $from=strtotime($start.' UTC')*1000;
            $until=strtotime($end.' UTC')*1000;
            $window=array_values(array_filter($all,static fn($r)=>$r['timestamp']>=$from && $r['timestamp']<$until
                && in_array($r['currency'],[$sold,$received],true)));
            if (count($window)!==2) { continue; }
            [$a,$b]=$window;
            [$out,$in]=$a['direction']==='out'?[$a,$b]:[$b,$a];
            $gap=$in['timestamp']-$out['timestamp'];
            if ($gap<0 || $gap>$span || $out['currency']!==$sold || $in['currency']!==$received
                || $out['direction']!=='out' || $in['direction']!=='in' || ($out['balance_cleared']??null)!==true
                || !in_array($out,$rows,true) || !in_array($in,$rows,true)
                || $out['reference_hash']===$in['reference_hash']) { continue; }
            foreach ([$out,$in] as $r) {
                if ($r['reason']!=='transfer_origin_unresolved' || $r['ledger_type']!=='transfer'
                    || $r['ledger_subtype']!=='' || str_contains($r['asset'],'.')) { continue 2; }
            }
            foreach ($all as $r) {
                if ($r['timestamp']>=$out['timestamp'] && $r['timestamp']<=$in['timestamp']
                    && $r!==$out && $r!==$in) { continue 2; }
            }
            $events[]=self::event($kind,$rule,[$out,$in],[
                'shared_reference'=>false,'debit_clears_balance'=>true,
                'gap_seconds'=>intdiv($gap,1000),'explicit_fee'=>false,
                'requires_confirmation'=>'verify_proceeds_belong_to_debit',
            ]);
        }
        $eth=$checks['ETHW']??[];
        if (($eth['parent']??null)!=='ETH' || ($eth['credit_count']??null)!==1
            || ($eth['recognized']??null)!==false || ($eth['cutoff_activity']??null)!==false
            || ($eth['fee_present']??null)!==false || ($eth['from_futures']??null)!==true
            || ($eth['quantity_comparison']??null)!=='credit_smaller'
            || ($eth['matches_truncation_at_posted_scale']??null)!==true) { return $events; }
        foreach (['parent_sources_verified','parent_balance_verified','isolated_reference',
            'unique_first_posting','receipt_balance_verified'] as $key) {
            if (($eth[$key]??null)!==true) { return $events; }
        }
        foreach ($rows as $r) {
            if ($r['currency']==='ETHW' && $r['asset']==='ETHW' && $r['ledger_type']==='transfer'
                && $r['direction']==='in' && $r['ledger_subtype']==='spotfromfutures'
                && $r['reason']==='futures_wallet_basis_required'
                && $r['timestamp']>=1663286400000 && $r['timestamp']<1663459200000) {
                $events[]=self::event('hard_fork','kraken_ethw_distribution',[$r],[
                    'parent'=>'ETH','parent_balance_verified'=>true,'quantity_comparison'=>'credit_smaller',
                    'matches_truncation_at_posted_scale'=>true,'ledger_subtype'=>'spotfromfutures',
                    'requires_confirmation'=>'verify_new_fork_credit_exclude_wallet_transfer',
                ]);
            }
        }
        return $events;
    }

    /** Bind the actual debit and net credit. A possible embedded fee is never debited again. */
    public static function operations(string $id,array $proposal): array
    {
        $out=[];
        foreach ($proposal['postings'] as $posting) {
            $credit=$posting['direction']==='in';
            $kind=$credit?'deposit':'withdrawal';
            $event=['id'=>$id,'kind'=>$proposal['kind'],'rule'=>$proposal['rule'],
                'source_ref'=>$posting['source_ref'],'direction'=>$posting['direction'],'operator_confirmed'=>true];
            if ($credit && count($proposal['postings'])===2) {
                $event['debit']=array_intersect_key($proposal['postings'][0],array_flip(['currency','amount','timestamp']));
            }
            $op=['id'=>$kind.':exchange-event:'.$posting['source_ref'],'kind'=>$kind,
                'currency'=>$posting['currency'],'amount'=>$posting['amount'],'timestamp'=>$posting['timestamp'],
                'fees'=>[],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null,'exchange_event'=>$event];
            $out[$op['id']]=$op;
        }
        return $out;
    }
}
