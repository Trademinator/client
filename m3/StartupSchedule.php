<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use Trademinator\Client\M1\Paths;

/** Scheduling hints only. Never restore readiness, credentials or account data. */
final class StartupSchedule
{
    private array $durations=[], $offsets=[], $started=[], $attempts=[];
    private ?int $epoch=null;
    private ?string $file;

    public function __construct(array $ids,?string $dir,private int $gap)
    {
        $this->file=$dir===null?null:$dir.'/startup-durations.json';
        if ($this->file && is_file($this->file) && @filesize($this->file)<1048576) {
            $values=json_decode((string)@file_get_contents($this->file),true);
            foreach ($ids as $id) {
                $value=$values[hash('sha256',$id)]??null;
                if (is_int($value) && $value>0 && $value<=86400000) { $this->durations[$id]=$value; }
            }
        }
        // Unknown accounts start first. Ties retain the configured order.
        if ($gap>0) {
            usort($ids,fn($a,$b)=>($this->durations[$b]??PHP_INT_MAX)<=>($this->durations[$a]??PHP_INT_MAX));
        }
        foreach ($ids as $i=>$id) { $this->offsets[$id]=$i*$gap; }
    }

    public static function gap():int
    {
        $value=getenv('TRADEMINATOR_STARTUP_GAP_MS');
        if ($value===false || $value==='') { return 0; }
        if (!preg_match('/^[0-9]{1,5}$/D',$value) || (int)$value>60000) {
            throw new \InvalidArgumentException('Invalid TRADEMINATOR_STARTUP_GAP_MS (0–60000).');
        }
        return (int)$value;
    }

    public function begin(int $now):void { $this->epoch??=$now; }

    public function waiting(string $id,int $now):bool
    {
        return !isset($this->started[$id]) && $now<$this->epoch+$this->offsets[$id];
    }

    public function start(string $id,int $now):array
    {
        $this->started[$id]??=$now;
        if (($this->attempts[$id]??null)===0) { return []; }
        $this->attempts[$id]=($this->attempts[$id]??0)+1;
        return ['startup_gap_ms'=>$this->gap,'queue_ms'=>max(0,$this->started[$id]-$this->epoch),
            'startup_attempt'=>$this->attempts[$id]];
    }

    public function complete(string $id,int $now):array
    {
        if (empty($this->attempts[$id])) { return []; }
        $duration=max(1,$now-$this->started[$id]);
        $stats=['startup_gap_ms'=>$this->gap,'queue_ms'=>max(0,$this->started[$id]-$this->epoch),
            'startup_execution_ms'=>$duration,'startup_retries'=>$this->attempts[$id]-1];
        $this->attempts[$id]=0;
        if ($this->file && $duration<=86400000) {
            $this->durations[$id]=intdiv(($this->durations[$id]??$duration)+$duration,2);
            $hints=[];
            foreach ($this->durations as $account=>$ms) { $hints[hash('sha256',$account)]=$ms; }
            try { Paths::atomicStatusJson($this->file,$hints,false); }
            catch (\Throwable) { $stats['timing_write_failed']=true; }
        }
        return $stats;
    }
}
