<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
try {
    if($argc!==2 || !str_starts_with($argv[1],'--data-dir=')){throw new RuntimeException('Existing data directory required.');}
    $dir=substr($argv[1],11);\Trademinator\Client\M1\Diagnostics::start($dir,'backup');if(function_exists('proc_nice')){@proc_nice(10);}
    // Read-only opening avoids migrations, reporting-index writes and financial preparation.
    $db=new \Trademinator\Client\M1\Database($dir.'/client.sqlite',true);
    $db->pdo()->exec('PRAGMA query_only=OFF'); // OS-level READONLY still protects the source; VACUUM INTO may write its destination.
    $result=(new \Trademinator\Client\M1\Backup($db,$dir))->tick(snapshotCounts:true);
    echo json_encode(['status'=>'complete','backups'=>array_map(static fn($b)=>['id'=>$b['id']],$result)],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){\Trademinator\Client\M1\Diagnostics::failure($e);fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
