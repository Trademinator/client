<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;

/** One append handle; exact byte rotation, periodic external-rotation detection. */
final class LogWriter
{
    private mixed $handle=null;
    private int $bytes=0;
    private string $day='';
    private float $checkAt=0;
    public function __construct(private readonly string $path) {}
    private function open():void
    {
        if (is_link($this->path)) { throw new \RuntimeException('Unsafe log path.'); }
        $this->handle=fopen($this->path,'ab');
        if (!$this->handle) { throw new \RuntimeException('Cannot open daemon log.'); }
        chmod($this->path,0600);$stat=fstat($this->handle);$this->bytes=$stat['size'];$this->day=gmdate('Y-m-d',$stat['mtime']);
    }
    public function append(string $line,int $limit,bool $daily,callable $rotate):void
    {
        $now=hrtime(true)/1e9;
        if (!is_resource($this->handle)) { $this->open();$this->checkAt=$now+1; }
        elseif ($now>=$this->checkAt) {
            $this->checkAt=$now+1;clearstatcache(true,$this->path);
            if (is_link($this->path)) { throw new \RuntimeException('Unsafe log path.'); }
            $stat=@stat($this->path);$open=fstat($this->handle);
            if (!$stat || $stat['ino']!==$open['ino'] || $stat['dev']!==$open['dev']) { $this->close();$this->open(); }
            else { $this->bytes=$stat['size']; }
        }
        if ($this->bytes>0 && ($this->bytes+strlen($line)>$limit || $daily && $this->day!==gmdate('Y-m-d'))) {
            $this->close();$rotate();$this->open();
        }
        if (!flock($this->handle,LOCK_EX)) { throw new \RuntimeException('Cannot lock daemon log.'); }
        try {
            if (fwrite($this->handle,$line)!==strlen($line) || !fflush($this->handle)) { throw new \RuntimeException('Cannot append daemon log.'); }
            $this->bytes+=strlen($line);$this->day=gmdate('Y-m-d');
        } finally { flock($this->handle,LOCK_UN); }
    }
    public function close():void { if(is_resource($this->handle)){fclose($this->handle);} $this->handle=null; }
    public function __destruct(){ $this->close(); }
}
