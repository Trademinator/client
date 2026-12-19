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
    public static function path(string $dir,string $id):string
    {
        return $dir.'/weekly-'.hash('sha256',$id).'.json';
    }

    /** A separate, small durable file is checked again at the final M5 write guard. */
    public static function blocked(string $dir,string $id,string $symbol):bool
    {
        $path=self::path($dir,$id).'.blocks';
        clearstatcache(true,$path);
        if (is_link($path)) { return true; }
        if (!is_file($path)) { return false; }
        $list=json_decode((string)@file_get_contents($path),true);
        return !is_array($list) || !array_is_list($list) || in_array($symbol,$list,true);
    }

    public function due(int $now):bool
    {
        return $now>=max($this->deadline(),$this->state['retry_ms']??0);
    }

    public function status():array
    {
        return ['due_ms'=>$this->deadline(),'last_success_ms'=>$this->state['last_success']??null,
            'retry_ms'=>$this->state['retry_ms']??null,'window_ms'=>$this->state['window_ms']??null,
            'last_run'=>$this->state['last_run']??null,'blocked_symbols'=>$this->state['blocked_symbols']??[]];
    }

    public function finish(int $start,int $end,array $result):void
    {
        $duration=max(1,$end-$start);
        $this->state['last_run']=['finished_ms'=>$end,'duration_ms'=>$duration]+$result;
        if ($result['reconciled']===true) {
            Paths::atomicJson($this->path.'.blocks',[]);
            unset($this->state['retry_ms'],$this->state['attempt'],$this->state['blocked_symbols']);
            $this->success($end,$duration);
            return;
        }
        $attempt=min(5,1+($this->state['attempt']??0));
        $this->state['attempt']=$attempt;
        $this->state['retry_ms']=$end+min(900000,60000*(2**($attempt-1)));
        if (!empty($result['blocked_symbols'])) {
            $symbols=array_values(array_unique([...($this->state['blocked_symbols']??[]),...$result['blocked_symbols']]));
            Paths::atomicJson($this->path.'.blocks',$symbols);
            $this->state['blocked_symbols']=$symbols;
        }
        Paths::atomicJson($this->path,$this->state);
    }

    public function deadline():int { return $this->state['due']; }
    private array $bucket=[0,0,0,0,0,0];
    private ?int $slot=null;
    private array $tickerVolume=[];
    private array $marketVolume=[];

    /** Use relative changes in rolling public volume where the ticker includes it. */
    public function tickerVolume(string $symbol,mixed $value):float
    {
        if (!is_numeric($value) || !is_finite((float)$value) || $value<0) { return 0.0; }
        $previous=$this->tickerVolume[$symbol]??null;
        $this->tickerVolume[$symbol]=(float)$value;
        return $previous>0?abs((float)$value/$previous-1):0.0;
    }
    private array $marketChange=[];
    private const WEIGHTS=[0.10,0.10,0.20,0.25,0.15,0.20];
    private const INTERVAL=900000;

    /** Quarter-hour bins, local calendar. Missing intervals never count as quiet. */
    public function observe(int $now,array $activity,?string $symbol=null):void
    {
        $slot=intdiv($now,self::INTERVAL);
        if ($this->slot!==null && $this->slot!==$slot) {
            $time=$this->slot*self::INTERVAL;
            $i=self::index($time);
            // Normalize inside each market before averaging across the account.
            foreach ([$this->marketChange,$this->marketVolume] as $metric=>$markets) {
                $scores=[];
                foreach ($markets as $name=>$value) {
                    $mean=$this->state['means'][$name][$metric]??$value;
                    $scores[]=min(10,$value/max(1e-12,$mean));
                    $this->state['means'][$name][$metric]=0.9*$mean+0.1*$value;
                }
                if ($scores) { $this->bucket[$metric]+=array_sum($scores)/count($scores); }
            }
            $this->marketVolume=$this->marketChange=[];
            $prior=$this->state['activity'][$i]??null;
            $this->state['activity'][$i]=['at'=>$time,'values'=>$prior
                ?array_map(fn($a,$b)=>0.75*$a+0.25*$b,$prior['values'],$this->bucket):$this->bucket];
            $this->bucket=[0,0,0,0,0,0];
            $this->save();
        }
        $this->slot=$slot;
        if ($symbol!==null && $symbol!=='') {
            foreach ([0=>'marketChange',1=>'marketVolume'] as $index=>$property) {
                $value=$activity[$index]??0;
                if (is_numeric($value) && is_finite((float)$value) && $value>0) {
                    $this->{$property}[$symbol]=($this->{$property}[$symbol]??0)+$value;
                }
                unset($activity[$index]);
            }
        }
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
        if ($slots>672) { return $default; }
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
        $run=$this->state['last_run']??[];
        $stress=min(1,max(0,$duration/max(1,$last)-1,($run['cpu_fraction']??0),
            ($run['lease_wait_ms']??0)/max(1,$duration),($run['interruptions']??0)/3));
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
