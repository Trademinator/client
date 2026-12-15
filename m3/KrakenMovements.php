<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;

/**
 * Map Kraken's full wallet ledger without inventing trade/funding identities.
 * Acquisition credits use the existing positive-operation storage primitive;
 * their immutable provenance is income, never an external transfer.
 */
final class KrakenMovements
{
    /** Internal identifiers are never emitted by the diagnostic projection. */
    public static function audit(array $entries,array $funding,array $wallet,int $since):array
    {
        $summary=[];$reviews=[];$credits=[];$fundingEntries=[];$refGroups=[];
        foreach ($entries as $row) {
            if ($row['referenceId']!==null) { $refGroups[$row['referenceId']][]=$row['id']; }
        }
        foreach ($entries as $row) {
            $type=$row['type'];$subtype=$row['subtype'];$currency=$row['currency'];
            $key=$type.' | '.($subtype===''?'-':$subtype).' | '.$row['asset'].' | '.$row['direction'];
            $summary[$key]=($summary[$key]??0)+1;
            if ($type==='trade') { continue; }
            $amount=$row['amount'];$fee=$row['fee'];
            if (bccomp($amount,'0',24)===0 && bccomp($fee,'0',24)===0) { continue; }
            // CCXT may normalize a staked/rewards wallet asset to its base
            // symbol. Do not infer its scope or create a second acquisition.
            $plainAsset=!str_contains($row['asset'],'.');
            if (in_array($type,['deposit','withdrawal'],true) && $plainAsset
                && $subtype==='' && $row['referenceId']!==null
                && $row['direction']===($type==='deposit'?'in':'out')
                && bccomp($amount,'0',24)>0) {
                $identity=$type.':'.$row['referenceId'];
                if (isset($fundingEntries[$identity])) {
                    // Several ledger postings for the same funding reference
                    // require explicit financial attribution, not overwrite.
                    $reviews[]=self::review($row,'funding_reference_repeated',$refGroups);
                } else { $fundingEntries[$identity]=$row; }
                continue;
            }
            // Kraken documents legacy staking entries and explicit reward
            // subtypes. Only a positive isolated credit in the managed
            // asset scope qualifies. Allocation, migration, reversals,
            // wallet aliases and shared-reference debits remain reviewable.
            $reward=($type==='staking' && in_array($subtype,['','reward'],true))
                || ($type==='earn' && $subtype==='reward');
            $isolated=$row['referenceId']===null || count($refGroups[$row['referenceId']])===1;
            if ($reward && $plainAsset && $isolated && $row['direction']==='in'
                && bccomp($amount,$fee,24)>0) {
                $credit=self::income($row);
                $credits[$credit['id']]=$credit;
                continue;
            }
            // A bare transfer is not proof of a fork, airdrop, OTC trade or
            // funding from another wallet. Even a known fork asset is not
            // enough. Keep the evidence separate from the financial ledger.
            $reason=match(true) {
                !$plainAsset=>'asset_wallet_scope_unresolved',
                $subtype==='spotfromfutures'||$subtype==='spottofutures'=>'futures_wallet_basis_required',
                $reward=>'reward_evidence_ambiguous',
                $type==='transfer'=>'transfer_origin_unresolved',
                default=>'unsupported_ledger_movement',
            };
            $reviews[]=self::review($row,$reason,$refGroups);
        }
        // Existing funding IDs and blockchain metadata are kept exactly as
        // returned by the funding reader, but verified against actual ledger
        // postings. An omitted/extra/mismatched posting cannot be certified.
        foreach ($fundingEntries as $id=>$row) {
            $op=$funding[$id]??null;
            if ($op===null) {
                $reviews[]=self::review($row,'funding_status_missing',$refGroups);
                continue;
            }
            $fee=$row['fee']==='0'?[]:[['currency'=>$row['currency'],'cost'=>$row['fee']]];
            if ($op['kind']!==$row['type'] || $op['currency']!==$row['currency']
                || bccomp($op['amount'],$row['amount'],24)!==0 || $op['fees']!==$fee) {
                $reviews[]=self::review($row,'funding_financial_mismatch',$refGroups);
            }
        }
        foreach ($funding as $id=>$op) {
            if (!isset($fundingEntries[$id])) {
                $reviews[]=self::review([
                    'id'=>'funding:'.$id,'referenceId'=>null,'type'=>$op['kind'],'subtype'=>'',
                    'asset'=>$op['currency'],'currency'=>$op['currency'],'timestamp'=>$op['timestamp'],
                    'direction'=>$op['kind']==='deposit'?'in':'out','amount'=>$op['amount'],'fee'=>'0',
                ],'funding_ledger_missing',$refGroups);
            }
        }
        $fundingVerified=!array_filter($reviews,static fn($r)=>str_starts_with($r['reason'],'funding_')
            || in_array($r['ledger_type'],['deposit','withdrawal'],true));
        $evidence=KrakenLedgerEvidence::inspect($entries,$wallet,$since,$fundingVerified,$refGroups);
        $forks=[];
        foreach ($evidence['forks'] as $match) {
            $credit=self::income($match['row'],$match['proof']);
            $forks[hash('sha256',$match['row']['id'])]=$credit;
        }
        // Only the exact verified posting can supersede a bare transfer review.
        $fingerprints=[];
        foreach ($reviews as $index=>$review) {
            $credit=$forks[$review['source_ref']]??null;
            if ($credit!==null && $review['reason']==='transfer_origin_unresolved') {
                $credits[$credit['id']]=$credit;
                $fingerprints[$credit['currency']]=hash('sha256',Numbers::json($credit));
                unset($reviews[$index]);
            }
        }
        usort($reviews,static fn($a,$b)=>[$a['timestamp'],$a['source_ref']]<=>[$b['timestamp'],$b['source_ref']]);
        ksort($summary,SORT_STRING);
        return ['credits'=>$credits,'reviews'=>$reviews,'summary'=>$summary,
            'funding_verified'=>$fundingVerified,'entry_count'=>count($entries),
            'fork_fingerprints'=>$fingerprints,
            'report'=>$evidence['report']+['kraken_fork_credit_count'=>count($fingerprints),
                'kraken_staking_credit_count'=>count($credits)-count($fingerprints)]];
    }

    private static function income(array $row,?array $proof=null):array
    {
        $credit=[
            'id'=>'deposit:kraken-income:'.$row['id'],'kind'=>'deposit',
            'currency'=>$row['currency'],'amount'=>$row['amount'],'fees'=>bccomp($row['fee'],'0',24)>0
                ?[['currency'=>$row['currency'],'cost'=>$row['fee']]]:[],
            'timestamp'=>$row['timestamp'],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null,
            'income'=>['kind'=>$proof===null?'staking_reward':'hard_fork','source'=>'kraken_ledger',
                'ledger_id'=>$row['id'],'ledger_type'=>$row['type'],'ledger_subtype'=>$row['subtype'],
                'asset'=>$row['asset'],'basis_policy'=>'market_value_at_receipt'],
        ];
        if ($proof!==null) { $credit['income']['fork']=$proof; }
        self::validateIncome($credit);
        return $credit;
    }

    private static function review(array $row,string $reason,array $groups):array
    {
        $amount=$row['amount'];
        $direction=$row['direction'];
        if (bccomp($amount,'0',24)===0) { $amount=$row['fee'];$direction='out'; }
        // Recognized deposit/withdrawal labels must not bypass the M3
        // unclassified-movement gate when their evidence is contradictory.
        $kind=MovementClassifier::safeKind($row['type']);
        if (in_array($kind,['deposit','withdrawal','trade','buy','sell','conversion','swap'],true)) { $kind='unknown'; }
        return ['source_ref'=>hash('sha256',$row['id']),'kind'=>$kind,
            'currency'=>$row['currency'],'amount'=>$amount,'timestamp'=>$row['timestamp'],'direction'=>$direction,
            'ledger_type'=>$row['type'],'ledger_subtype'=>$row['subtype'],'asset'=>$row['asset'],
            'reference_group'=>$row['referenceId']===null?null:substr(hash('sha256',$row['referenceId']),0,16),
            'reference_group_size'=>$row['referenceId']===null?1:count($groups[$row['referenceId']]??[]),
            'reference_hash'=>$row['referenceId']===null?null:hash('sha256',$row['referenceId']),
            'balance_cleared'=>isset($row['balance_after'])?bccomp($row['balance_after'],'0',24)===0:null,
            'fee_present'=>bccomp($row['fee'],'0',24)>0,'reason'=>$reason];
    }

    /** No raw IDs, amounts, balances, addresses, or transaction hashes. */
    public static function project(array $review):array
    {
        return ['ref'=>substr($review['source_ref'],0,16),'date'=>gmdate('Y-m-d',intdiv($review['timestamp'],1000))]
            +array_intersect_key($review,array_flip(['ledger_type','ledger_subtype','asset','currency','direction',
                'reference_group','reference_group_size','fee_present','reason']));
    }

    public static function validateIncome(array $op):void
    {
        $income=$op['income']??null;
        if (!is_array($income) || !in_array($income['kind']??null,['staking_reward','hard_fork'],true)
            || ($income['source']??null)!=='kraken_ledger' || ($income['basis_policy']??null)!=='market_value_at_receipt'
            || ($op['kind']??null)!=='deposit'
            || ($op['id']??null)!=='deposit:kraken-income:'.Normalize::id($income['ledger_id']??null)
            || Normalize::currency($income['asset']??null)!==$income['asset']
            || str_contains($income['asset'],'.')
            || !is_string($income['ledger_type']??null) || !is_string($income['ledger_subtype']??null)) {
            throw new RuntimeException('Invalid Kraken income evidence.');
        }
        $staking=($income['ledger_type']==='staking' && in_array($income['ledger_subtype'],['','reward'],true))
            || ($income['ledger_type']==='earn' && $income['ledger_subtype']==='reward');
        if ($income['kind']==='hard_fork' ? !KrakenLedgerEvidence::validFork($op) : (!$staking || isset($income['fork']))) {
            throw new RuntimeException('Invalid Kraken income evidence.');
        }
        foreach (['txid','address','tag','network'] as $field) {
            if (($op[$field]??null)!==null) { throw new RuntimeException('Invalid Kraken income evidence.'); }
        }
        $amount=Numbers::decimal($op['amount']??null);
        $fee='0';
        foreach (Normalize::fees($op) as $entry) {
            if ($entry['currency']!==$op['currency']) { throw new RuntimeException('Invalid Kraken income evidence.'); }
            $fee=Numbers::add($fee,$entry['cost']);
        }
        if (bccomp($amount,$fee,24)<=0) { throw new RuntimeException('Invalid Kraken income evidence.'); }
    }

    /** Bind each financial operation to the exact credit verified during this capture. */
    public static function validateFork(array $op,array $batch):void
    {
        self::validateIncome($op);
        if ($op['income']['kind']!=='hard_fork' || ($batch['complete']??false)!==true
            || ($batch['kraken_trade_ledger_verified']??false)!==true
            || ($batch['kraken_funding_ledger_verified']??false)!==true
            || ($batch['kraken_posting_check']??null)!=='matched_from_zero'
            || ($batch['kraken_fork_checks'][$op['currency']]['recognized']??false)!==true
            || ($batch['kraken_fork_fingerprints'][$op['currency']]??null)!==hash('sha256',Numbers::json($op))) {
            throw new RuntimeException('Invalid Kraken income evidence.');
        }
    }
}
