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

    public static function enqueue(string $dir,string $scope,array $rows,string $side,int $steps):?array
    {
        if ($steps<1 || count($rows)<max(6,5*$steps)+$steps) { return null; }
        $path=$dir.'/backup-'.hash('sha256',$scope.'|'.$side.'|'.$steps);
        $cached=is_file($path.'.winner')?json_decode((string)file_get_contents($path.'.winner'),true):null;
        if (($cached['at']??0)<time()-604800 && !is_file($path.'.job')) {
            Paths::atomicStatusJson($path.'.job',compact('rows','side','steps'));
        }
        return $cached['winner']??null;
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
        if (!is_file($lock) || is_link($lock) || !($h=fopen($lock,'rb'))) { return; }
        try {
            if (!flock($h,LOCK_SH|LOCK_NB)) { return; }
            $start=self::cpu();
            if (!$this->job) {
                $files=glob($this->directory.'/backup-*.job')?:[];
                if (!$files) { return; }
                $this->file=$files[0];
                $input=json_decode((string)file_get_contents($this->file),true,512,JSON_THROW_ON_ERROR);
                $this->job=ExcursionFit::validate($input['rows'],$input['side'],$input['steps']);
                $this->samples=0;$this->totals=[];
            } else { $this->job->next(); }
            if ($this->job->valid()) {
                $scores=$this->job->current();
                if ($scores) {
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
                    [$length,$percentile]=array_map('intval',explode('-',array_key_first($this->totals)));
                    $winner=compact('length','percentile');
                }
                Paths::atomicStatusJson($path,['at'=>time(),'winner'=>$winner,'samples'=>$this->samples]);
                unlink($this->file);
                $this->job=null;
            }
            $used=max(0.0001,self::cpu()-$start);
            $this->next=microtime(true)+$used*100/self::profile($this->directory);
        } finally { fclose($h); }
    }
}
