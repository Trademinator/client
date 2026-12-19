<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;

/** Decode the additional account postings omitted by deposit/withdrawal tickets. */
final class NdaxMovements
{
    private const WINDOW_MS = 1000;

    private static function requireValid(bool $ok): void
    {
        if (!$ok) { throw new RuntimeException('NDAX ledger evidence is incomplete or ambiguous.'); }
    }

    public static function collect(array $rows, int $since, array &$operations, array &$labels): void
    {
        self::requireValid(array_is_list($rows) && count($rows)<10000);
        $seen=[]; $account=null; $dust=[];
        foreach ($rows as $row) {
            $id=Normalize::id($row['id']??null);
            $owner=Normalize::id($row['account']??null);
            $account??=$owner;
            self::requireValid($account===$owner && !isset($seen[$id]) && array_key_exists('ndaxDust',$row));
            $seen[$id]=true;
            $reference=strtolower((string)($row['ndaxReferenceType']??''));
            $type=(string)($row['ndaxTransactionType']??'');
            $manual=in_array($reference,['manualentry','10'],true);
            $transfer=in_array($reference,['transfer','4'],true);
            $at=Normalize::timestamp($row);
            if (!$manual && !$transfer) { continue; }
            if ($at<$since-self::WINDOW_MS) { continue; }
            $amount=Numbers::decimal($row['amount']??null);
            $currency=Normalize::currency($row['currency']??null);
            $dir=$row['direction']??null;
            self::requireValid(($row['status']??null)==='ok' && in_array($dir,['in','out'],true)
                && bccomp($amount,'0',24)>0 && Normalize::fees($row)===[]);
            $ref=hash('sha256',Numbers::json(['ndax',$account,$id]));
            if ($transfer) {
                if ($at<$since) { continue; }
                self::requireValid(in_array(strtolower($type),['other','3'],true) && $row['ndaxDust']===null);
                $kind=$dir==='in'?'deposit':'withdrawal';
                $key=$kind.':ndax-transfer:'.$ref;
                foreach ($operations as $other) {
                    self::requireValid($other['kind']!==$kind || $other['currency']!==$currency
                        || $other['amount']!==$amount || abs($other['timestamp']-$at)>self::WINDOW_MS);
                }
                $operations[$key]=self::operation($key,$kind,$currency,$amount,$at)+['ndax_transfer'=>true];
                $labels[$key]=['label'=>'user_'.$kind,'status'=>'pending_confirmation','reason'=>'ndax_transfer_reference',
                    'evidence'=>['exchange_supports_user_transfers'=>true,'internal_flag'=>false,'peer_route'=>false,
                        'counterparty_present'=>!empty($row['referenceAccount']),'external_evidence_present'=>false]];
                continue;
            }
            $role=['109'=>'out','110'=>'in','111'=>'fee'][$type]??null;
            self::requireValid($role!==null && $role===$row['ndaxDust'] && $dir===($role==='in'?'in':'out'));
            $dust[]=compact('ref','role','currency','amount','at');
        }
        usort($dust,static fn($a,$b)=>$a['at']<=>$b['at']);
        $sources=[]; $credit=null; $last=null; $priorRole=null;
        foreach ($dust as $leg) {
            self::requireValid($last!==$leg['at']);
            $last=$leg['at'];
            if ($leg['at']<$since) { $priorRole=$leg['role']; continue; }
            // A history cutoff inside a conversion must never drop just one input.
            self::requireValid($priorRole===null || $priorRole==='fee');
            $asset=$leg['currency'];
            if ($leg['role']==='out') {
                self::requireValid(!$credit && !isset($sources[$asset]));
                $sources[$asset]=$leg;
                continue;
            }
            self::requireValid($sources!==[] && $leg['at']-reset($sources)['at']<=self::WINDOW_MS);
            if ($leg['role']==='in') {
                self::requireValid(!$credit && !isset($sources[$asset]));
                $credit=$leg;
                continue;
            }
            self::requireValid($credit!==null && $credit['currency']===$asset
                && bccomp($leg['amount'],$credit['amount'],24)<0);
            $event=['id'=>$credit['ref'],'sources'=>array_values($sources),'credit'=>$credit,'fee'=>$leg];
            foreach ($sources as $source) {
                $key='withdrawal:ndax-dust:'.$source['ref'];
                self::requireValid(!isset($operations[$key]));
                $operations[$key]=self::operation($key,'withdrawal',$source['currency'],$source['amount'],$source['at'])
                    +['ndax_dust'=>$event];
            }
            $key='deposit:ndax-dust:'.$credit['ref'];
            self::requireValid(!isset($operations[$key]));
            $operations[$key]=self::operation($key,'deposit',$asset,$credit['amount'],$credit['at'])+['ndax_dust'=>$event];
            $operations[$key]['fees'][]=['currency'=>$asset,'cost'=>$leg['amount']];
            $sources=[]; $credit=null;
        }
        self::requireValid(!$sources && !$credit);
    }

    private static function operation(string $id,string $kind,string $currency,string $amount,int $timestamp): array
    {
        return compact('id','kind','currency','amount','timestamp')+
            ['fees'=>[],'txid'=>null,'address'=>null,'tag'=>null,'network'=>null];
    }
}
