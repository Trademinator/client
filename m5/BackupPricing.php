<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M4\Decimal as D;

/** Prices stay decimal. Statistical estimates never authorize a trade. */
final class BackupPricing
{
    public static function partial(array $candle, string $price, int $elapsed, int $target): array
    {
        if ($elapsed<=0 || $target<0) { throw new \InvalidArgumentException('Missing observed volume interval.'); }
        [$start,$open,$high,$low,,$volume]=$candle;
        $extra=D::div(D::mul($volume,(string)max(0,$target-$elapsed)),(string)$elapsed);
        return [$start,$open,D::max($high,$price),D::min($low,$price),$price,D::add($volume,$extra)];
    }

    private static function median(array $values):string
    {
        usort($values,D::cmp(...));
        $n=count($values);
        return D::div(D::add($values[intdiv($n,2)],$values[intdiv($n-1,2)]),'2');
    }

    private static function distance(string $a,string $b):string
    {
        return D::sub(D::max($a,$b),D::min($a,$b));
    }

    /** Best to worst book order. Windows span ticks, not array positions. */
    /** Presets are bounded locally. Cache values cannot supply arbitrary thresholds. */
    public static function liquidity(array $levels,string $tick,string $atr,string $scaled,string $main,string $projection,bool $buy,int $preset):array
    {
        [$mad,$floor,$width,$k1,$k2]=match ($preset) {
            1=>['2','0.25','0.5','0.35','0.35'],
            2=>['4','0.75','1','0.75','0.65'],
            default=>['3','0.5','1','0.5','0.5'],
        };
        $radius=D::min(D::mul($scaled,$k1),D::mul(self::distance($main,$projection),$k2));
        return self::clusters($levels,$tick,D::mul($atr,$width),$projection,$radius,$buy,$mad,$floor);
    }

    private static function clusters(array $levels,string $tick,string $atr,string $projection,string $radius,bool $buy,
        string $multiplier='3',string $floor='0.5'):array
    {
        $prices=[];$sum=['0'];
        foreach ($levels as [$price,$quantity]) {
            $prices[]=$price;
            $sum[]=D::add(end($sum),$quantity);
        }
        $n=count($prices);
        if ($n<3) { return []; }
        $hits=[];
        foreach ([1,3,5,10,20] as $width) {
            $span=D::mul((string)($width-1),$tick);
            if (D::cmp($span,$atr)>0) { break; }
            $q=[];$ends=[];$j=0;
            foreach ($prices as $i=>$p) {
                while ($j<$n && D::cmp(self::distance($p,$prices[$j]),$span)<=0) { ++$j; }
                $ends[$i]=$j-1;
                $q[]=D::sub($sum[$j],$sum[$i]);
            }
            $median=self::median($q);
            $mad=self::median(array_map(fn($v)=>self::distance($v,$median),$q));
            $threshold=D::add($median,D::max(D::mul($mad,$multiplier),D::mul($median,$floor)));
            foreach ($q as $i=>$size) {
                if (D::cmp($size,$threshold)>0 && D::cmp(self::distance($prices[$i],$projection),$radius)<=0) {
                    $hits[$i]=max($hits[$i]??$i,$ends[$i]);
                }
            }
        }
        ksort($hits);
        $end=-1;$out=[];
        foreach ($hits as $start=>$last) {
            if ($start>$end) { $out[]=$buy?D::add($prices[$start],$tick):D::sub($prices[$start],$tick); }
            $end=max($end,$last);
        }
        return array_reverse($out);
    }

    /** Closed, contiguous OHLCV. Historical excursion fallback for an uncached method. */
    public static function forecast(string $side,string $main,array $rows,int $period,int $horizon,
        string $localAtr,string $serverAtr,string $tick,array $levels,array $direction=[],?array $winner=null):?array
    {
        if (!$rows || $period<=0 || $horizon<=0) { return null; }
        $buy=$side==='buy';
        $selected=$winner['method']??'linear_regression';
        $width=$selected==='windows'?(int)ceil($horizon/$period):($horizon%$period===0?intdiv($horizon,$period):1);
        if ($selected==='extreme') { $width=1; }
        if ($width>count($rows)) { $width=1; }
        if (isset($winner['r2'])) {
            $rows=array_slice($rows,-max(6,5*(int)ceil($horizon/$period)));
        }
        $distances=[];
        for ($i=count($rows)-$width;$i>=0;$i-=$width) {
            $extremes=array_column(array_slice($rows,$i,$width),$buy?3:2);
            $d=$buy?D::sub($rows[$i][1],D::min(...$extremes)):D::sub(D::max(...$extremes),$rows[$i][1]);
            $distances[]=D::max('0',$d);
        }
        $movement=self::median($distances);
        $duration=(string)($width*$period);
        // Avoid truncating a repeating decimal speed before rounding to the exchange tick.
        $projectedGap=D::div(D::mul($movement,(string)$horizon),$duration);
        $speed=D::div($movement,$duration);
        $method=$width*$period===$horizon?'equivalent_windows':'open_extreme';
        $ahead=$horizon/$period;
        $length=$winner['length']??(isset($winner['r2'])?max(6,(int)ceil(3*$ahead)):(int)ceil(3*$ahead));
        $percentile=$winner['percentile']??($buy?15:85);
        $fit=$selected==='linear_regression'?ExcursionFit::fit($rows,$buy?3:2,$length,$ahead):null;
        if ($fit && $fit['r2']*100>=($winner['r2']??10)) {
            $estimate=ExcursionFit::price($fit,$percentile);
            if ($estimate!==null) {
                $distance=$buy?D::sub($main,$estimate):D::sub($estimate,$main);
                if (D::cmp($distance,'0')>0) {
                    $projectedGap=$distance;
                    $speed=D::div($distance,(string)$horizon);
                    $method='linear_regression';
                }
            }
        }
        $close=ExcursionFit::fit($rows,4,$length,$ahead);
        if ($close) { $direction['close']=$close['slope']<=>0; }
        $scaled=D::mul($localAtr,bcsqrt(D::div((string)$horizon,(string)$period),24));
        $multiple=$winner['atr_multiple']??'1';
        $cap=D::min($serverAtr,D::mul($scaled,$multiple));
        $confidence=$direction?D::div((string)array_sum($direction),(string)count($direction)):'0';
        $weight=$winner['direction_weight']??'0.10';
        $factor=D::add('1',D::mul($confidence,$buy?D::sub('0',$weight):$weight));
        $gap=D::min($cap,D::mul($projectedGap,$factor));
        if (D::cmp($gap,$tick)<0) { return null; }
        $price=$buy?D::sub($main,$gap):D::add($main,$gap);
        if (D::cmp($price,'0')<=0) { return null; }
        $projection=D::step($price,$tick,$buy);
        $radius=D::min(D::mul($scaled,'0.5'),D::mul($gap,'0.5'));
        $clusters=isset($winner['liquidity'])
            ?self::liquidity($levels,$tick,$localAtr,$scaled,$main,$projection,$buy,$winner['liquidity'])
            :self::clusters($levels,$tick,$localAtr,$projection,$radius,$buy);
        return compact('method','length','percentile','projection','clusters','cap','horizon','confidence','direction')+['speed_per_second'=>D::mul($speed,'1000')];
    }

    /** One synchronous request at a time. Both callbacks must check current evidence. */
    public static function select(string $side,string $main,string $tick,array $forecast,float $baseline,
        callable $eligible,callable $infer,callable $current):?string
    {
        if (!is_finite($baseline) || $baseline<0 || $baseline>=1) { return null; }
        $buy=$side==='buy';$seen=[];
        $queue=$forecast['clusters']?:[$forecast['projection']];
        $p=end($queue);
        while ($current()) {
            if ($queue) { $p=array_shift($queue); }
            else {
                $gap=D::step(D::mul(self::distance($main,$p),'0.75'),$tick);
                if (D::cmp($gap,$tick)<0) { break; }
                $p=$buy?D::sub($main,$gap):D::add($main,$gap);
            }
            if (D::cmp($p,'0')<=0) { continue; }
            $p=D::value($p,true);
            $gap=$buy?D::sub($main,$p):D::sub($p,$main);
            if (isset($seen[$p]) || D::cmp($gap,$tick)<0 || D::cmp($gap,$forecast['cap'])>0
                || D::cmp(D::step($p,$tick),$p)!==0 || !$eligible($p)) { continue; }
            $seen[$p]=true;
            if (!$current()) { break; }
            $answer=$infer($p);
            if (!$current() || ($answer['comparable']??false)!==true) { break; }
            $score=$answer['confidence']??null;
            if ((!is_float($score) && !is_int($score)) || !is_finite($score) || $score<0 || $score>1) { break; }
            if (($answer['action']??null)===$side && $score>$baseline) {
                return $eligible($p) && $current()?$p:null;
            }
        }
        return null;
    }
}
