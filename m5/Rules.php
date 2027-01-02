<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\Decimal as D;

/** Trading arithmetic uses exact decimal strings; CCXT conversions are boundary-only. */
final class Rules
{
    public static function from(array $market,int $mode,array $fees,?string $availabilityEvidence=null): array
    {
        $r=self::inspect($market,$mode,$availabilityEvidence)+self::feeRules($market,$fees);
        if ($r['missing_minimums']!==[]) { throw new MarketRulesUnavailable($r,$r['missing_minimums']); }
        return $r;
    }

    /** Normalize available evidence even when a market cannot yet be traded. */
    public static function inspect(array $market,int $mode,?string $availabilityEvidence=null):array
    {
        $active=$market['active']??null;
        $provisional=$active===null && $availabilityEvidence==='provisional_order_book';
        if (($market['spot']??false)!==true || ($active!==true && !$provisional)) {
            throw new RuntimeException('Active or provisionally verified spot market evidence is required.');
        }
        $step=static function(mixed $v,string $field)use($mode):string {
            if ($mode===\ccxt\TICK_SIZE && $v!==null) {
                try { return D::value(Numbers::decimal($v),true); }
                catch (\Throwable $error) { throw new RuntimeException('Invalid CCXT precision: '.$field,0,$error); }
            }
            if ($mode===\ccxt\DECIMAL_PLACES && is_int($v) && $v>=0 && $v<=24) {
                return $v===0?'1':'0.'.str_repeat('0',$v-1).'1';
            }
            throw new RuntimeException('Unsupported or missing CCXT precision: '.$field);
        };
        $r=['tick_size'=>$step($market['precision']['price']??null,'price'),
            'amount_step'=>$step($market['precision']['amount']??null,'amount'),
            'missing_minimums'=>[],
            'market_status'=>$provisional?'provisional_order_book':'confirmed_active'];
        foreach (['minimum_amount'=>['amount','min'],'minimum_cost'=>['cost','min'],
            'maximum_amount'=>['amount','max'],'maximum_cost'=>['cost','max'],
            'minimum_price'=>['price','min'],'maximum_price'=>['price','max']] as $field=>[$kind,$bound]) {
            $v=$market['limits'][$kind][$bound]??null;
            $required=in_array($field,['minimum_amount','minimum_cost'],true);
            if ($field==='minimum_cost' && $v===null && isset($market['verified_quantity_only'])
                && ($r['minimum_amount_status']??null)==='published') {
                $r['minimum_cost']=null;
                $r['minimum_cost_status']='quantity_only';
                $r['minimum_policy_source']=$market['verified_quantity_only']['source_url']??'server_fallback';
                $r['minimum_policy_reviewed_at']=$market['verified_quantity_only']['reviewed_at'];
                continue;
            }
            if ($v===null) {
                if ($required) {
                    $r[$field]=null;$r[$field.'_status']='unknown';
                    $r['missing_minimums'][]=$field;
                }
                continue;
            }
            try { $r[$field]=Numbers::decimal($v); }
            catch (\Throwable $error) { throw new RuntimeException('Invalid CCXT market limit: '.$field,0,$error); }
            if ($required) { $r[$field.'_status']=D::cmp($r[$field],'0')===0?'explicit_zero':'published'; }
        }
        if ($r['minimum_amount']!==null) {
            $r['reported_minimum_amount']=$r['minimum_amount'];
            $r['minimum_amount']=D::max($r['amount_step'],$r['minimum_amount']);
        }
        // A zero minimum is explicit evidence; a null minimum is never
        // inferred from the presence of a different, positive restriction.
        $r['minimum_model']=match(true) {
            $r['missing_minimums']!==[]=>'unresolved',
            $r['minimum_amount_status']==='published' && $r['minimum_cost_status']==='published'=>'quantity_and_notional',
            $r['minimum_amount_status']==='published'=>'quantity',
            $r['minimum_cost_status']==='published'=>'notional',
            default=>'increment_only',
        };
        return $r;
    }

    /** Reviewed Crypto.com Exchange spot LIMIT rule; USD quote only.
     * https://help.crypto.com/en/articles/10511090-crypto-com-exchange-minimum-order-size-faq
     * Reviewed 2026-12-12. Other quote currencies require an index conversion.
     */
    public static function cryptoComUsd(array $market,int $mode,array $fees,string $bestAsk):array
    {
        if (!is_string($market['symbol']??null) || !preg_match('/^[A-Z0-9._-]{1,32}\/USD$/D',$market['symbol'])) {
            throw new RuntimeException('Crypto.com non-USD quote requires verified minimum-notional conversion.');
        }
        $r=self::inspect($market,$mode)+self::feeRules($market,$fees);
        // The documented formula uses the quantity tick and USD 1. Retain
        // every stricter positive CCXT bound if the venue later publishes it.
        $r['minimum_amount']=D::max($r['amount_step'],$r['minimum_amount']??'0');
        if (($r['reported_minimum_amount']??null)===null || D::cmp($r['reported_minimum_amount'],$r['amount_step'])<0) {
            $r['minimum_amount_status']='documented_quantity_tick';
        }
        if ($r['minimum_cost']===null || D::cmp($r['minimum_cost'],'1')<0) {
            $r['minimum_cost']='1';
            $r['minimum_cost_status']='documented_usd_notional';
        }
        $r['missing_minimums']=[];
        $r['minimum_model']='quantity_and_notional';
        $r['minimum_price_basis']='limit_or_best_ask_buy';
        $r['minimum_policy_source']='https://help.crypto.com/en/articles/10511090-crypto-com-exchange-minimum-order-size-faq';
        $r['minimum_policy_reviewed_at']='2026-12-12';
        return self::refreshBestAsk($r,$bestAsk);
    }

    public static function refreshBestAsk(array $r,string $bestAsk):array
    {
        if (($r['minimum_price_basis']??null)!=='limit_or_best_ask_buy') {
            throw new RuntimeException('Best ask is not part of this minimum-order rule.');
        }
        $r['best_ask']=D::value($bestAsk,true);
        return $r;
    }

    /**
     * Kraken documents base/quote preferences, not guarantees. For read-only
     * qualification retain authenticated percentage fees and a conservative
     * provisional aggregate rounding buffer. Per-fill rounding and fee
     * credits must still be qualified before any live order is allowed.
     */
    public static function krakenSpot(array $market,int $mode,array $fees):array
    {
        $r=self::inspect($market,$mode);
        $r+=self::feeRules($market,array_replace($fees,['feeSide'=>'quote']));
        if ($r['missing_minimums']!==[]) { throw new MarketRulesUnavailable($r,$r['missing_minimums']); }
        $r['fee_asset']='either';
        $r['fee_side_evidence']='documented_preference_not_guarantee';
        $r['fee_policy_source']='https://support.kraken.com/articles/201893638-how-trading-fees-work-on-kraken';
        $r['fee_rounding_status']='per_fill_unverified';
        $r['live_fee_policy_ready']=false;
        foreach (['base'=>'lot_decimals','quote'=>'cost_decimals'] as $currency=>$field) {
            $places=$market['info'][$field]??null;
            // CCXT strval mode returns the public decimal counts as strings.
            if (is_string($places) && preg_match('/^(?:0|[1-9][0-9]?)$/D',$places)) { $places=(int)$places; }
            if (!is_int($places) || $places<0 || $places>24) {
                throw new RuntimeException('Kraken fee precision evidence is missing.');
            }
            $r['fee_'.$currency.'_step']=$places===0?'1':'0.'.str_repeat('0',$places-1).'1';
        }
        return $r;
    }

    /** An aggregate rounding allowance for offline sizing only. Never a
     * verified bound for an arbitrarily fragmented execution. */
    public static function sizingFee(array $r,?string $price=null):string
    {
        if (($r['fee_asset']??null)!=='either') { return $r['highest_fee']; }
        $baseMin=D::value($r['minimum_amount']??null,true);
        // A quantity-only venue has no static quote denominator for rounding.
        $quoteMin=self::quantityOnly($r)
            ?D::value(D::mul($baseMin,D::value($price,true)),true)
            :D::value($r['minimum_cost']??null,true);
        $base=bcdiv($r['fee_base_step'],$baseMin,48);
        $quote=bcdiv($r['fee_quote_step'],$quoteMin,48);
        $extra=bccomp($base,$quote,48)>=0?$base:$quote;
        $exact=bcadd($r['highest_fee'],$extra,48);
        $fee=bcadd($exact,'0',24);
        if (bccomp($exact,$fee,48)>0) { $fee=bcadd($fee,'0.000000000000000000000001',24); }
        if (D::cmp($fee,'1')>=0) { throw new RuntimeException('Kraken aggregate fee bound is too large for sizing.'); }
        return $fee;
    }

    public static function rate(mixed $value): string
    {
        // Negative rebates never reduce the conservative fee bound.
        if ((is_int($value)||is_float($value)||is_string($value)) && preg_match('/^-\d+(?:\.\d+)?$/D',(string)$value)) { $value='0'; }
        $rate=Numbers::decimal($value);
        if (D::cmp($rate,'1')>=0) { throw new RuntimeException('Invalid fee rate.'); }
        return $rate;
    }

    public static function feeRules(array $market,array $fees):array
    {
        $rates=[];
        foreach (['maker','taker'] as $field) {
            if (!isset($fees[$field])) { throw new RuntimeException('Missing applicable trading fee bound.'); }
            $rates[]=self::rate($fees[$field]);
        }
        $asset=$fees['feeSide']??$market['feeSide']??null;
        if (($fees['percentage']??$market['percentage']??null)!==true
            || !in_array($asset,['base','quote','get','give'],true)) {
            throw new RuntimeException('Fee denomination or percentage fee bound is not established.');
        }
        return ['highest_fee'=>D::max(...$rates),'fee_asset'=>$asset];
    }

    public static function feeAsset(array $r,string $side): string
    {
        // Kraken's unresolved bound reserves the spent currency. It is not an
        // actual fee denomination; prospective SELL decisions still use either.
        $mode=$r['fee_asset']==='either'?'give':$r['fee_asset'];
        return \Trademinator\Client\M3\Profit::calculator()->feeMode(['side'=>$side,'fee_mode'=>$mode])['fee_mode'];
    }
    public static function price(array $r,string $side,string $raw): string
    {
        return D::step(D::value($raw,true),$r['tick_size'],$side==='sell');
    }
    public static function reserveUnit(array $r,string $side,string $price): string
    {
        $fee=self::feeAsset($r,$side);$rate=self::sizingFee($r,$price);
        if ($side==='sell') {
            return \Trademinator\Client\M3\Profit::calculator()->reservation(['sold_base'=>'1','fee_rate'=>$rate,
                'fee_mode'=>$r['fee_asset']==='either'?'either':$fee])['base_debit'];
        }
        $exact=bcmul($price,$fee==='quote'?D::add('1',$rate):'1',48);
        $rounded=bcadd($exact,'0',24);
        return bccomp($exact,$rounded,48)>0?bcadd($rounded,'0.000000000000000000000001',24):$rounded;
    }
    public static function quantityOnly(array $r):bool
    {
        return ($r['minimum_cost_status']??null)==='quantity_only' && array_key_exists('minimum_cost',$r)
            && $r['minimum_cost']===null && ($r['missing_minimums']??null)===[]
            && ($r['minimum_model']??null)==='quantity' && isset($r['minimum_policy_source'],$r['minimum_policy_reviewed_at']);
    }

    public static function minimum(array $r,string $price,?string $side=null): string
    {
        if (self::quantityOnly($r)) {
            D::value($price,true);
            return D::step(D::value($r['minimum_amount'],true),$r['amount_step'],true);
        }
        if (!isset($r['minimum_amount'],$r['minimum_cost']) || ($r['missing_minimums']??[])!==[]) {
            throw new RuntimeException('Cannot size an order with unresolved exchange minimums.');
        }
        if (($r['minimum_price_basis']??null)==='limit_or_best_ask_buy') {
            if (!in_array($side,['buy','sell'],true)) {
                throw new RuntimeException('Crypto.com minimum calculation requires an explicit order side.');
            }
            if ($side==='buy') { $price=D::min($price,D::value($r['best_ask']??null,true)); }
        }
        // Verify actual notional at 48 places to avoid division truncation.
        $minimum=D::step(D::max($r['minimum_amount'],D::div($r['minimum_cost'],$price)),$r['amount_step'],true);
        if (bccomp(bcmul($minimum,$price,48),$r['minimum_cost'],48)<0) { $minimum=D::add($minimum,$r['amount_step']); }
        return $minimum;
    }
    public static function valid(array $r,string $side,string $price,string $quantity): bool
    {
        if (!in_array($side,['buy','sell'],true) || D::cmp($price,'0')<=0 || D::cmp($quantity,'0')<=0
            || D::cmp($price,D::step($price,$r['tick_size']))!==0
            || D::cmp($quantity,D::step($quantity,$r['amount_step']))!==0
            || D::cmp($quantity,self::minimum($r,$price,$side))<0) { return false; }
        foreach (['maximum_amount'=>$quantity,'maximum_cost'=>bcmul($price,$quantity,48),'maximum_price'=>$price,'minimum_price'=>$price] as $k=>$value) {
            if (isset($r[$k]) && ($k==='minimum_price'?bccomp($value,$r[$k],48)<0:bccomp($value,$r[$k],48)>0)) { return false; }
        }
        return in_array($side,['buy','sell'],true);
    }
}
