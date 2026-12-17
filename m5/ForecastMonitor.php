<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M1\Paths;

/** A forecast is measured only once all of its future bars are present. */
final class ForecastMonitor
{
    public static function update(string $path,array $rows,string $side,int $steps,array $cached,array $prediction):bool
    {
        if (!$prediction || !$rows || empty($cached['winner']['reference'])) { return false; }
        $file=$path.'.errors';
        $history=is_file($file)?json_decode((string)file_get_contents($file),true):[];
        if (($history['epoch']??null)!==$cached['at']) {
            $history=['epoch'=>$cached['at'],'pending'=>[],'errors'=>[],'times'=>[]];
        }
        $interval=$rows[1][0]-$rows[0][0];
        $map=array_column($rows,null,0);
        $now=end($rows)[0]+$interval;
        foreach ($history['pending'] as $start=>$sample) {
            if ($start+$steps*$interval>$now) { continue; }
            unset($history['pending'][$start]);
            $prices=[];
            for ($i=0;$i<$steps;$i++) {
                $bar=$map[$start+$i*$interval]??null;
                if (!$bar) { continue 2; }
                $prices[]=(float)$bar[$side==='buy'?3:2];
            }
            $actual=$side==='buy'?min($prices):max($prices);
            if ($sample['scale']>0) {
                $miss=$side==='buy'?$sample['price']<$actual:$sample['price']>$actual;
                $history['errors'][]=abs($actual-$sample['price'])/$sample['scale']*($miss?2:1);
                $history['times'][]=$start;
            }
        }
        $history['pending'][$now]??=$prediction;
        $times=$history['times']=array_slice($history['times'],-64);
        $errors=$history['errors']=array_slice($history['errors'],-64);
        Paths::atomicStatusJson($file,$history);
        $reference=$cached['winner']['reference'];
        $count=count($errors);
        if ($count<4 || count($reference)<8) { return false; }
        $frequency=($count-1)*86400000/max(1,end($times)-$times[0]);
        $window=min(32,intdiv(count($reference),2),max(4,(int)ceil($frequency)));
        if ($count<$window) { return false; }
        $means=[];
        for ($i=$window;$i<=count($reference);$i++) {
            $means[]=array_sum(array_slice($reference,$i-$window,$window))/$window;
        }
        sort($means,SORT_NUMERIC);
        $threshold=$means[(int)floor(0.95*(count($means)-1))];
        $cooldown=max(3600,($cached['cpu']??0)*100/Competition::profile(dirname($path)));
        return time()-$cached['at']>=$cooldown && array_sum(array_slice($errors,-$window))/$window>$threshold;
    }
}
