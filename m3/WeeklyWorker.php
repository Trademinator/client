<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use React\EventLoop\Loop;
use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger,WorkerBudget};

/** Optional read-only audit process. IPC carries bounded control/results, never historical rows. */
final class WeeklyWorker
{
    private mixed $process=null;
    private array $pipes=[];
    private mixed $timer=null;
    private ?string $reservation=null;
    private string $output='';
    private bool $closed=false;
    private float $started;
    public function __construct(string $directory,array $request,private readonly \Closure $complete)
    {
        $this->started=microtime(true);
        try{
            $input=Numbers::json($request);
            if(strlen($input)>32768){throw new RuntimeException('Weekly audit control request is oversized.');}
            $this->reservation=WorkerBudget::reserve($directory,'audit');
            if($this->reservation===null){throw new RuntimeException('Weekly audit worker budget unavailable.');}
            $this->process=proc_open([PHP_BINARY,'-d','display_errors=0','-d','memory_limit='.WorkerBudget::limit('audit'),
                dirname(__DIR__).'/bin/weekly-audit.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','a']],$this->pipes);
            if(!is_resource($this->process)){throw new RuntimeException('Cannot start weekly audit.');}
            $status=proc_get_status($this->process);WorkerBudget::attach($this->reservation,$status['pid']);
            $written=0;while($written<strlen($input)){$n=fwrite($this->pipes[0],substr($input,$written));if(!$n){throw new RuntimeException('Cannot send weekly audit request.');}$written+=$n;}
            fclose($this->pipes[0]);unset($this->pipes[0]);stream_set_blocking($this->pipes[1],false);
            $this->timer=Loop::addPeriodicTimer(0.1,function()use($request):void{
                if($this->closed){return;}
                $part=stream_get_contents($this->pipes[1],65536);
                if($part!==false){$this->output.=$part;}
                $status=proc_get_status($this->process);
                if(strlen($this->output)>1048576 || microtime(true)-$this->started>1800){
                    $this->finish(['reconciled'=>false,'reason'=>'incomplete_review','cutoff_ms'=>$request['cutoff']]);return;
                }
                if($status['running']){WorkerBudget::renew($this->reservation);return;}
                // Drain bounded final output after child exit.
                $this->output.=(string)stream_get_contents($this->pipes[1],1048577-strlen($this->output));
                $result=json_decode($this->output,true);
                if($status['exitcode']!==0 || !is_array($result) || !is_bool($result['reconciled']??null)
                    || ($result['cutoff_ms']??null)!==$request['cutoff']){
                    $result=['reconciled'=>false,'reason'=>'incomplete_review','cutoff_ms'=>$request['cutoff']];
                }
                $this->finish($result);
            });
        }catch(\Throwable $e){$this->close();throw $e;}
    }
    private function finish(array $result):void{$this->close();($this->complete)($result);}
    public function close():void
    {
        if($this->closed){return;}$this->closed=true;
        if($this->timer!==null){Loop::cancelTimer($this->timer);$this->timer=null;}
        if(is_resource($this->process)){
            if(proc_get_status($this->process)['running']){proc_terminate($this->process,9);}
            foreach($this->pipes as $pipe){if(is_resource($pipe)){fclose($pipe);}}
            proc_close($this->process);$this->process=null;
        }
        WorkerBudget::release($this->reservation);$this->reservation=null;
    }
    public function __destruct(){$this->close();}

    public static function stamp(Database $db,string $account):string
    {
        $q=$db->pdo()->prepare('SELECT * FROM exchange_accounts WHERE id=?');$q->execute([$account]);$row=$q->fetch();
        if(!$row){throw new RuntimeException('Unknown weekly audit account.');}
        return hash('sha256',Numbers::json($row));
    }

    /** Pin the header and all rows in one read transaction, then release the live WAL. */
    public static function freeze(Database $db,string $account,string $expected):array
    {
        return $db->transaction(function()use($db,$account,$expected):array{
            $ledger=new Ledger($db);
            if(!hash_equals($expected,self::stamp($db,$account))){
                throw new RuntimeException('Weekly audit cutoff changed before capture.');
            }
            return $ledger->accountSnapshot($account,true);
        });
    }
    public static function run(array $request):array
    {
        $start=microtime(true);$reader=null;$cutoff=$request['cutoff'];
        try{
            $db=new Database($request['database'],true);
            $snapshot=self::freeze($db,$request['id'],$request['expected']);
            $context=$request['context'];
            $since=(new HardPoints($db,$request['directory']))->reviewFloor($request['id'],$snapshot,$context['since_ms'],$cutoff);
            unset($db); // No live read transaction during exchange I/O or replay.
            $context['cutoff_ms']=$cutoff;
            if(!in_array($request['exchange'],['kraken','cryptocom'],true) && empty($snapshot['movement_reviews'])){$context['since_ms']=$since;}
            $reader=new CcxtAccount($request['exchange'],$request['settings'],$request['account']);
            $reader->historyDirectory($request['directory'].'/reconciliation');
            $batch=\React\Async\await($reader->weeklyHistory($context));
            $result=(new WeeklyAudit($snapshot,$since,$cutoff))->compare($batch);
            if($result['reconciled']){$reader->acceptCapture(['complete'=>true]+$batch);}
            $result['history_requests']=$reader->snapshotProgress()['requests_started']??0;
        }catch(\Throwable $e){$result=['reconciled'=>false,'reason'=>'incomplete_review','error_type'=>$e::class,'cutoff_ms'=>$cutoff];}
        finally{$reader?->close();}
        $usage=function_exists('getrusage')?getrusage():[];
        $cpu=($usage['ru_utime.tv_sec']??0)+($usage['ru_stime.tv_sec']??0)
            +(($usage['ru_utime.tv_usec']??0)+($usage['ru_stime.tv_usec']??0))/1000000;
        $result['cpu_fraction']=min(1,$cpu/max(0.001,microtime(true)-$start));
        return $result;
    }
}
