<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;
use RuntimeException;
use Trademinator\Client\M5\Rules;
/** Paper and live share market-limit evidence, including reviewed venue exceptions. */
final class MarketRules
{
    public static function from(array $market,int $precisionMode,array $fees=[],string $exchange='',?array $book=null):array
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
        foreach(['maker','taker','percentage','feeSide'] as $field){if(isset($market[$field])){$fees[$field]=$market[$field];}}
        $rules=match($exchange){
            'cryptocom'=>Rules::cryptoComUsd($market,$precisionMode,$fees,$ask),
            'kraken'=>Rules::krakenSpot($market,$precisionMode,$fees),
            default=>Rules::from($market,$precisionMode,$fees,$availability),
        };
        if(($rules['live_fee_policy_ready']??true)!==true || ($rules['fee_asset']??null)==='either'){
            throw new RuntimeException('Paper fee policy cannot establish live-comparable per-fill fees.');
        }
        return $rules+['maker_fee'=>Rules::rate($fees['maker']),
            'taker_fee'=>$rules['highest_fee'],'rules_source'=>'shared_live_market_rules_v1','missing_minimum_cost'=>false];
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
