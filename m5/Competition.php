<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M1\Paths;

/** Single cooperative worker per daemon. Each step scores one historical opportunity. */
final class Competition
{
    private ?\Generator $job=null;
    private string $file='';
    private array $totals=[];
    private int $samples=0;
    private float $cost=0;
    private array $history=[],$moves=[];
    private float $next=0;
    public function __construct(private readonly string $directory) {}

    public static function profile(string $dir,?string $value=null):int
    {
        $path=$dir.'/backup-cpu.json';
        if ($value!==null) {
            if (!preg_match('/^(?:[1-9]|[1-9][0-9]|100)$/D',$value)) { throw new \InvalidArgumentException('Invalid ceiling'); }
            Paths::atomicJson($path,['percent'=>(int)$value]);
        }
        $percent=is_file($path)?(json_decode((string)file_get_contents($path),true)['percent']??5):5;
        return is_int($percent) && $percent>=1 && $percent<=100?$percent:5;
    }

    public static function enqueue(string $dir,string $scope,array $rows,string $side,int $steps,array $prediction=[]):?array
    {
        if ($steps<1 || count($rows)<max(6,5*$steps)+$steps) { return null; }
        $path=$dir.'/backup-'.hash('sha256',$scope.'|'.$side.'|'.$steps);
        $cached=is_file($path.'.winner')?json_decode((string)file_get_contents($path.'.winner'),true):null;
        $early=ForecastMonitor::update($path,$rows,$side,$steps,$cached??[],$prediction);
        $age=time()-($cached['at']??0);
        // Prefer a quiet window during the final day. Never postpone an overdue fit.
        $weekly=$age>=604800 || ($age>=518400 && self::quiet($rows));
        if (($early || $weekly) && !is_file($path.'.job')) {
            Paths::atomicStatusJson($path.'.job',compact('rows','side','steps'));
        }
        $winner=$cached['winner']??null;
        if ($winner) { unset($winner['reference']); }
        return $winner;
    }

    public static function quiet(array $rows):bool
    {
        if (count($rows)<12) { return false; }
        $width=max(1,(int)ceil(900000/max(1,$rows[1][0]-$rows[0][0])));
        $range=[];$volume=[];
        for ($end=count($rows);$end>=$width;$end-=$width) {
            $bars=array_slice($rows,$end-$width,$width);
            $range[]=(max(array_column($bars,2))-min(array_column($bars,3)))/max(1e-24,(float)$bars[0][1]);
            $volume[]=array_sum(array_column($bars,5));
        }
        if (count($range)<8) { return false; }
        $scores=[];
        $r=max(1e-24,max($range));$v=max(1e-24,max($volume));
        foreach ($range as $i=>$value) { $scores[]=$value/$r+$volume[$i]/$v; }
        $latest=$scores[0];
        sort($scores,SORT_NUMERIC);
        return $latest<=$scores[intdiv(count($scores),4)];
    }

    private static function cpu():float
    {
        $r=getrusage();
        return $r['ru_utime.tv_sec']+$r['ru_stime.tv_sec']+($r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'])/1e6;
    }

    public function tick():void
    {
        if (microtime(true)<$this->next || !function_exists('getrusage')) { return; }
        $this->next=microtime(true)+5;
        $lock=$this->directory.'/client.sqlite.financial.lock';
        if (is_link($lock) || !($h=fopen($lock,'c+b'))) { return; }
        try {
            if (!flock($h,LOCK_SH|LOCK_NB)) { return; }
            $path=$this->directory.'/weekly-review.lock';
            if (is_link($path) || !($guard=fopen($path,'c+b')) || !flock($guard,LOCK_EX|LOCK_NB)) { return; }
            $start=self::cpu();
            if (!$this->job) {
                $files=glob($this->directory.'/backup-*.job')?:[];
                if (!$files) { return; }
                $this->file=$files[0];
                $input=json_decode((string)file_get_contents($this->file),true,512,JSON_THROW_ON_ERROR);
                $this->job=ExcursionFit::validate($input['rows'],$input['side'],$input['steps']);
                $this->samples=0;$this->totals=[];$this->history=$this->moves=[];$this->cost=0;
            } else { $this->job->next(); }
            if ($this->job->valid()) {
                $scores=$this->job->current();
                if ($scores) {
                    $this->moves[]=$scores['excursion'];
                    unset($scores['excursion']);
                    foreach ($scores as $name=>$error) { $this->history[$name][]=$error; }
                    if (!$this->samples++) { $this->totals=$scores; }
                    else {
                        $this->totals=array_intersect_key($this->totals,$scores);
                        foreach ($this->totals as $k=>$sum) { $this->totals[$k]+=$scores[$k]; }
                    }
                }
            } else {
                $path=substr($this->file,0,-4).'.winner';
                $winner=is_file($path)?(json_decode((string)file_get_contents($path),true)['winner']??null):null;
                if ($this->samples>=8 && $this->totals) {
                    asort($this->totals);
                    $key=array_key_first($this->totals);
                    $winner=['method'=>$key];
                    if (str_contains($key,'-')) {
                        [$length,$percentile]=array_map('intval',explode('-',$key));
                        $winner=['method'=>'linear_regression','length'=>$length,'percentile'=>$percentile];
                    }
                    sort($this->moves,SORT_NUMERIC);
                    $winner['atr_multiple']=sprintf('%.8F',max(0.1,$this->moves[(int)floor(0.95*(count($this->moves)-1))]));
                    $winner['reference']=$this->history[$key];
                }
                Paths::atomicStatusJson($path,['at'=>time(),'winner'=>$winner,'samples'=>$this->samples,'cpu'=>$this->cost]);
                unlink($this->file);
                $this->job=null;
            }
            $used=max(0.0001,self::cpu()-$start);
            $this->cost+=$used;
            $this->next=microtime(true)+$used*100/self::profile($this->directory);
        } finally { if (is_resource($guard??null)) { fclose($guard); } fclose($h); }
    }
}
