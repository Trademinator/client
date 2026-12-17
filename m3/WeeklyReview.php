<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use DateTimeImmutable;
use Trademinator\Client\M1\Paths;

/** One persisted deadline per live account. Only a verified success advances it. */
final class WeeklyReview
{
    private const WEEK=604800000;
    private array $state;
    public function __construct(private readonly string $path,int $now)
    {
        $saved=is_file($path)?json_decode((string)file_get_contents($path),true):null;
        if (is_int($saved['due']??null)) { $this->state=$saved;return; }
        $this->state=['due'=>is_file($path)?$now:self::saturday($now),'last_success'=>null];
        Paths::atomicJson($path,$this->state);
    }
    public static function saturday(int $now):int
    {
        $time=(new DateTimeImmutable())->setTimestamp(intdiv($now,1000));
        $date=$time->setTime(23,0)->modify('+'.((6-(int)$time->format('w')+7)%7).' days');
        if ($date->getTimestamp()*1000<$now) { $date=$date->modify('+7 days'); }
        return $date->getTimestamp()*1000;
    }
    public function deadline():int { return $this->state['due']; }
    private array $bucket=[0,0,0,0,0,0];
    private ?int $slot=null;
    private const WEIGHTS=[0.10,0.10,0.20,0.25,0.15,0.20];
    private const INTERVAL=900000;

    /** Quarter-hour bins, local calendar. Missing intervals never count as quiet. */
    public function observe(int $now,array $activity):void
    {
        $slot=intdiv($now,self::INTERVAL);
        if ($this->slot!==null && $this->slot!==$slot) {
            $time=$this->slot*self::INTERVAL;
            $i=self::index($time);
            $prior=$this->state['activity'][$i]??null;
            $this->state['activity'][$i]=['at'=>$time,'values'=>$prior
                ?array_map(fn($a,$b)=>0.75*$a+0.25*$b,$prior['values'],$this->bucket):$this->bucket];
            $this->bucket=[0,0,0,0,0,0];
            $this->save();
        }
        $this->slot=$slot;
        foreach ($activity as $i=>$value) {
            if (isset($this->bucket[$i]) && is_numeric($value) && is_finite((float)$value)) {
                $this->bucket[$i]+=max(0,(float)$value);
            }
        }
    }
    private function save():void
    {
        Paths::atomicStatusJson($this->path,$this->state);
    }
    private static function index(int $ms):int
    {
        $t=intdiv($ms,1000);
        return (int)date('w',$t)*96+(int)date('G',$t)*4+intdiv((int)date('i',$t),15);
    }
    private function optimize(int $now,int $window):int
    {
        $default=min(self::saturday($now+1),$now+self::WEEK);
        $bins=array_filter($this->state['activity']??[],fn($bin)=>$bin['at']>=$now-2*self::WEEK);
        if (count($bins)<604 || !($this->state['initial_complete']??false)) { return $default; }
        $weights=$this->state['weights']??self::WEIGHTS;
        $scales=[];
        foreach ($weights as $i=>$w) {
            $scales[$i]=max(0.000001,max(array_column(array_column($bins,'values'),$i)));
        }
        $cost=[];
        foreach ($bins as $index=>$bin) {
            $cost[$index]=0;
            foreach ($weights as $i=>$w) { $cost[$index]+=$w*$bin['values'][$i]/$scales[$i]; }
        }
        $slots=max(1,(int)ceil($window/self::INTERVAL));
        $windows=[];
        foreach ($cost as $index=>$score) {
            for ($j=1;$j<$slots;$j++) {
                if (!isset($cost[($index+$j)%672])) { continue 2; }
                $score+=$cost[($index+$j)%672];
            }
            $windows[$index]=$score/$slots;
        }
        if (!$windows) { return $default; }
        asort($windows);
        $best=array_key_first($windows);
        $current=$this->state['chosen']??null;
        if ($current!==null && isset($windows[$current]) && $current!==$best) {
            $sustained=($this->state['candidate']??null)===$best;
            $this->state['candidate']=$best;
            if ($windows[$current]<0.70 && (!$sustained || $windows[$best]>=0.85*$windows[$current])) {
                $best=$current;
            }
        } else { unset($this->state['candidate']); }
        $this->state['chosen']=$best;
        for ($at=(intdiv($now,self::INTERVAL)+1)*self::INTERVAL;$at<=$now+self::WEEK;$at+=self::INTERVAL) {
            if (self::index($at)===$best) { return $at; }
        }
        return $now+self::WEEK;
    }
    public function success(int $now,int $duration):void
    {
        $last=$this->state['duration']??$duration;
        $estimate=(int)ceil(0.75*$last+0.25*$duration);
        $window=(int)ceil(1.2*$estimate);
        $this->state['initial_complete']=($this->state['initial_complete']??false) || date('w H',intdiv($now-$duration,1000))==='6 23';
        $weights=$this->state['weights']??self::WEIGHTS;
        $stress=min(1,max(0,$duration/max(1,$last)-1));
        foreach ($weights as $i=>$weight) {
            $weights[$i]=0.9*$weight+0.1*self::WEIGHTS[$i]*(1+($this->bucket[$i]>0?$stress:0));
        }
        $total=array_sum($weights);
        $this->state['weights']=array_map(fn($w)=>$w/$total,$weights);
        $this->state['due']=$this->optimize($now,$window);
        $this->state['last_success']=$now;
        $this->state['duration']=$estimate;
        $this->state['window_ms']=$window;
        Paths::atomicJson($this->path,$this->state);
    }
}
