<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;
use RuntimeException;
use Trademinator\Client\M5\Rules;
use Trademinator\Client\M5\ExchangeInformation;
/** Paper and live share market-limit evidence, including reviewed venue exceptions. */
final class MarketRules
{
    public static function from(array $market,int $precisionMode,array $fees=[],string $exchange='',?array $book=null,?ExchangeInformation $information=null,?array $index=null):array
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
        if($exchange==='ndax' && !isset($market['limits']['cost']['min']) && !isset($market['verified_quantity_only']) && $information!==null){
            $policy=$information->paperMinimum($exchange);
            $pair=$policy['verified_pairs'][$market['symbol']]??null;
            $url=$pair['source']??null;
            $date=$pair['reviewed_at']??null;
            $cost=$pair['minimum_cost']??null;
            if(($policy['model']??null)==='unverified_notional' && preg_match('~^[A-Z0-9]{1,16}/CAD$~D',$market['symbol'])
                && is_string($url) && filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME)==='https'
                && in_array(parse_url($url,PHP_URL_HOST),['ndax.io','apidoc.ndax.io'],true)
                && is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) && $date<=gmdate('Y-m-d')
                && checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))
                && is_string($cost) && preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,24})?$/D',$cost)){
                $market['limits']['cost']['min']=Decimal::value($cost,true);
            }else{
                throw new \Trademinator\Client\M5\MarketRulesUnavailable(
                    Rules::inspect($market,$precisionMode),['minimum_cost (no exact published NDAX notional)']);
            }
        }
        $rules=match($exchange){
            'cryptocom'=>self::cryptoMinimum($market,$precisionMode,$fees,$ask,$information,$index),
            'kraken'=>Rules::krakenSpot($market,$precisionMode,$fees),
            default=>Rules::from($market,$precisionMode,$fees,$availability),
        };
        if(isset($pair) && $exchange==='ndax'){
            $rules['minimum_policy_source']=$url;
            $rules['minimum_policy_reviewed_at']=$date;
            $rules['minimum_cost_status']='verified_server_notional';
        }
        // Retain Kraken's live veto and precision evidence. Only a reviewed
        // paper convention can select a deterministic asset for simulated fills.
        if($exchange==='kraken' && ($fees['fee_side_evidence']??null)==='simulation_assumption'
            && $fees['feeSide']==='give' && $rules['live_fee_policy_ready']===false && $rules['fee_asset']==='either'){
            $rules['fee_asset']=$fees['feeSide'];
            $rules['fee_side_evidence']=$fees['fee_side_evidence'];
            $rules['fee_rounding_status']='simulation_only';
        } elseif(($rules['live_fee_policy_ready']??true)!==true || ($rules['fee_asset']??null)==='either'){
            throw new RuntimeException('Paper fee policy cannot establish live-comparable per-fill fees.');
        }
        return $rules+['maker_fee'=>Rules::rate($fees['maker']),
            'taker_fee'=>$rules['highest_fee'],'fee_source'=>$fees['fee_source'],
            'fee_side_evidence'=>$fees['fee_side_evidence']??null,'rules_source'=>'shared_live_market_rules_v1','missing_minimum_cost'=>false];
    }
    private static function cryptoMinimum(array $market,int $mode,array $fees,string $ask,?ExchangeInformation $info,?array $index):array
    {
        $quote=explode('/',$market['symbol'])[1]??'';
        $rules=Rules::inspect($market,$mode)+Rules::feeRules($market,$fees);
        if($rules['missing_minimums']===[] && $quote!=='USD' && $index===null){return $rules;}
        if($info===null && $quote==='USD'){return Rules::cryptoComUsd($market,$mode,$fees,$ask);}
        $policy=$info?->paperMinimum('cryptocom');
        if(($policy['model']??null)!=='usd_notional_and_quantity_tick' || ($policy['minimum_usd']??null)!=='1'
            || !in_array($quote,['USD','BTC','USDT'],true)){
            throw new \Trademinator\Client\M5\MarketRulesUnavailable($rules,['verified USD minimum policy']);
        }
        $usd=$policy['minimum_usd'];
        $floor=$usd;
        if($quote!=='USD'){
            $rate=self::indexRate($index,$quote,(int)floor(microtime(true)*1000));
            $floor=Decimal::div($usd,$rate);
            if(bccomp(bcmul($floor,$rate,48),$usd,48)<0){$floor=Decimal::add($floor,'0.000000000000000000000001');}
            $rules['index_quote']=$quote;
        }
        $rules['minimum_usd']=$usd;
        $rules['ccxt_cost_floor']=$rules['minimum_cost'];
        $rules['minimum_cost']=Decimal::max($floor,$rules['minimum_cost']??'0');
        $rules['minimum_amount']=Decimal::max($rules['amount_step'],$rules['minimum_amount']??'0');
        $rules['minimum_cost_status']='verified_usd_floor';
        if($rules['minimum_amount_status']==='unknown'){$rules['minimum_amount_status']='documented_quantity_tick';}
        $rules['minimum_price_basis']='limit_or_best_ask_buy';
        $rules['minimum_model']='quantity_and_notional';
        $rules['missing_minimums']=[];
        $rules['minimum_policy_source']=$policy['source'];
        $rules['minimum_policy_reviewed_at']=$policy['reviewed_at'];
        return Rules::refreshBestAsk($rules,$ask);
    }

    public static function indexRate(?array $index,string $quote,int $now):string
    {
        $at=$index['at']??null;
        if(($index['instrument']??null)!==$quote.'USD-INDEX' || !is_int($at) || $at>$now+5000 || $now-$at>90000){
            throw new RuntimeException('Missing, mismatched or stale Crypto.com USD index.');
        }
        return Decimal::value($index['rate']??null,true);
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
        $side=$fees['feeSide'];$percentage=$fees['percentage'];
        if(($percentage!==null && $percentage!==true)
            || ($side!==null && !in_array($side,['base','quote','get','give'],true))){
            throw new RuntimeException('Unsupported CCXT paper fee model.');
        }
        if($exchange!=='kraken' && isset($fees['maker'],$fees['taker']) && $side!==null && $percentage===true){return $fees;}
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
        if($side===null || $exchange==='kraken'){$fees['fee_side_evidence']=$published['fee_side_evidence']??null;}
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
