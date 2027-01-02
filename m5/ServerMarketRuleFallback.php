<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\Decimal as D;

/** Strictly scoped Server fallback for missing CCXT spot limits. */
final class ServerMarketRuleFallback
{
    /** Only fill holes in a fresh exact spot definition. All qualification still runs afterwards. */
    public static function resolve(array $market,?\Trademinator\Client\M4\Server $server,string $exchange,string $symbol,int $mode):array
    {
        if (($market['symbol']??null)!==$symbol) { throw new RuntimeException('Market-rule symbol mismatch.'); }
        if ($server===null || ($market['spot']??false)!==true || ($market['active']??null)===false
            || isset($market['limits']['amount']['min'],$market['limits']['cost']['min'],
                $market['precision']['amount'],$market['precision']['price'])) { return $market; }
        try {
            $answer=$server->request('', 'exchange-market-rules', null, ['exchange'=>$exchange,'symbol'=>$symbol]);
            return self::merge($market,$answer,$exchange,$symbol,$mode);
        } catch (\Throwable) {
            // No previous response or guessed limit. Existing venue policies and validators decide.
            return $market;
        }
    }

    public static function merge(array $market,array $answer,string $exchange,string $symbol,?int $precisionMode=null):array
    {
        if (($answer['exchange']??null)!==$exchange || ($answer['symbol']??null)!==$symbol
            || !is_array($answer['rules']??null)) {
            throw new RuntimeException('Server market-rule scope mismatch.');
        }
        foreach (['amount_min'=>['amount','min'],'cost_min'=>['cost','min']] as $rule=>[$type,$field]) {
            // Never replace a CCXT value, including a published zero.
            if (($market['limits'][$type][$field]??null)!==null) { continue; }
            $entry=$answer['rules'][$rule]??null;
            if (!is_array($entry) || !in_array($entry['source']??null,['ccxt','server_fallback'],true) || !is_string($entry['value']??null)) { continue; }
            $value=$entry['value'];
            if (!preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D',$value)
                || D::cmp($value,'0')<=0 || D::cmp(Numbers::decimal($value),'0')<=0) { continue; }
            $market['limits'][$type][$field]=$value;
        }
        // Precision is mode-dependent. Missing CCXT precision may be completed
        // only when the Server value has the exact representation required by
        // the local adapter; a decimal-place count is never a tick size.
        foreach (['amount_precision'=>'amount','price_precision'=>'price'] as $rule=>$type) {
            if (($market['precision'][$type]??null)!==null) { continue; }
            $entry=$answer['rules'][$rule]??null;
            if (!is_array($entry) || !in_array($entry['source']??null,['ccxt','server_fallback'],true)
                || !is_string($entry['value']??null)) { continue; }
            $value=$entry['value'];
            if ($precisionMode===\ccxt\TICK_SIZE) {
                if (preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D',$value)
                    && D::cmp($value,'0')>0) { $market['precision'][$type]=$value; }
            } elseif ($precisionMode===\ccxt\DECIMAL_PLACES) {
                if (preg_match('/^(?:0|[1-9][0-9]?)$/D',$value) && (int)$value<=24) {
                    $market['precision'][$type]=(int)$value;
                }
            }
        }
        return $market;
    }
}
