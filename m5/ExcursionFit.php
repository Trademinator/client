<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Rubix\ML\Datasets\Labeled;
use Rubix\ML\Regressors\Ridge;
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
        // Centred observations keep the intercept well conditioned. A zero penalty is ordinary least squares.
        $samples=[];
        foreach ($values as $i=>$value) { $samples[]=[(float)($i-$center)]; }
        $model=new Ridge(0.0);
        $model->train(new Labeled($samples,array_map('floatval',$values)));
        $slope=$model->coefficients()[0];
        $mean=$model->bias();
        $residuals=[];
        foreach ($values as $i=>$value) { $residuals[]=(float)$value-($mean+($i-$center)*$slope); }
        sort($residuals,SORT_NUMERIC);
        $estimate=$mean+($center+$ahead)*$slope;
        return compact('estimate','residuals','slope')+['r2'=>min(1.0,$xy*$xy/($xx*$yy))];
    }

    public static function price(array $fit,int $percentile):?string
    {
        $residuals=$fit['residuals'];
        $estimate=$fit['estimate']+$residuals[(int)round((count($residuals)-1)*$percentile/100)];
        if (!is_finite($estimate) || $estimate<=0) { return null; }
        return D::value(sprintf('%.24F',$estimate));
    }

    public static function excursion(array $rows,bool $buy,int $steps):string
    {
        $values=[];
        for ($i=count($rows)-$steps;$i>=0;$i-=$steps) {
            $bars=array_slice($rows,$i,$steps);
            $prices=array_column($bars,$buy?3:2);
            $values[]=D::max('0',$buy?D::sub($bars[0][1],D::min(...$prices)):D::sub(D::max(...$prices),$bars[0][1]));
        }
        if (!$values) { return '0'; }
        usort($values,D::cmp(...));
        return D::div(D::add($values[intdiv(count($values)-1,2)],$values[intdiv(count($values),2)]),'2');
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
            $range=0.0;$prior=null;
            foreach ($training as $bar) {
                $range+=max((float)$bar[2],$prior??(float)$bar[2])-min((float)$bar[3],$prior??(float)$bar[3]);
                $prior=(float)$bar[4];
            }
            $scale=$range/count($training)*sqrt($steps);
            if ($scale<=0) { continue; }
            $scores=[];
            $anchor=end($training)[4];
            foreach (['windows'=>$steps,'extreme'=>1] as $label=>$width) {
                $movement=D::mul(self::excursion($training,$buy,$width),(string)($steps/$width));
                $p=$buy?D::sub($anchor,$movement):D::add($anchor,$movement);
                $miss=$buy?D::cmp($p,$extreme)<0:D::cmp($p,$extreme)>0;
                $scores[$label]=abs((float)$p-(float)$extreme)/$scale*($miss?2:1);
            }
            $scores['excursion']=max(0,($buy?1:-1)*((float)$anchor-(float)$extreme))/$scale;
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
