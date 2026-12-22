<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;

/** Reusable, nonblocking optional-worker supervisor with a shared memory reservation. */
final class BackgroundTask
{
    private mixed $process=null;
    private mixed $output=null;
    private ?string $reservation=null;
    private float $deadline=0;
    public function running():bool {return is_resource($this->process);}
    public function start(string $dir,string $role,array $arguments,int $timeout=45):bool
    {
        if($this->running()){return false;}
        $this->reservation=WorkerBudget::reserve($dir,$role,$timeout+60);if($this->reservation===null){return false;}
        try {
            $this->output=tmpfile();if(!$this->output){throw new \RuntimeException('Cannot allocate worker output.');}
            $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
            $this->process=proc_open([PHP_BINARY,'-d','display_errors=0','-d','memory_limit='.WorkerBudget::limit($role),...$arguments],
                [['file',$null,'r'],$this->output,['file',$null,'a']],$pipes,null,null,['bypass_shell'=>true]);
            if(!is_resource($this->process)){throw new \RuntimeException('Cannot launch background task.');}
            WorkerBudget::attach($this->reservation,proc_get_status($this->process)['pid']);$this->deadline=hrtime(true)/1e9+$timeout;return true;
        } catch(\Throwable $e){$this->close();throw $e;}
    }
    public function poll():?array
    {
        if(!$this->running()){return null;}
        $s=proc_get_status($this->process);
        if($s['running']) {
            if(hrtime(true)/1e9<$this->deadline){return null;}
            $this->close();return ['status'=>'failed','reason'=>'timeout'];
        }
        proc_close($this->process);$this->process=null;rewind($this->output);$json=stream_get_contents($this->output,65537);
        $result=is_string($json)&&strlen($json)<=65536?json_decode($json,true):null;$this->close();
        return $s['exitcode']===0 && is_array($result)?$result:['status'=>'failed','reason'=>'worker_failed'];
    }
    public function close():void
    {
        if($this->running()){if(proc_get_status($this->process)['running']){@proc_terminate($this->process,9);}proc_close($this->process);}
        if(is_resource($this->output)){fclose($this->output);}
        $this->process=$this->output=null;WorkerBudget::release($this->reservation);$this->reservation=null;
    }
    public function __destruct(){$this->close();}
}
