<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** A single expendable process. Parent EOF stops it even after an unclean shutdown. */
final class CalibrationWorker
{
    private mixed $process=null;
    private mixed $pipe=null;
    private float $poll=0;
    public function __construct(private readonly string $directory) {}

    public function tick():void
    {
        if (microtime(true)<$this->poll) { return; }
        $this->poll=microtime(true)+5;
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { return; }
            $this->close();
        }
        if (!\Trademinator\Client\M6\Resources::allow($this->directory,'calibration') || !glob($this->directory.'/backup-*.job')) { return; }
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        $this->process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/calibrate.php',$this->directory],
            [0=>['pipe','r'],1=>['file',$null,'a'],2=>['file',$null,'a']],$pipes);
        if (!is_resource($this->process)) { throw new \RuntimeException('Calibration process unavailable'); }
        $this->pipe=$pipes[0];
    }
    public function close():void
    {
        if (is_resource($this->pipe)) { fclose($this->pipe); }
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { proc_terminate($this->process); }
            proc_close($this->process);
        }
        $this->process=$this->pipe=null;
    }
}
