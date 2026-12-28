<?php
declare(strict_types=1);

use Trademinator\Client\M1\Config;
use Trademinator\Client\M6\{ChartStore,OrderHistory,Performance,QueueArchive,Resources};

if (PHP_SAPI!=='cli') { exit(1); }
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

try {
    if (function_exists('proc_nice')) { @proc_nice(8); }
    $compact=fread(STDIN,1)==='1';
    $packet=json_decode(stream_get_contents(STDIN,1048577),true,64,JSON_THROW_ON_ERROR);
    $config=new Config($packet['settings']);
    $dir=$config->dataDir;
    $command=$packet['command'];
    ini_set('memory_limit',\Trademinator\Client\M1\WorkerBudget::limit($command==='chart.read'?'chart':($command==='valuations.record'?'valuation':'visual')));
    $args=$packet['args'];
    $owner=$packet['owner']===true;
    if ($command==='valuations.record') {
        Performance::observe($dir,$args);
        if (Resources::allow($dir,'maintenance')) {
            Performance::compact($dir,(int)$args['time']);
        }
        if ($compact && Resources::allow($dir,'maintenance')) {
            QueueArchive::maintain($dir);
            \Trademinator\Client\M3\ReviewArchive::maintain($dir);
        }
        exit(0);
    }
    if ($command==='chart.read') {
        $data=ChartStore::read($config,$args,$owner);
    } else {
        $file=$dir.'/client.sqlite';
        if (!is_file($file)) { throw new RuntimeException('history_unavailable'); }
        foreach (['','-wal','-shm','-journal'] as $suffix) {
            if (is_link($file.$suffix)) { throw new RuntimeException('history_unavailable'); }
        }
        $db=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=100; PRAGMA query_only=ON; PRAGMA trusted_schema=OFF');
        $data=match($command) {
            'wallets.activity'=>OrderHistory::walletActivity($db,$dir,$args),
            'orders.scopes'=>['runs'=>OrderHistory::runs($dir)],
            'orders.estimate'=>\Trademinator\Client\M6\ChartProfit::estimate($db,$dir,$args),
            'orders.history'=>OrderHistory::page($db,$dir,$args,$owner),
            'sales.read'=>OrderHistory::recentSales($db,$dir,$args,$owner),
            'performance.read'=>Performance::report($db,$dir,$args,$owner),
            default=>throw new RuntimeException('invalid_arguments')
        };
    }
    if ($command==='sales.read' && !empty($data['sales'])) {
        require_once __DIR__.'/SaleDisplay.php';
        $data=\Trademinator\Client\M6\SaleDisplay::enrich($data,$dir,$args['symbol']);
    }
    $encoded=json_encode(['data'=>$data],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if (strlen($encoded)>500000) { throw new RuntimeException('visual_unavailable'); }
    fwrite(STDOUT,$encoded);
} catch (Throwable $e) {
    $message=$e->getMessage();
    fwrite(STDOUT,json_encode(['error'=>in_array($message,
        ['invalid_arguments','history_unavailable','chart_unavailable','visual_busy'],true)?$message:'visual_unavailable']));
}
