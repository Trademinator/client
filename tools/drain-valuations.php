<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';require dirname(__DIR__).'/m1/bootstrap.php';
try{
    if($argc!==2 || !str_starts_with($argv[1],'--data-dir=')){throw new RuntimeException('Data directory required.');}
    $dir=substr($argv[1],11);\Trademinator\Client\M1\Diagnostics::start($dir,'valuation');if(function_exists('proc_nice')){@proc_nice(8);}
    if(is_link($dir.'/valuation-drain.lock')){throw new RuntimeException('Unsafe valuation lease.');}
    $lock=fopen($dir.'/valuation-drain.lock','c');if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){echo '{"status":"busy"}';exit(0);}
    $inbox=new \Trademinator\Client\M6\ValuationInbox($dir);$until=hrtime(true)/1e9+25;$total=0;
    do{if(!\Trademinator\Client\M6\Resources::allow($dir,'valuation')){break;}$n=$inbox->drain();$total+=$n;}while($n>0 && hrtime(true)/1e9<$until);
    if(\Trademinator\Client\M6\Resources::allow($dir,'maintenance')){\Trademinator\Client\M6\Performance::compact($dir,(int)(microtime(true)*1000));}
    $stamp=$dir.'/valuation-archive-maintenance.json';
    if(is_link($stamp)){throw new RuntimeException('Unsafe valuation maintenance marker.');}
    $last=is_file($stamp)?json_decode(file_get_contents($stamp),true):null;
    if(time()-(int)($last['at']??0)>=3600 && \Trademinator\Client\M6\Resources::allow($dir,'maintenance')) {
        \Trademinator\Client\M6\QueueArchive::maintain($dir);
        \Trademinator\Client\M3\ReviewArchive::maintain($dir);
        \Trademinator\Client\M1\Paths::atomicStatusJson($stamp,['at'=>time()],false);
    }
    flock($lock,LOCK_UN);fclose($lock);echo json_encode(['status'=>'complete','processed'=>$total],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){\Trademinator\Client\M1\Diagnostics::failure($e);fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
