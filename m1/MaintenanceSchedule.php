<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use DateTimeImmutable;
use DateTimeZone;

/** Fixed-size, four-week activity model. Wall-clock schedules; no history-table reads. */
final class MaintenanceSchedule
{
    public const INITIAL_SLOT=5*48+46; // Monday=0, Saturday 23:00.
    public array $state;
    private DateTimeZone $zone;
    public function __construct(int $now,array $saved=[],string $timezone='America/Toronto')
    {
        $this->zone=new DateTimeZone($timezone);
        $valid=($saved['version']??null)===1 && ($saved['timezone']??null)===$timezone
            && is_int($saved['slot']??null) && $saved['slot']>=0 && $saved['slot']<336
            && is_int($saved['due']??null) && is_array($saved['weeks']??null) && count($saved['weeks'])<=4;
        $this->state=$valid?array_intersect_key($saved,array_flip(['version','timezone','slot','due','last_success','last_minute','weeks'])):['version'=>1,'timezone'=>$timezone,'slot'=>self::INITIAL_SLOT,
            'due'=>$this->next(self::INITIAL_SLOT,$now-1),'last_success'=>null,'last_minute'=>null,'weeks'=>[]];
        $this->state['last_success']=is_int($this->state['last_success']??null)?$this->state['last_success']:null;
        $this->state['last_minute']=is_int($this->state['last_minute']??null)?$this->state['last_minute']:null;
        foreach ($this->state['weeks'] as $week=>$buckets) {
            if (!is_string($week) || !preg_match('/^[0-9]{4}-[0-9]{2}$/D',$week) || !is_array($buckets)) { unset($this->state['weeks'][$week]);continue; }
            foreach($buckets as $slot=>$bucket) {
                if (!is_int($slot) || $slot<0 || $slot>=336 || !is_array($bucket)
                    || !is_int($bucket['n']??null) || $bucket['n']<1 || $bucket['n']>30
                    || !is_numeric($bucket['sum']??null) || !is_finite((float)$bucket['sum']) || $bucket['sum']<0 || $bucket['sum']>6600) {
                    unset($this->state['weeks'][$week][$slot]);
                } else { $this->state['weeks'][$week][$slot]=['n'=>$bucket['n'],'sum'=>(float)$bucket['sum']]; }
            }
        }
    }
    private function local(int $time):DateTimeImmutable { return (new DateTimeImmutable('@'.$time))->setTimezone($this->zone); }
    public function next(int $slot,int $after):int
    {
        $day=intdiv($slot,48);$hour=intdiv($slot%48,2);$minute=($slot%2)*30;
        $start=$this->local($after)->setTime(0,0);
        for($i=0;$i<=14;$i++) {
            $candidate=$start->modify('+'.$i.' days')->setTime($hour,$minute);
            if ((int)$candidate->format('N')-1===$day && $candidate->getTimestamp()>$after) { return $candidate->getTimestamp(); }
        }
        throw new \RuntimeException('Cannot calculate maintenance date.');
    }
    public function sample(int $now,?float $cpu,float $lag,bool $writes):void
    {
        $minute=intdiv($now,60);
        if ($minute<=($this->state['last_minute']??-1)) { return; }
        $this->state['last_minute']=$minute;
        $date=$this->local($now);$week=$date->format('o-W');
        $keep=[];for($i=0;$i<4;$i++) { $keep[]=$date->modify('-'.$i.' weeks')->format('o-W'); }
        $this->state['weeks']=array_intersect_key($this->state['weeks'],array_flip($keep));
        // Unknown CPU is missing evidence, not zero activity.
        if ($cpu===null || !is_finite($cpu) || !is_finite($lag)) { return; }
        $slot=((int)$date->format('N')-1)*48+(int)$date->format('G')*2+intdiv((int)$date->format('i'),30);
        $bucket=$this->state['weeks'][$week][$slot]??['n'=>0,'sum'=>0.0];
        if (!is_array($bucket) || !is_int($bucket['n']??null) || !is_numeric($bucket['sum']??null)) { $bucket=['n'=>0,'sum'=>0.0]; }
        // DST repeated hours cannot overweight one weekly observation.
        if ($bucket['n']>=30) { return; }
        $score=max(0,min(100,$cpu))+min(100,max(0,$lag)/5)+($writes?20:0);
        ++$bucket['n'];$bucket['sum']+=$score;$this->state['weeks'][$week][$slot]=$bucket;
    }
    public function choice():int
    {
        $scores=[];
        for($slot=0;$slot<336;$slot++) {
            $means=[];
            foreach($this->state['weeks'] as $week) {
                $b=$week[$slot]??null;
                if (is_array($b) && is_int($b['n']??null) && $b['n']>=20 && is_numeric($b['sum']??null)) { $means[]=$b['sum']/$b['n']; }
            }
            if(count($means)>=3) { $scores[$slot]=array_sum($means)/count($means); }
        }
        $current=$this->state['slot'];
        if (!isset($scores[$current])) { return $current; }
        $best=$current;
        foreach($scores as $slot=>$score) { if ($score<$scores[$best]) { $best=$slot; } }
        return $scores[$best]<$scores[$current]*.8?$best:$current;
    }
    public function completed(int $now):void
    {
        $this->state['slot']=$this->choice();$this->state['last_success']=$now;
        // A changed weekday cannot cause a second maintenance run the next day.
        $this->state['due']=$this->next($this->state['slot'],$now+6*86400-1);
    }
    public function status():array
    {
        return ['timezone'=>$this->state['timezone'],'next_at'=>$this->local($this->state['due'])->format(DATE_ATOM),
            'last_success'=>$this->state['last_success'],'slot'=>$this->state['slot'],
            'observed_weeks'=>count($this->state['weeks']),'adaptive'=>$this->state['slot']!==self::INITIAL_SLOT];
    }
}
