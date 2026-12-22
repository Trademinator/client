<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use Trademinator\Client\M6\Resources;

/** Periodic backup creation, including all verification, is isolated from the daemon. */
final class BackupCreator
{
    private BackgroundTask $task;
    private float $next=0;
    private \Closure $log;
    public function __construct(private readonly string $dir,callable $log){$this->task=new BackgroundTask();$this->log=\Closure::fromCallable($log);}
    public function poll():void
    {
        try {
            $result=$this->task->poll();
            if($result!==null){
                if(($result['status']??null)!=='complete'){($this->log)('warning','backup_creation_retry',$result,'Backup creation will retry.');}
                else{foreach($result['backups'] as $reason=>$snapshot){($this->log)('info','backup_created',['reason'=>$reason,'backup_id'=>$snapshot['id']],'Verified database backup created.');}}
            }
            $now=hrtime(true)/1e9;
            if($this->task->running() || $now<$this->next){return;}$this->next=$now+60;
            if(Resources::allow($this->dir,'maintenance')){$this->task->start($this->dir,'backup',[dirname(__DIR__).'/tools/create-backups.php','--data-dir='.$this->dir],21600);}
        }catch(\Throwable $e){$this->task->close();$this->next=hrtime(true)/1e9+60;try{($this->log)('warning','backup_creation_retry',['error'=>$e->getMessage()],'Backup creation will retry.');}catch(\Throwable){}}
    }
    public function close():void{$this->task->close();}
}
