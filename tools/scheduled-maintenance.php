<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
try {
    if ($argc!==2 || !str_starts_with($argv[1],'--data-dir=')) { throw new RuntimeException('Client maintenance worker requires --data-dir.'); }
    if (function_exists('proc_nice')) { @proc_nice(10); }
    echo json_encode(\Trademinator\Client\M1\MaintenanceWorker::run(substr($argv[1],11)),JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1); }
