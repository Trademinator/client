<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** A single expendable process. Parent EOF stops it even after an unclean shutdown. */
final class CalibrationWorker
{
    private mixed $process=null;
    private ?string $reservation=null;
    private mixed $pipe=null;
    private float $poll=0;
    private float $sweep=0;
    private string $token='';
    public function __construct(private readonly string $directory) {}

    public function tick():void
    {
        if (microtime(true)<$this->poll) { return; }
        $this->poll=microtime(true)+5;
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { \Trademinator\Client\M1\WorkerBudget::renew($this->reservation);return; }
            $this->close();
        }
        if (!\Trademinator\Client\M6\Resources::allow($this->directory,'calibration')) { return; }
        $token=CalibrationQueue::token($this->directory);
        if($token===$this->token && microtime(true)<$this->sweep){return;}
        $this->token=$token;$this->sweep=microtime(true)+60;
        if(CalibrationQueue::oldest($this->directory)===null){return;}
        $this->reservation=\Trademinator\Client\M1\WorkerBudget::reserve($this->directory,'calibration');if($this->reservation===null){return;}
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        try {
        $this->process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/calibrate.php',$this->directory],
            [0=>['pipe','r'],1=>['file',$null,'a'],2=>['file',$null,'a']],$pipes);
        if (!is_resource($this->process)) { \Trademinator\Client\M1\WorkerBudget::release($this->reservation);$this->reservation=null;throw new \RuntimeException('Calibration process unavailable'); }
        \Trademinator\Client\M1\WorkerBudget::attach($this->reservation,proc_get_status($this->process)['pid']);
        $this->pipe=$pipes[0];
        } catch(\Throwable $error){$this->close();throw $error;}
    }
    public function close():void
    {
        if (is_resource($this->pipe)) { fclose($this->pipe); }
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { proc_terminate($this->process); }
            proc_close($this->process);
        }
        $this->process=$this->pipe=null;\Trademinator\Client\M1\WorkerBudget::release($this->reservation);$this->reservation=null;
    }
}
