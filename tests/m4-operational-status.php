<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\Paths;

$checks = 0;
function verifyOperational(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
    echo 'PASS '.$message.PHP_EOL;
}

$dir = sys_get_temp_dir().'/m4-ops-status-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
    $file = $dir.'/status.json';
    $initial = ['state'=>'running', 'events'=>[['sequence'=>1,'record'=>['event'=>'paper_market_event']]]];
    Paths::atomicStatusJson($file, $initial);
    verifyOperational(json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR) === $initial,
        'Operational status publishes complete JSON through atomic rename');
    Paths::atomicStatusJson($file, ['state'=>'stopped', 'stop_reason'=>'supervisor_heartbeat_expired']);
    $status = json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    verifyOperational(($status['stop_reason']??null)==='supervisor_heartbeat_expired',
        'Latest terminal worker status remains observable');
    if (PHP_OS_FAMILY !== 'Windows') {
        verifyOperational((fileperms($file) & 0777) === 0600,
            'Status file remains private (0600)');
    }
    $temps = glob($file.'.tmp-*') ?: [];
    verifyOperational($temps === [], 'Atomic operational status leaves no temporary files');

    // Ensure durable public API has not acquired an unsafe opt-out parameter.
    verifyOperational((new ReflectionMethod(Paths::class,'atomicWrite'))->getNumberOfParameters() === 2,
        'Durable atomicWrite cannot be silently downgraded by a caller');
    $configPath = $dir.'/config.json';
    Paths::atomicJson($configPath, ['important'=>'persisted']);
    verifyOperational(json_decode(file_get_contents($configPath),true,32,JSON_THROW_ON_ERROR)['important']==='persisted',
        'Durable configuration publication remains available and unchanged');

    // A symlink must never be replaced even for operational files.
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $target=$dir.'/protected';file_put_contents($target,'guard');
        $link=$dir.'/unsafe.json';symlink($target,$link);
        $refused = false;
        try { Paths::atomicStatusJson($link,['state'=>'running']); }
        catch (RuntimeException $error) { $refused = str_contains($error->getMessage(),'symbolic link'); }
        verifyOperational($refused && file_get_contents($target)==='guard',
            'Operational status refuses symlink destinations');
    }
    // Simulate repeated publication and observation using a separate process.
    $writer = $dir.'/writer.php';
    file_put_contents($writer, <<<'WRITER'
<?php
require $argv[2].'/m1/bootstrap.php';
for ($i=0; $i<250; $i++) {
    \Trademinator\Client\M1\Paths::atomicStatusJson($argv[1], [
        'sequence'=>$i, 'payload'=>str_repeat((string)($i%10), 16384),
    ]);
}
WRITER);
    $proc=proc_open([PHP_BINARY, $writer, $file, dirname(__DIR__)],[
        0=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','r'],
        1=>['pipe','w'],2=>['pipe','w'],
    ],$pipes);
    if (!is_resource($proc)) { throw new RuntimeException('Cannot launch fixture status publisher'); }
    $reads=0;$consistent=true;$deadline=microtime(true)+10;
    do {
        $raw=@file_get_contents($file);
        if ($raw !== false) {
            $reads++;
            $row=json_decode($raw,true);
            if (!is_array($row)) { $consistent=false; break; }
            if (isset($row['sequence']) && $row['payload']!==str_repeat((string)($row['sequence']%10),16384)) {
                $consistent=false;break;
            }
        }
        $running=proc_get_status($proc)['running'];
    } while ($running && microtime(true)<$deadline);
    $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($proc);
    // proc_get_status can consume exit code, so validate final publication too.
    $final=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    verifyOperational($consistent && $reads>5 && ($final['sequence']??null)===249 && $stderr==='',
        'Concurrent readers never observe a partial status snapshot'.($consistent?'':' (torn read)')
        .' (reads='.$reads.', final='.($final['sequence']??'none').', exit='.$exit.') '.trim($stderr));
    verifyOperational($exit===0 || $exit===-1,'Fixture publisher exits without a detected error');
    echo json_encode(['suite'=>'m4-operational-status','checks'=>$checks,'status'=>'passed',
        'network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    foreach (glob($dir.'/*') ?: [] as $child) { @unlink($child); }
    @rmdir($dir);
}
