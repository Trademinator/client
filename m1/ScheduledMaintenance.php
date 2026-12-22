<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use Closure;
use Throwable;
use Trademinator\Client\M6\Resources;

/** Small in-process sampler and supervisor; all SQLite maintenance runs in the child. */
final class ScheduledMaintenance
{
    private MaintenanceSchedule $schedule;
    private ?string $reservation=null;
    private mixed $process=null;
    private mixed $output=null;
    private float $started=0;
    private float $next=0;
    private float $retry=0;
    private ?string $revision=null;
    private Closure $log;
    public function __construct(private readonly string $dir,callable $log)
    {
        $this->log=Closure::fromCallable($log);
        $this->schedule=new MaintenanceSchedule(time());
        try {
            $saved=[];$path=$dir.'/maintenance-schedule.json';
            if (is_file($path) && !is_link($path)) {
                $raw=file_get_contents($path,false,null,0,262145);
                if (is_string($raw) && strlen($raw)<=262144) { $saved=json_decode($raw,true,32)??[]; }
            }
            $this->schedule=new MaintenanceSchedule(time(),is_array($saved)?$saved:[]);
            $this->save();
        } catch(Throwable $e) {
            $this->retry=hrtime(true)/1e9+900;
            try { ($this->log)('warning','scheduled_maintenance_unavailable',['error'=>$e->getMessage()],'Maintenance state is unavailable; trading continues.'); } catch(Throwable) {}
        }
    }
    private function save():void { if (is_link($this->dir.'/maintenance-schedule.json')) { throw new \RuntimeException('Unsafe maintenance state path.'); } Paths::atomicStatusJson($this->dir.'/maintenance-schedule.json',$this->schedule->state); }
    public function status():array { return $this->schedule->status()+['running'=>is_resource($this->process)]; }
    public function poll(Database $db,float $tickMs):void
    {
        $mono=hrtime(true)/1e9;
        try {
            if (is_resource($this->process)) {
                $status=proc_get_status($this->process);
                if ($status['running']) {
                    if ($mono-$this->started>1800) { throw new \RuntimeException('Maintenance worker exceeded 30 minutes.'); }
                    return; // Do not train on the maintenance worker's own activity.
                }
                proc_close($this->process);$this->process=null;WorkerBudget::release($this->reservation);$this->reservation=null;
                rewind($this->output);$raw=stream_get_contents($this->output,65537);fclose($this->output);$this->output=null;
                $result=is_string($raw) && strlen($raw)<=65536?json_decode($raw,true):null;
                if ($status['exitcode']!==0 || !is_array($result)) { throw new \RuntimeException('Maintenance worker failed.'); }
                if (($result['status']??null)==='complete') { $this->schedule->completed(time());$this->save(); }
                $this->retry=$mono+900;
                ($this->log)('info','scheduled_maintenance_'.$result['status'],$result+$this->status(),'Scheduled storage maintenance finished its bounded pass.');
                $this->next=$mono+60;return;
            }
            if ($mono<$this->next) { return; }$this->next=$mono+60;
            $resource=Resources::status();$at=time();
            $revision=$db->pdo()->query('PRAGMA data_version')->fetchColumn().':'.$db->pdo()->query('SELECT total_changes()')->fetchColumn();
            $writes=$this->revision!==null && $revision!==$this->revision;$this->revision=$revision;
            if ($at-($resource['at']??0)<=35 && $at>=($resource['at']??0)) {
                $this->schedule->sample($at,$resource['cpu']??null,max($tickMs,$resource['lag_ms']??0),$writes);
            }
            $this->save();
            if ($at<$this->schedule->state['due'] || $mono<$this->retry || !Resources::allow($this->dir,'maintenance')
                || $at<($resource['at']??0) || ($resource['level']??null)!=='normal' || !isset($resource['cpu']) || $at-($resource['at']??0)>35) { return; }
            $this->launch($mono);
        } catch(Throwable $e) {
            $this->close();$this->retry=$mono+900;
            try { ($this->log)('warning','scheduled_maintenance_retry',['error'=>$e->getMessage()],'Storage maintenance will retry in 15 minutes.'); } catch(Throwable) {}
        }
    }
    private function launch(float $now):void
    {
        $this->reservation=WorkerBudget::reserve($this->dir,'maintenance',1860);if($this->reservation===null){return;}
        $this->output=tmpfile();if (!is_resource($this->output)) { throw new \RuntimeException('Cannot create worker output.'); }
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        $this->process=proc_open([PHP_BINARY,'-d','display_errors=0','-d','memory_limit='.WorkerBudget::limit('maintenance'),
            dirname(__DIR__).'/tools/scheduled-maintenance.php','--data-dir='.$this->dir],
            [['file',$null,'r'],$this->output,['file',$null,'a']],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($this->process)) { throw new \RuntimeException('Cannot launch maintenance worker.'); }
        WorkerBudget::attach($this->reservation,proc_get_status($this->process)['pid']);$this->started=$now;
        ($this->log)('info','scheduled_maintenance_started',$this->status(),'Starting scheduled storage maintenance in a background worker.');
    }
    public function close():void
    {
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { @proc_terminate($this->process,9); }
            proc_close($this->process);
        }
        WorkerBudget::release($this->reservation);$this->reservation=null;
        if (is_resource($this->output)) { fclose($this->output); }
        $this->process=$this->output=null;
    }
    public function __destruct() { $this->close(); }
}
