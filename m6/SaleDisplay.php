<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Trademinator\Client\M1\Paths;

/** Presentation only. Never alter a recorded profit or use price ticks as currency precision. */
final class SaleDisplay
{
    public static function metadata(array $market,array $currency,int $mode):?array
    {
        $precision=$market['precision']['quote']??$currency['precision']??null;
        if (!is_numeric($precision)) return null;
        if ($mode===\ccxt\TICK_SIZE && (float)$precision>0) {
            return ['mode'=>$mode,'precision'=>(string)$precision];
        }
        if (in_array($mode,[\ccxt\DECIMAL_PLACES,\ccxt\SIGNIFICANT_DIGITS],true)
            && (float)$precision===(float)(int)$precision && (int)$precision>=0 && (int)$precision<=100
            && ($mode!==\ccxt\SIGNIFICANT_DIGITS || (int)$precision>0)) {
            return ['mode'=>$mode,'precision'=>(int)$precision];
        }
        return null;
    }

    public static function format(string $value,?array $metadata):?string
    {
        if ($metadata===null || !preg_match('/^-?\d+(?:\.\d+)?$/D',$value)) return null;
        try {
            $precision=$metadata['precision'];
            $mode=$metadata['mode'];
            if ($mode===\ccxt\TICK_SIZE) {
                $step=\Trademinator\BcMath\bcconv($precision);
                $places=strlen(rtrim(explode('.',$step)[1]??'','0'));
            } elseif ($mode===\ccxt\DECIMAL_PLACES) {
                $places=(int)$precision;
            } elseif ($mode===\ccxt\SIGNIFICANT_DIGITS) {
                [$whole,$fraction]=array_pad(explode('.',ltrim($value,'-')),2,'');
                $whole=ltrim($whole,'0');
                $exponent=$whole!==''?strlen($whole)-1:-(strlen($fraction)-strlen(ltrim($fraction,'0')))-1;
                $places=(int)$precision-1-$exponent;
            } else return null;
            if (abs($places)>100) return null;
            // Round the decimal string itself; CCXT's PHP formatter may cast values to float.
            $factor=$places<0?'1'.str_repeat('0',-$places):null;
            if ($factor!==null) $value=bcdiv($value,$factor,1);
            $scale=max(0,$places);
            $half='0.'.str_repeat('0',$scale).'5';
            $result=bcadd($value,str_starts_with($value,'-')?'-'.$half:$half,$scale);
            if ($factor!==null) $result=bcmul($result,$factor,0);
            if (bccomp($result,'0',$scale)===0) return '0';
            return str_contains($result,'.')?rtrim(rtrim($result,'0'),'.'):$result;
        } catch (\Throwable) { return null; }
    }

    /** Runs only in the reporting subprocess. Public CCXT metadata; no credentials. */
    private static function lookup(string $dir,string $exchange,string $symbol):?array
    {
        if (!preg_match('/^[a-z][a-z0-9]{1,40}$/D',$exchange)) return null;
        $file=$dir.'/sales-precision-'.hash('sha256',$exchange.'|'.$symbol).'.json';
        if (is_link($file) || is_link($dir)) return null;
        if (is_file($file) && filesize($file)<4096) {
            $cached=json_decode(file_get_contents($file),true);
            if (($cached['until']??0)>time() && ($cached['exchange']??null)===$exchange && ($cached['symbol']??null)===$symbol) {
                return $cached['metadata']??null;
            }
        }
        $metadata=null;
        try {
            $class='\\ccxt\\'.$exchange;
            if (!class_exists($class)) return null;
            $api=new $class(['enableRateLimit'=>true,'timeout'=>4000,'maxRetriesOnFailure'=>0]);
            $api->load_markets();
            $market=$api->market($symbol);
            if (($market['symbol']??null)===$symbol && ($market['spot']??false)===true) {
                $metadata=self::metadata($market,$api->currencies[$market['quote']]??[],$api->precisionMode);
            }
        } catch (\Throwable) { /* Missing exchange evidence must not hide the sales. */ }
        try {
            Paths::atomicJson($file,['exchange'=>$exchange,'symbol'=>$symbol,'metadata'=>$metadata,
                'until'=>time()+($metadata===null?60:3600)]);
        } catch (\Throwable) { /* Cache failure is not an accounting failure. */ }
        return $metadata;
    }

    public static function enrich(array $report,string $dir,string $symbol):array
    {
        $metadata=self::lookup($dir,(string)($report['exchange']??''),$symbol);
        foreach ($report['sales'] as &$sale) {
            $formatted=self::format((string)$sale['profit'],$metadata);
            if ($formatted!==null) $sale['profit_display']=$formatted;
        }
        return $report;
    }
}
