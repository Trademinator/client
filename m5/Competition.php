<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M1\Paths;
use Trademinator\Client\M6\Resources;

/** Single cooperative worker per daemon. Each step scores one historical opportunity. */
final class Competition
{
    private ?\Generator $job=null;
    private string $file='';
    private ?Calibration $validation=null;
    private float $cost=0;
    private int $validationEnd=0;
    private float $next=0;
    private bool $idle=false;
    public function idle():bool{return $this->idle;}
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
        if ($steps<1 || $steps>1000 || !in_array($side,['buy','sell'],true) || !Calibration::contiguous($rows)) { return null; }
        $path=$dir.'/backup-'.hash('sha256',$scope.'|'.$side.'|'.$steps);
        if(is_link($path.'.lock')){return null;}
        $lock=fopen($path.'.lock','c+b');
        if (!$lock) { return null; }
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) {
                $cached=self::cache($path,$side);$winner=$cached['winner']??null;
                if($winner){unset($winner['reference']);$winner['epoch']=$cached['epoch'];}
                return $winner??self::legacy($path,$side);
            }
            CalibrationArchive::activate($path);
            $cached=self::cache($path,$side);
            $winner=$cached['winner']??null;
            if ($winner) {
                unset($winner['reference']);
                $winner['epoch']=$cached['epoch'];
            }
            if (!$winner) { $winner=self::legacy($path,$side); }

            $width=max(6,5*$steps);
            $need=max(15,$width)+8*$steps;
            // A long projection may need more than a single CCXT page. Store only
            // completed local bars and never bridge missing periods.
            if (count($rows)<$need) {
                $file=$path.'.bars';
                $old=is_file($file)?json_decode((string)file_get_contents($file),true):[];
                $period=$rows[1][0]-$rows[0][0];
                $end=end($rows)[0];
                if (is_array($old) && $old && end($old)[0]<=$end) {
                    $map=array_column($rows,null,0)+array_column($old,null,0);
                    $rows=[];
                    for ($at=$end;isset($map[$at]) && count($rows)<min(16000,2*$need);$at-=$period) { $rows[]=$map[$at]; }
                    $rows=array_reverse($rows);
                }
                if (!is_array($old) || !$old || end($old)[0]<$end) { Paths::atomicStatusJson($file,$rows); }
            }
            if (isset($prediction['epoch']) && $prediction['epoch']!==($cached['epoch']??null)) { $prediction=[]; }
            $early=ForecastMonitor::update($path,$rows,$side,$steps,$cached,$prediction);
            $age=time()-($cached['at']??0);
            $weekly=$age>=604800 || ($age>=518400 && self::quiet($rows));
            if (count($rows)>=$need && ($early || $weekly) && !is_file($path.'.job')) {
                $attempt=is_file($path.'.attempt')?json_decode((string)file_get_contents($path.'.attempt'),true):null;
                if (($attempt['end']??null)===end($rows)[0] && ($attempt['until']??0)>time()) { return $winner; }
                Paths::atomicStatusJson($path.'.job',compact('rows','side','steps','scope'));
                CalibrationQueue::notify($dir);
            }
            return $winner;
        } finally { fclose($lock); }
    }

    /** Keep the original estimator usable while rebuilding the old weighted error reference. */
    private static function legacy(string $path,string $side):?array
    {
        if (!is_file($path.'.winner')) { return null; }
        $data=json_decode((string)file_get_contents($path.'.winner'),true);
        $w=$data['winner']??null;
        if (isset($data['version']) || !is_array($w) || !in_array($w['method']??null,['windows','extreme','linear_regression'],true)
            || !is_numeric($w['atr_multiple']??null) || (float)$w['atr_multiple']<=0 || (float)$w['atr_multiple']>2) { return null; }
        if ($w['method']==='linear_regression' && (!is_int($w['length']??null) || $w['length']<6 || $w['length']>500
            || !in_array($w['percentile']??null,$side==='buy'?[5,10,15,20,25]:[75,80,85,90,95],true))) { return null; }
        return array_intersect_key($w,array_flip(['method','length','percentile','atr_multiple']));
    }

    private static function cache(string $path,string $side):array
    {
        if (!is_file($path.'.winner')) { return []; }
        $data=json_decode((string)file_get_contents($path.'.winner'),true);
        if (!is_string($data['epoch']??null) || ($data['version']??null)!==Calibration::VERSION || !is_int($data['at']??null)
            || !Calibration::valid($data['winner']??null) || !is_array($data['winner']['reference']??null)) { return []; }
        $p=$data['winner']['percentile']??null;
        if ($p!==null && ($p<50)!==($side==='buy')) { return []; }
        foreach ($data['winner']['reference'] as $error) {
            if (!is_numeric($error) || !is_finite((float)$error) || $error<0) { return []; }
        }
        return $data;
    }

    /** Reuse validated completed history for lookbacks longer than one public page. */
    public static function trainingRows(string $dir,string $scope,string $side,int $steps,array $rows):array
    {
        if (!$rows || count($rows)>=5*$steps) { return $rows; }
        $path=$dir.'/backup-'.hash('sha256',$scope.'|'.$side.'|'.$steps);
        if(is_link($path.'.lock')){return $rows;}$lock=fopen($path.'.lock','c+b');if(!$lock){return $rows;}
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB)){return $rows;}CalibrationArchive::activate($path);
            if (!is_file($path.'.bars')) { return $rows; }
            $bars=json_decode((string)file_get_contents($path.'.bars'),true);
            if (!is_array($bars) || !self::sameTail($bars,$rows)) { return $rows; }
            return array_slice($bars,-5*$steps);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }

    private static function sameTail(array $bars,array $rows):bool
    {
        return count($bars)>count($rows) && array_slice($bars,-count($rows))===$rows && Calibration::contiguous($bars);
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
        // Yield before either financial lock. A paused generator keeps its validation state.
        $budget=Resources::budget($this->directory);
        if ($budget===0) { return; }
        $lock=$this->directory.'/client.sqlite.financial.lock';
        if (is_link($lock) || !($h=fopen($lock,'c+b'))) { return; }
        try {
            if (!flock($h,LOCK_SH|LOCK_NB)) { return; }
            $path=$this->directory.'/weekly-review.lock';
            if (is_link($path) || !($guard=fopen($path,'c+b')) || !flock($guard,LOCK_EX|LOCK_NB)) { return; }
            $start=self::cpu();
            $budgetFile=$this->directory.'/backup-budget.json';
            if (!$this->job && is_file($budgetFile)) {
                $until=json_decode((string)file_get_contents($budgetFile),true)['until']??0;
                if ($until>microtime(true) && $until<microtime(true)+3600) { $this->next=$until;return; }
            }
            $complete=false;
            try {
                if (!$this->job) {
                    $file=CalibrationQueue::oldest($this->directory);
                    if ($file===null) { $this->idle=true;return; }
                    $this->idle=false;$this->file=$file;
                    $this->cost=0;
                    $input=json_decode((string)file_get_contents($this->file),true,512,JSON_THROW_ON_ERROR);
                    $path=substr($this->file,0,-4);
                    $side=$input['side'];
                    $steps=$input['steps'];
                    if (!isset($input['scope']) || $path!==$this->directory.'/backup-'.hash('sha256',$input['scope'].'|'.$side.'|'.$steps)
                        || !Calibration::contiguous($input['rows'])) { throw new \RuntimeException('Invalid local calibration job.'); }
                    $cached=self::cache($path,$side);
                    $incumbent=$cached['winner']??null;
                    unset($incumbent['reference']);
                    $this->validationEnd=end($input['rows'])[0];
                    $this->validation=new Calibration($incumbent);
                    $tape=ReplayTape::load($this->directory,$input['scope'],$input['rows'][0][0]);
                    $this->job=$this->validation->walk($input['rows'],$side,$steps,$tape);
                } else { $this->job->next(); }
                if (!$this->job->valid()) {
                    $result=$this->validation->result();
                    if ($result) {
                        $result+=['version'=>Calibration::VERSION,'at'=>time(),'epoch'=>bin2hex(random_bytes(12)),
                            'cpu'=>$this->cost+max(0,self::cpu()-$start)];
                        Paths::atomicStatusJson(substr($this->file,0,-4).'.winner',$result);
                    } else {
                        $end=$this->validationEnd;
                        Paths::atomicStatusJson(substr($this->file,0,-4).'.attempt',['end'=>$end,'until'=>time()+3600]);
                    }
                    $complete=true;
                }
            } catch (\Throwable) {
                // A corrupt or obsolete job must never displace a verified winner or starve other markets.
                $complete=true;
            } finally {
                if ($complete) {
                    if ($this->file!=='') { @unlink($this->file); }
                    $this->file='';$this->job=null;$this->validation=null;
                }
                $used=max(0.0001,self::cpu()-$start);
                $this->cost+=$used;
                $delay=$used*100/$budget;
                // Under sustained host contention, work below the configured ceiling.
                if (function_exists('sys_getloadavg') && is_readable('/proc/stat')) {
                    static $cores=null;
                    $cores??=max(1,preg_match_all('/^cpu[0-9]+ /m',(string)file_get_contents('/proc/stat')));
                    $load=sys_getloadavg()[0]??0;
                    $delay*=max(1,min(4,$load/$cores));
                }
                $this->next=microtime(true)+$delay;
                if ($complete) { Paths::atomicStatusJson($budgetFile,['until'=>$this->next]); }
            }
        } finally { if (is_resource($guard??null)) { fclose($guard); } fclose($h); }
    }
}
