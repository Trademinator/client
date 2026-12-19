<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** Offline walk-forward scoring. Every candidate is evaluated at the same timestamps. */
final class Calibration
{
    public const VERSION=2;
    private array $scores=[],$errors=[],$execution=[],$parameters=[];
    private array $observations=[];
    private ?array $selected=null;
    private int $samples=0,$replays=0;
    public function __construct(private readonly ?array $incumbent=null) {}

    public static function valid(mixed $winner):bool
    {
        if (!is_array($winner) || !in_array($winner['method']??null,['linear_regression','windows','extreme'],true)) { return false; }
        if ($winner['method']==='linear_regression' && (!is_int($winner['length']??null) || $winner['length']<6
            || $winner['length']>10000 || !in_array($winner['percentile']??null,[5,10,15,20,25,75,80,85,90,95],true))) { return false; }
        return in_array($winner['liquidity']??0,[0,1,2],true)
            && in_array($winner['retention']??'0.25',['0.125','0.25','0.375'],true)
            && in_array($winner['reach']??'1',['0.5','1','1.5'],true)
            && in_array($winner['atr_multiple']??null,['0.5','1','1.5','2'],true)
            && in_array($winner['r2']??null,[10,25,50],true)
            && in_array($winner['direction_weight']??null,['0','0.1','0.2'],true);
    }

    public static function contiguous(array $rows):bool
    {
        if (!array_is_list($rows) || count($rows)<2) { return false; }
        $period=$rows[1][0]-$rows[0][0];
        if ($period<=0) { return false; }
        foreach ($rows as $i=>$row) {
            if (!is_array($row) || count($row)!==6 || !is_int($row[0]) || $row[0]!==$rows[0][0]+$i*$period) { return false; }
            foreach ([1,2,3,4,5] as $field) {
                if (!is_numeric($row[$field]) || !is_finite((float)$row[$field]) || $row[$field]<0 || ($field!==5 && $row[$field]==0)) { return false; }
            }
            if ($row[2]<max($row[1],$row[4]) || $row[3]>min($row[1],$row[4])) { return false; }
        }
        return true;
    }

    public function walk(array $rows,string $side,int $steps,?ReplayTape $tape=null):\Generator
    {
        if ($steps<1 || !in_array($side,['buy','sell'],true) || !self::contiguous($rows)) { return; }
        $buy=$side==='buy';$sign=$buy?1:-1;$field=$buy?3:2;
        $period=$rows[1][0]-$rows[0][0];
        $lengths=array_unique(array_map(fn($m)=>max(6,(int)ceil($steps*$m)),[0.5,1,2,3,5]));
        $width=max($lengths);
        $atr=0.0;
        $first=max(15,$width,count($rows)-96*$steps);
        for ($i=1;$i+$steps<=count($rows);$i++) {
            $bar=$rows[$i-1];
            $previous=$rows[max(0,$i-2)][4];
            $range=max($bar[2],$previous)-min($bar[3],$previous);
            $atr+=($range-$atr)/min(14,$i);
            if ($i<$first || ($i-$first)%$steps || $atr<=0) { continue; }
            $scale=$atr*sqrt($steps);
            $anchor=(float)$bar[4];
            $training=array_slice($rows,$i-$width,$width);
            $start=$rows[$i][0];
            $window=$tape?->window($start,$start+$steps*$period,$buy);
            $future=array_column(array_slice($rows,$i,$steps),$field);
            $extreme=(float)($buy?min($future):max($future));
            $fallback=(float)ExcursionFit::excursion($training,$buy,$steps);
            $single=(float)ExcursionFit::excursion($training,$buy,1)*$steps;
            $prices=[];$definitions=[];
            $add=static function(array $params,float $gap,int $direction)use(&$prices,&$definitions,$sign,$scale,$anchor):void {
                foreach (['0.1','0','0.2'] as $weight) {
                    foreach (['1','0.5','1.5','2'] as $multiple) {
                        $spec=$params+['r2'=>10,'atr_multiple'=>$multiple,'direction_weight'=>$weight];
                        $name=implode(':',$spec);
                        $adjusted=max(0,min($scale*$multiple,$gap*(1-$sign*$weight*$direction)));
                        $prices[$name]=$anchor-$sign*$adjusted;
                        $definitions[$name]=$spec;
                    }
                }
            };
            $cold=max(6,3*$steps);
            $close=ExcursionFit::fit($training,4,$cold,$steps);
            $direction=($close['slope']??0)<=>0;
            $add(['method'=>'windows'],$fallback,$direction);
            $add(['method'=>'extreme'],$single,$direction);
            foreach ($lengths as $length) {
                $fit=ExcursionFit::fit($training,$field,$length,$steps);
                $close=ExcursionFit::fit($training,4,$length,$steps);
                foreach ([5,10,15,20,25] as $tail) {
                    $percentile=$buy?$tail:100-$tail;
                    $price=$fit?ExcursionFit::price($fit,$percentile):null;
                    $gap=$price===null?0:$sign*($anchor-$price);
                    foreach ([10,25,50] as $r2) {
                        $use=$gap>0 && $fit['r2']*100>=$r2;
                        $add(['method'=>'linear_regression']+compact('length','percentile','r2'),$use?$gap:$fallback,
                            ($close['slope']??0)<=>0);
                    }
                }
            }
            $cost=[];$simulated=[];
            foreach ($prices as $key=>$price) {
                $error=abs($price-$extreme)/$scale;
                $miss=$sign*($extreme-$price)>0;
                $this->errors[$key][]=$error;
                $this->scores[$key][]=$error*($miss?2:1);
                if ($window) {
                    $token=(string)$price;
                    if (!array_key_exists($token,$cost)) { $cost[$token]=ReplayTape::loss($window,$price,$anchor,$extreme,$scale); }
                    if ($cost[$token]===null) { $window=null; }
                    else { $simulated[$key]=$cost[$token]; }
                }
            }
            if ($window) {
                $speed=($bar[4]-$rows[$i-3][4])/(2*$period);
                $this->observations[]=compact('window','prices','anchor','extreme','scale','atr','speed','sign');
                foreach ($simulated as $key=>$loss) { $this->execution[$key][]=$loss; }
                ++$this->replays;
            }
            $this->parameters=$definitions;
            ++$this->samples;
            yield $start;
        }
        $this->selected=yield from $this->select();
    }

    /** Book-dependent settings require observed execution opportunities, never OHLC touches. */
    private function refine(string $key):\Generator
    {
        $scores=[];$last=null;
        foreach ($this->observations as $o) {
            $window=$o['window'];$price=$o['prices'][$key];$anchor=$o['anchor'];
            $atr=$o['atr'];$scale=$o['scale'];$sign=$o['sign'];
            $tick=$window['rules']['tick_size'];
            $decimal=static fn(float $x)=>sprintf('%.24F',$x);
            $loss=static fn($p)=>ReplayTape::loss($window,$p,$anchor,$o['extreme'],$scale);
            $base=$loss($price);
            foreach ([0,1,2] as $preset) {
                $prices=BackupPricing::liquidity($window['book'][$sign===1?'bids':'asks'],$tick,$decimal($atr),
                    $decimal($scale),$decimal($anchor),$decimal($price),$sign===1,$preset);
                $error=$base;
                foreach ($prices as $p) {
                    if ($sign*($anchor-$p)<(float)$tick || abs($anchor-$p)>$scale*$this->parameters[$key]['atr_multiple']) { continue; }
                    $error=$loss((float)$p)??$base;
                    break;
                }
                $scores['liquidity'][$preset][]=$error;
            }
            if ($last && $last['until']===$window['from']) {
                $prior=$last['price'];
                $old=$loss($prior);
                if ($old!==null && $sign*($anchor-$prior)>0) {
                    foreach (['0.25','0.125','0.375'] as $k) {
                        $scores['retention'][$k][]=abs($price-$prior)<=max((float)$tick,$k*$atr)?$old:$base;
                    }
                }
            }
            $last=['until'=>$window['until'],'price'=>$price];
            yield $window['until'];
            if ($sign*$o['speed']>=0) { continue; }
            $distance=abs($anchor-$price);
            foreach ($window['trades'] as $trade) {
                if ($sign*($price-$trade['price'])<0) { continue; }
                $actual=$trade['source_time_ms']-$window['from'];
                foreach (['1','0.5','1.5'] as $k) {
                    $estimate=($distance/abs($o['speed']))*$distance/($distance+$k*$atr);
                    $scores['reach'][$k][]=abs($estimate-$actual)/($window['until']-$window['from']);
                }
                break;
            }
        }
        $out=array_intersect_key($this->incumbent??[],array_flip(['liquidity','reach','retention']));
        foreach ($scores as $field=>$trials) {
            $n=count(reset($trials));
            if ($n<8) { continue; }
            $split=(int)floor($n*0.75);
            $base=$out[$field]??array_key_first($trials);
            $training=array_map(static fn($losses)=>array_sum(array_slice($losses,0,$split)),$trials);
            asort($training);
            $best=array_key_first($training);
            if (array_sum(array_slice($trials[$best],$split))<0.98*array_sum(array_slice($trials[$base],$split))) {
                $out[$field]=$field==='liquidity'?(int)$best:(string)$best;
            }
        }
        return $out;
    }

    public function result():?array { return $this->selected; }

    private function select():\Generator
    {
        if ($this->samples<8) { return null; }
        $useReplay=$this->replays>=8;
        $scores=$useReplay?$this->execution:$this->scores;
        $n=$useReplay?$this->replays:$this->samples;
        $split=(int)floor($n*0.75);
        $baseline=array_key_first($scores);
        $best=$baseline;$lowest=INF;
        foreach ($scores as $key=>$values) {
            $train=array_sum(array_slice($values,0,$split));
            if ($train<$lowest) { $lowest=$train;$best=$key; }
            if ($this->incumbent && $this->parameters[$key]==array_intersect_key($this->incumbent,$this->parameters[$key])
                && $this->parameters[$key]['method']===$this->incumbent['method']) { $baseline=$key; }
        }
        $loss=static fn(string $key)=>array_sum(array_slice($scores[$key],$split));
        if ($loss($best)>=$loss($baseline)*0.98) { $best=$baseline; }
        $params=$this->parameters[$best];
        if ($useReplay) {
            $params+=yield from $this->refine($best);
        } elseif ($best===$baseline && $this->incumbent) {
            $params+=array_intersect_key($this->incumbent,array_flip(['liquidity','reach','retention']));
        }
        return ['winner'=>$params+['reference'=>$this->errors[$best]],
            'samples'=>$this->samples,'replays'=>$this->replays,'objective'=>$useReplay?'execution':'asymmetric',
            'validation_samples'=>$n-$split,'validation_loss'=>$loss($best)/($n-$split)];
    }
}
