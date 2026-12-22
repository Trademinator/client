<?php

declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Paths,Backup};
use Trademinator\Client\M3\FinancialCorrection;
try {
    $options=getopt('',['data-dir:','plan:','apply:','output:']);
    if(!isset($options['data-dir'])){throw new RuntimeException('Usage: php tools/financial-corrections.php --data-dir=DIR [--plan=review.json --apply=yes] [--output=report.json]. Stop the client first.');}
    $paths=new Paths($options['data-dir']);$paths->ensure();$lock=$paths->acquireLock();
    if(!is_file($paths->dataDir.'/client.sqlite')){throw new RuntimeException('Existing client database required.');}
    $db=new Database($paths->dataDir.'/client.sqlite');$correction=new FinancialCorrection($db,$paths->dataDir);
    if(isset($options['plan'])){
        $plan=json_decode(file_get_contents($options['plan']),true,512,JSON_THROW_ON_ERROR);
        $prepared=$correction->prepare($plan);$report=$prepared['report'];unset($prepared);
        if(($options['apply']??null)==='yes'){
            $backup=(new Backup($db,$paths->dataDir))->create('manual');
            $report=$correction->apply($plan)+['backup'=>$backup];
        }
    }else{
        if(isset($options['apply'])){throw new RuntimeException('Applying requires a reviewed plan.');}
        $report=$correction->audit();
    }
    if(isset($options['output'])){Paths::atomicJson($options['output'],$report);}
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
