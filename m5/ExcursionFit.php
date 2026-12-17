<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M4\Decimal as D;

/** Equally spaced completed candles. Floating point is confined to the statistical estimate. */
final class ExcursionFit
{
    public static function fit(array $rows,int $field,int $length,float $ahead):?array
    {
        if ($length<6 || count($rows)<$length || $ahead<=0) { return null; }
        $values=array_column(array_slice($rows,-$length),$field);
        $center=($length-1)/2;
        $mean=array_sum($values)/$length;
        $xy=0.0;$xx=0.0;$yy=0.0;
        foreach ($values as $i=>$value) {
            $x=$i-$center;$y=(float)$value-$mean;
            $xy+=$x*$y;$xx+=$x*$x;$yy+=$y*$y;
        }
        if ($yy<=0 || !is_finite($yy) || $xy*$xy<0.1*$xx*$yy) { return null; }
        $slope=$xy/$xx;
        $residuals=[];
        foreach ($values as $i=>$value) { $residuals[]=(float)$value-($mean+($i-$center)*$slope); }
        sort($residuals,SORT_NUMERIC);
        $estimate=$mean+($center+$ahead)*$slope;
        return compact('estimate','residuals','slope');
    }

    public static function price(array $fit,int $percentile):?string
    {
        $residuals=$fit['residuals'];
        $estimate=$fit['estimate']+$residuals[(int)round((count($residuals)-1)*$percentile/100)];
        if (!is_finite($estimate) || $estimate<=0) { return null; }
        return D::value(sprintf('%.24F',$estimate));
    }

    /** Walk forward on identical completed windows. Yield after each opportunity for cooperative scheduling. */
    public static function validate(array $rows,string $side,int $steps):\Generator
    {
        if ($steps<1 || count($rows)<max(6,5*$steps)+$steps) { return; }
        $buy=$side==='buy';$field=$buy?3:2;
        $lengths=array_unique(array_map(fn($k)=>max(6,(int)ceil($steps*$k)),[0.5,1,2,3,5]));
        for ($i=max($lengths);$i+$steps<=count($rows);$i+=$steps) {
            $training=array_slice($rows,$i-max($lengths),max($lengths));
            $future=array_column(array_slice($rows,$i,$steps),$field);
            $extreme=$buy?D::min(...$future):D::max(...$future);
            $range=0.0;
            foreach ($training as $bar) { $range+=(float)$bar[2]-(float)$bar[3]; }
            $scale=$range/count($training)*sqrt($steps);
            if ($scale<=0) { continue; }
            $scores=[];
            foreach ($lengths as $length) {
                $fit=self::fit($training,$field,$length,$steps);
                if (!$fit) { continue; }
                foreach ([5,10,15,20,25] as $tail) {
                    $q=$buy?$tail:100-$tail;
                    $p=self::price($fit,$q);
                    if ($p===null) { continue; }
                    $miss=$buy?D::cmp($p,$extreme)<0:D::cmp($p,$extreme)>0;
                    $scores[$length.'-'.$q]=abs((float)$p-(float)$extreme)/$scale*($miss?2:1);
                }
            }
            yield $scores;
        }
    }
}
