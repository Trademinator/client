<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use Trademinator\Client\M1\BackgroundTask;
final class ValuationPump
{
    private BackgroundTask $task;
    private ?ValuationInbox $inbox=null;
    private float $next=0;
    public function __construct(private readonly string $dir){$this->task=new BackgroundTask();}
    public function enqueue(array $ops):void {($this->inbox??=new ValuationInbox($this->dir))->push($ops);}
    public function poll():void
    {
        $this->task->poll();$now=hrtime(true)/1e9;
        if($this->task->running() || $now<$this->next){return;}$this->next=$now+30;
        if(!is_file($this->dir.'/valuation-inbox.sqlite') || !Resources::allow($this->dir,'valuation')){return;}
        if(($this->inbox??=new ValuationInbox($this->dir))->pending()){$this->task->start($this->dir,'valuation',[dirname(__DIR__).'/tools/drain-valuations.php','--data-dir='.$this->dir]);}
    }
    public function close():void{$this->task->close();}
}
