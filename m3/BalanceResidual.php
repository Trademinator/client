<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
/** Exact residual evidence. A small amount is never proof of an exchange rounding rule. */
final class BalanceResidual
{
    public static function describe(string $currency,string $expected,string $actual,array $batch):array
    {
        $expected=Numbers::decimal($expected);$actual=Numbers::decimal($actual);
        $references=[];$count=0;$hash=hash_init('sha256');
        foreach($batch['trades']??[] as $trade){foreach($trade['fees']??[] as $fee){
            if($fee['currency']!==$currency){continue;}
            $entry=['trade_id'=>(string)$trade['id'],'order_id'=>(string)$trade['order'],'at_ms'=>$trade['timestamp'],'fee'=>Fees::decimal($fee['cost'])];
            hash_update($hash,Numbers::json($entry));++$count;if(count($references)<20){$references[]=$entry;}
        }}
        $verified=($batch['kraken_trade_ledger_verified']??false)===true || ($batch['cryptocom_trade_ledger_verified']??false)===true;
        return ['expected'=>$expected,'actual'=>$actual,'delta'=>Fees::decimal(bcsub($actual,$expected,24)),
            'classification'=>'unexplained_balance_residual','automatic_correction'=>false,'rounding_status'=>'unproven',
            'review'=>['snapshot_complete'=>($batch['complete']??false)===true,'at_ms'=>$batch['at_ms']??null,
                'since_ms'=>$batch['since_ms']??null,'trade_fee_ledger_verified'=>$verified,
                'fee_records'=>$count,'fee_evidence_sha256'=>hash_final($hash),'fee_examples'=>$references,
                'unclassified_movements'=>count($batch['unclassified_movements']??[]),
                'required_evidence'=>$verified?'Exchange statement or support reference explaining this exact residual; a per-fill rounding rule is not established.'
                    :'Verify history completeness and authoritative fee postings before classifying the residual.']];
    }
}
