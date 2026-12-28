<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;
use RuntimeException;
use Trademinator\Client\M5\Rules;
use Trademinator\Client\M5\ExchangeInformation;
/** Paper and live share market-limit evidence, including reviewed venue exceptions. */
final class MarketRules
{
    public static function from(array $market,int $precisionMode,array $fees=[],string $exchange='',?array $book=null,?ExchangeInformation $information=null):array
    {
        $availability=null;$ask=null;
        if(($market['active']??null)!==true || $exchange==='cryptocom'){
            if(($market['active']??null)===false || (($market['active']??null)!==true && $exchange!=='bitso')){throw new RuntimeException('Active spot market evidence is required.');}
            if(($book['symbol']??null)!==($market['symbol']??null)){throw new RuntimeException('Exact market order book evidence is required.');}
            $bid=Decimal::value(LiveFeed::decimal($book['bids'][0][0]??null),true);
            $ask=Decimal::value(LiveFeed::decimal($book['asks'][0][0]??null),true);
            Decimal::value(LiveFeed::decimal($book['bids'][0][1]??null),true);
            Decimal::value(LiveFeed::decimal($book['asks'][0][1]??null),true);
            if(Decimal::cmp($bid,$ask)>=0){throw new RuntimeException('Uncrossed market order book evidence is required.');}
            if(($market['active']??null)!==true){$availability='provisional_order_book';}
        }
        $fees=self::fees($market,$fees,$exchange,$information);
        $rules=match($exchange){
            'cryptocom'=>Rules::cryptoComUsd($market,$precisionMode,$fees,$ask),
            'kraken'=>Rules::krakenSpot($market,$precisionMode,$fees),
            default=>Rules::from($market,$precisionMode,$fees,$availability),
        };
        if(($rules['live_fee_policy_ready']??true)!==true || ($rules['fee_asset']??null)==='either'){
            throw new RuntimeException('Paper fee policy cannot establish live-comparable per-fill fees.');
        }
        return $rules+['maker_fee'=>Rules::rate($fees['maker']),
            'taker_fee'=>$rules['highest_fee'],'fee_source'=>$fees['fee_source'],
            'fee_side_evidence'=>$fees['fee_side_evidence']??null,'rules_source'=>'shared_live_market_rules_v1','missing_minimum_cost'=>false];
    }
    /** Fill only absent CCXT evidence. Explicitly incompatible data must fail closed. */
    private static function fees(array $market,array $static,string $exchange,?ExchangeInformation $information):array
    {
        $fees=[];
        foreach(['maker','taker'] as $field){
            $rates=[];
            foreach([$market,$static] as $source){
                if(isset($source[$field])){$rates[]=Rules::rate($source[$field]);}
            }
            if($rates!==[]){$fees[$field]=Decimal::max(...$rates);}
        }
        foreach(['percentage','feeSide'] as $field){$fees[$field]=$market[$field]??$static[$field]??null;}
        $fees['fee_source']='ccxt_public';
        // The existing Kraken variable-denomination guard remains authoritative.
        if($exchange==='kraken'){return $fees;}
        $side=$fees['feeSide'];$percentage=$fees['percentage'];
        if(($percentage!==null && $percentage!==true)
            || ($side!==null && !in_array($side,['base','quote','get','give'],true))){
            throw new RuntimeException('Unsupported CCXT paper fee model.');
        }
        if(isset($fees['maker'],$fees['taker']) && $side!==null && $percentage===true){return $fees;}
        if($information===null){Rules::feeRules($market,$fees);return $fees;}
        $published=$information->fees($exchange,$market['symbol'],true);
        foreach(['maker','taker'] as $field){
            if(isset($published[$field])){
                $rate=Rules::rate($published[$field]);
                $fees[$field]=isset($fees[$field])?Decimal::max($fees[$field],$rate):$rate;
            }
        }
        if($side!==null && isset($published['feeSide']) && $side!==$published['feeSide']){
            throw new RuntimeException('Conflicting CCXT and Server paper fee denominations.');
        }
        $fees['percentage']=$percentage??$published['percentage']??null;
        $fees['feeSide']=$side??$published['feeSide']??null;
        $fees['fee_source']='server_published_fallback';
        if($side===null){$fees['fee_side_evidence']=$published['fee_side_evidence']??null;}
        Rules::feeRules($market,$fees);
        return $fees;
    }

    /** A running simulation keeps its recorded rules. Pause if they are no longer conservative. */
    public static function assertCompatible(array $recorded,array $current):void
    {
        foreach(['tick_size','amount_step'] as $field){if(!isset($recorded[$field]) || Decimal::cmp($recorded[$field],$current[$field])!==0){throw new RuntimeException('Paper precision changed; create a new run with verified rules.');}}
        foreach(['minimum_amount','minimum_cost','minimum_price'] as $field){
            if(isset($current[$field]) && (!isset($recorded[$field]) || Decimal::cmp($recorded[$field],$current[$field])<0)){throw new RuntimeException('Recorded paper '.$field.' is looser than current exchange evidence; create a new run.');}
        }
        foreach(['maximum_amount','maximum_cost','maximum_price'] as $field){
            if(isset($current[$field]) && (!isset($recorded[$field]) || Decimal::cmp($recorded[$field],$current[$field])>0)){throw new RuntimeException('Recorded paper '.$field.' is looser than current exchange evidence; create a new run.');}
        }
        if(($recorded['fee_asset']??null)!==$current['fee_asset'] || Decimal::cmp($recorded['taker_fee']??'0',$current['highest_fee'])<0){throw new RuntimeException('Recorded paper fee policy is insufficient; create a new run.');}
    }
}
