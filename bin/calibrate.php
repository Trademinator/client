<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M5\Competition;

if ($argc!==2 || !is_dir($argv[1]) || !function_exists('getrusage')) { exit(1); }
$lock=$argv[1].'/backup-worker.lock';
if (is_link($lock) || !($owner=fopen($lock,'c+b')) || !flock($owner,LOCK_EX|LOCK_NB)) { exit(0); }
if (function_exists('proc_nice')) { proc_nice(10); }
stream_set_blocking(STDIN,false);
$worker=new Competition($argv[1]);
while (!feof(STDIN)) {
    fread(STDIN,1);
    if (feof(STDIN)) { break; }
    $worker->tick();
    if ($worker->idle()) { break; }
    usleep(25000);
}
