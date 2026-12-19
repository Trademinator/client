<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** Only for definitive negative acknowledgements. Never classify a transport timeout as a rejection. */
final class BackupPolicy
{
    public static function rejection(string $reason, mixed $retryAfter=null): array
    {
        $kind=match(true) {
            (bool)preg_match('/only one (?:open |active )?order (?:per|for (?:this|each)) (?:market|symbol|pair)|simultaneous orders (?:are )?not (?:allowed|supported)/i',$reason)=>'single_order',
            (bool)preg_match('/insufficient|not enough (?:balance|funds)|balance too low/i',$reason)=>'funds',
            (bool)preg_match('/precision|minimum|min[_ ]?notional|lot_size|price_filter|tick size|step size/i',$reason)=>'rules',
            (bool)preg_match('/rate limit|too many requests/i',$reason)=>'rate_limit',
            default=>'rejected',
        };
        $result=['backup_result'=>$kind];
        if ($kind==='rate_limit' && is_scalar($retryAfter)) {
            $seconds=is_numeric($retryAfter)?(float)$retryAfter:((strtotime((string)$retryAfter)?:0)-time());
            if ($seconds>0 && is_finite($seconds)) { $result['retry_after_ms']=(int)min(PHP_INT_MAX/2,ceil(1000*$seconds)); }
        }
        return $result;
    }

    public static function update(?array $previous,array $result,int $now):?array
    {
        $kind=$result['backup_result']??null;
        if ($kind==='accepted' || $kind==='funds') { return null; }
        if (!in_array($kind,['single_order','rate_limit','rules','rejected'],true)) { return $previous; }
        $count=($previous['kind']??null)===$kind?min(10,$previous['count']+1):1;
        $delay=$count<3?0:min(3600000,60000*(2**($count-3)));
        if ($kind==='rate_limit') { $delay=max($delay,$result['retry_after_ms']??60000); }
        $until=$kind==='single_order'?PHP_INT_MAX:$now+$delay;
        return compact('kind','count','until');
    }
}
