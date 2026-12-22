<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
try{
    $raw=stream_get_contents(STDIN,32769);$request=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(strlen($raw)>32768 || !is_array($request) || !is_int($request['cutoff']??null)){
        throw new RuntimeException('Invalid weekly audit request.');
    }
    echo json_encode(Trademinator\Client\M3\WeeklyWorker::run($request),JSON_THROW_ON_ERROR);
}catch(Throwable){exit(1);}
