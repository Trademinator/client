<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M4\Decimal as D;

/** Deterministic wallet events. Only captured evidence enters replay. */
final class WalletEvents
{
    public static function apply(Engine $engine,array $event):void
    {
        $state=&$engine->state;$time=$event['time_ms'];
        if ($event['type']==='wallet_sync') {
            if ($state['sequence']!==0) { throw new RuntimeException('Wallet sync must start a new simulation.'); }
            $snapshot=$event['snapshot'];self::validateSnapshot($snapshot,$engine->config);
            $state['balances']=$snapshot['balances'];$state['orders']=$snapshot['orders'];
            $state['lots']=$snapshot['lots'];$state['wallet_reserves']=$snapshot['reserves'];
            $state['wallet_sync']=['account'=>$snapshot['account'],'at_ms'=>$snapshot['at_ms']];
        } else {
            $currency=$event['currency']??'';$amount=D::value($event['amount']??null,true);
            if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$currency)
                || !is_int($event['deposited_at_ms']??null) || $event['deposited_at_ms']<0 || $event['deposited_at_ms']>$time) {
                throw new RuntimeException('Invalid paper deposit.');
            }
            $rates=$event['rates']??[];
            foreach ($rates as $symbol=>$rate) {
                if (!isset($engine->config['markets'][$symbol]) || !in_array($currency,explode('/',$symbol),true)
                    || ($rate['at_ms']??null)!==$event['deposited_at_ms']) { throw new RuntimeException('Invalid deposit rate evidence.'); }
                D::value($rate['price']??null,true);
            }
            foreach (array_keys($engine->config['markets']) as $symbol) {
                if (in_array($currency,explode('/',$symbol),true) && !isset($rates[$symbol])) {
                    throw new RuntimeException('Deposit-time price is unavailable for '.$symbol.'.');
                }
            }
            $state['balances'][$currency]=D::add($state['balances'][$currency]??'0',$amount);
            // One physical lot, with valuations for each currency role. Never duplicate inventory per market.
            $first=array_key_first($rates);
            $symbol=$first===null?$currency.'/'.$engine->config['reporting_currency']:
                (explode('/',$first)[0]===$currency?$first:implode('/',array_reverse(explode('/',$first))));
            $state['lots'][Archive::count($state,'lots')]=[
                'id'=>$event['id'],'symbol'=>$symbol,'currency'=>$currency,'remaining'=>$amount,
                'unit_cost'=>$first===null?null:$rates[$first]['price'],'rates'=>$rates,'acquired_at_ms'=>$event['deposited_at_ms'],'deposit'=>true];
        }
        $state['wallet_events']=true;$state['sequence']++;$state['time_ms']=$time;
    }

    private static function validateSnapshot(array $snapshot,array $config):void
    {
        if (!is_int($snapshot['at_ms']??null) || empty($snapshot['account'])) { throw new RuntimeException('Invalid wallet snapshot.'); }
        foreach ($snapshot['balances'] as $currency=>$balance) {
            D::value($balance);$reserved=D::value($snapshot['reserves'][$currency]??'0');
            if (D::cmp($reserved,$balance)>0) { throw new RuntimeException('Snapshot reserves exceed its wallet.'); }
        }
        $held=$inventory=[];
        foreach ($snapshot['lots'] as $lot) {
            $currency=$lot['currency']??explode('/',$lot['symbol'])[0];
            $inventory[$currency]=D::add($inventory[$currency]??'0',D::value($lot['remaining']));
        }
        foreach ($inventory as $currency=>$quantity) {
            if (D::cmp($quantity,$snapshot['balances'][$currency]??'0')>0) { throw new RuntimeException('Snapshot inventory exceeds its wallet.'); }
        }
        foreach ($snapshot['orders'] as $id=>$order) {
            if (!isset($config['markets'][$order['symbol']]) || $order['id']!==$id || !Engine::open($order)) { throw new RuntimeException('Invalid snapshot order.'); }
            $currency=$order['reserve_currency'];
            $held[$currency]=D::add($held[$currency]??'0',D::mul(D::value($order['remaining'],true),D::value($order['reserve_unit'],true)));
        }
        foreach ($held as $currency=>$amount) {
            if (D::cmp(D::add($amount,$snapshot['reserves'][$currency]??'0'),$snapshot['balances'][$currency]??'0')>0) {
                throw new RuntimeException('Snapshot orders exceed its wallet.');
            }
        }
    }

    public static function cost(array $lot,string $symbol):?string
    {
        if (!isset($lot['currency'])) { return $lot['symbol']===$symbol?$lot['unit_cost']:null; }
        return $lot['currency']===explode('/',$symbol)[0]?($lot['rates'][$symbol]['price']??null):null;
    }

    /** Spend currency inventory globally, including money used as a quote or fee. */
    public static function debitQuote(array &$state,string $currency,string $amount):array
    {
        $used=[];
        foreach (array_reverse($state['lots'],true) as $i=>$lot) {
            if (($lot['currency']??explode('/',$lot['symbol'])[0])!==$currency) { continue; }
            $free=$lot['remaining'];
            foreach ($state['orders'] as $order) {
                if (Engine::open($order)) { $free=D::sub($free,$order['allocations'][$i]??'0'); }
            }
            $take=D::min(D::max('0',$free),$amount);
            if (D::cmp($take,'0')<=0) { continue; }
            $state['lots'][$i]['remaining']=D::sub($lot['remaining'],$take);
            $used[]=['lot_id'=>$lot['id'],'quantity'=>$take,'acquired_at_ms'=>$lot['acquired_at_ms']??null,
                'rates'=>$lot['rates']??[]];
            $amount=D::sub($amount,$take);
            if (D::cmp($amount,'0')===0) { break; }
        }
        return $used;
    }
}
