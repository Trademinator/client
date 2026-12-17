<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M4\{Application,Decimal as D,LiveFeed};
use Trademinator\Indicators\Indicators;
use function Trademinator\Indicators\normalize_ticker;

/** Public CCXT history scoped to one feed instance. Never merge projections into this cache. */
final class ShortHistory
{
    private array $cache=[];
    public function __construct(private readonly object $feed) {}

    public static function periods(array $names,int $period,int $remaining):array
    {
        $supported=[];
        foreach ($names as $name) {
            if (!preg_match('/^[1-9][0-9]{0,4}[mhdw]$/D',$name)) { continue; }
            $ms=Application::periodMs($name);
            if ($ms<$period) { $supported[$ms]=$name; }
        }
        ksort($supported);
        $smallest=array_key_first($supported);
        if (!$smallest) { return []; }
        $chosen=[];
        foreach ([4,16] as $divisor) {
            $target=$remaining/$divisor;
            $sorted=array_keys(array_diff_key($supported,$chosen));
            usort($sorted,fn($a,$b)=>abs($a-$target)<=>abs($b-$target));
            if ($sorted) { $chosen[$sorted[0]]=$supported[$sorted[0]]; }
        }
        return [$smallest=>$supported[$smallest]]+$chosen;
    }

    private function closed(string $symbol,string $name,int $ms,int $now):array
    {
        $rows=$this->cache[$symbol][$name]??[];
        $last=array_key_last($rows);
        if ($last===null || $last+2*$ms<=$now) {
            $since=$last!==null && $now-$last<500*$ms?$last+$ms:null;
            foreach ($this->feed->fetch_ohlcv($symbol,$name,$since,500) as $row) {
                if (!is_int($row[0]) || $row[0]+$ms>$now) { continue; }
                $bar=[$row[0]];
                for ($i=1;$i<=5;$i++) { $bar[]=D::value(LiveFeed::decimal($row[$i]),$i!==5); }
                $rows[$row[0]]=$bar;
            }
            ksort($rows);
            $this->cache[$symbol][$name]=$rows=array_slice($rows,-500,null,true);
        }
        if (!$rows || array_key_last($rows)+2*$ms<=$now) { return []; }
        $tail=[];$expected=array_key_last($rows);
        foreach (array_reverse($rows,true) as $at=>$row) {
            if ($at!==$expected) { break; }
            $tail[]=$row;$expected-=$ms;
        }
        return array_reverse($tail);
    }

    public function enrich(array $signal,string $symbol,int $period,int $now,int $next):array
    {
        $context=$signal['backup_context']??[];
        if (($context['supported']??false)!==true) { return $signal; }
        unset($context['local_atr'],$context['candles'],$context['direction'],$context['winner']);
        $series=[];
        foreach (self::periods(array_keys($this->feed->timeframes??[]),$period,$next-$now) as $ms=>$name) {
            try { $rows=$this->closed($symbol,$name,$ms,$now); }
            catch (\Throwable) { continue; }
            if (count($rows)>=3) { $series[$ms]=$rows; }
        }
        ksort($series);
        $direction=[];
        foreach ($series as $ms=>$rows) {
            if (!isset($context['local_atr']) && count($rows)>=16) {
                $ticks=$rows;
                normalize_ticker($ticks,reindex:true,indexUnit:'milliseconds');
                $key=(new Indicators())->atr($ticks,14);
                $context['local_atr']=D::value(end($ticks)[$key],true);
                $context['period_ms']=$ms;
                $context['candles']=$rows;
            }
            $last=end($rows);
            $direction[$ms]=D::cmp($last[4],$rows[count($rows)-3][4]);
            $start=intdiv($now,$period)*$period;
            $part=array_values(array_filter($rows,fn($r)=>$r[0]>=$start));
            if (!empty($part) && $part[0][0]===$start && !isset($volume)) {
                $volume='0';
                foreach ($part as $row) { $volume=D::add($volume,$row[5]); }
                $context['observed']=[$start,$part[0][1],D::max(...array_column($part,2)),
                    D::min(...array_column($part,3)),$last[4],$volume];
                $context['elapsed_ms']=count($part)*$ms;
            }
        }
        $context['direction']=$direction;
        $signal['backup_context']=$context;
        return $signal;
    }
}
