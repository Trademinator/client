<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{SqliteMaintenance,Database,CheckpointArchive};
try {
    $options=getopt('',['database:','max-load:','optimize','idle-truncate','repack-checkpoints','paper-run:']);
    if (!isset($options['database']) || !is_string($options['database'])) {
        throw new RuntimeException('Usage: php tools/sqlite-maintenance.php --database=/absolute/store.sqlite [--max-load=4] [--optimize] [--idle-truncate] [--repack-checkpoints]');
    }
    $maximum=$options['max-load']??'4';
    if (!is_numeric($maximum) || (float)$maximum<=0) { throw new RuntimeException('max-load must be positive.'); }
    if (function_exists('sys_getloadavg') && ($load=sys_getloadavg()) && $load[0]>(float)$maximum) {
        echo json_encode(['status'=>'skipped','reason'=>'system_load','load'=>$load[0]],JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    if (function_exists('proc_nice')) { @proc_nice(10); }
    $path=$options['database'];
    $result=SqliteMaintenance::work($path,isset($options['optimize']),isset($options['idle-truncate']));
    if ($result['status']==='ok' && isset($options['repack-checkpoints'])) {
        // A separate, bounded writer transaction. Only the M1 ledger accepts this option.
        $probe=new Database($path,true);unset($probe);
        $db=new Database($path);$db->pdo()->exec('PRAGMA busy_timeout=0');
        $result['checkpoints_repacked']=(new CheckpointArchive($db))->repack();
    }
    if ($result['status']==='ok' && isset($options['paper-run'])) {
        $paper=new PDO('sqlite:'.$path,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        $paper->exec('PRAGMA busy_timeout=0');
        $result['paper']=\Trademinator\Client\M4\Archive::statistics($paper,(string)$options['paper-run']);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1); }
