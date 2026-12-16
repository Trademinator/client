<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Backup;
use Trademinator\Client\M6\LogArchive;

$checks = 0;
function logCheck(bool $ok, string $name): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$name); }
    ++$checks;
    echo 'PASS '.$name.PHP_EOL;
}

function logLine(string $level): string { return json_encode(['level'=>$level, 'message'=>'test'])."\n"; }

$root = sys_get_temp_dir().'/tm-archive-'.bin2hex(random_bytes(10));
$path = $root.'/client.jsonl';
$dir = $root.'/archive';
Backup::ensureDirectory($root);
$archive = new LogArchive($root);
try {
    $original = implode('', array_map('logLine', array_keys(LogArchive::DAYS))).logLine('info');
    file_put_contents($path, $original);
    $archive->rotate($path);
    $pending = glob($dir.'/*.pending');
    logCheck(!is_file($path) && count($pending) === 1 && file_get_contents($pending[0]) === $original, 'rotation only queues the original');
    file_put_contents($path, 'next active log');
    // Simulate a restart with an unfinished rotation. The new instance must process it without another rotate().
    $archive = new LogArchive($root);
    $deadline = microtime(true) + 10;
    do {
        $archive->poll();
        usleep(20000);
        clearstatcache();
    } while (is_file($pending[0]) && microtime(true) < $deadline);
    logCheck(!is_file($pending[0]) && count(glob($dir.'/*.jsonl*')) === 7, 'background worker recovers pending rotation and groups all levels');
    $archive->poll();
    logCheck(file_get_contents($path) === 'next active log', 'active log unchanged');
    $info = glob($dir.'/*.info.jsonl*')[0];
    if (str_ends_with($info, '.xz')) {
        $job = proc_open(['xz','-dc',$info], [1=>['pipe','w']], $pipes);
        $contents = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        logCheck(proc_close($job) === 0 && $contents === str_repeat(logLine('info'), 2), 'LZMA2 round trip preserves lines');
    } else {
        logCheck(file_get_contents($info) === str_repeat(logLine('info'), 2), 'uncompressed fallback preserves lines');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        logCheck((fileperms($info) & 0777) === 0600 && (fileperms($dir) & 0777) === 0700, 'private archives');
    }
    $old = time() - 3 * 86400;
    $stem = $dir.'/tm-'.$old.'-1234567890abcdef';
    file_put_contents($stem.'.pending', logLine('debug').logLine('warning').logLine('notice'));
    file_put_contents($stem.'.warning.part', 'incomplete');
    file_put_contents($dir.'/unrelated.info.jsonl', 'untouched');
    $priorPath = getenv('PATH');
    putenv('PATH='.$root);
    try {
        $short = new LogArchive($root, ['retention_days'=>['notice'=>1]]);
        logCheck($short->work() === 0, 'missing xz uses JSONL and cleans interrupted staging');
    } finally { putenv('PATH='.$priorPath); }
    logCheck(!glob($stem.'.debug.*') && !glob($stem.'.notice.*') && file_get_contents($stem.'.warning.jsonl') === logLine('warning'),
        'per-level defaults and overrides expire independently');
    $earlier = $dir.'/tm-'.(time() - 3600).'-0123456789abcdef.debug.jsonl';
    file_put_contents($earlier, logLine('debug'));
    $link = $dir.'/tm-'.$old.'-0123456789abcdef.info.jsonl';
    if (PHP_OS_FAMILY !== 'Windows') { symlink($path, $link); }
    $size = strlen('next active log');
    foreach (glob($dir.'/tm-*.jsonl*') as $file) { if (!is_link($file)) { $size += filesize($file); } }
    (new LogArchive($root, ['max_bytes'=>$size-1]))->work();
    logCheck(!is_file($earlier) && count(glob($dir.'/*.debug.jsonl*')) === 1 && is_file($info) && is_file($stem.'.warning.jsonl'),
        'cap counts active bytes and removes the oldest low priority log first');
    (new LogArchive($root, ['max_bytes'=>1]))->work();
    logCheck(!glob($dir.'/*.critical.jsonl*') && is_file($path) && is_file($dir.'/unrelated.info.jsonl'), 'cap never removes active or unrelated files');
    if (PHP_OS_FAMILY !== 'Windows') {
        logCheck(is_link($link) && file_get_contents($path) === 'next active log', 'symlink untouched');
        unlink($path);
        symlink($info, $path);
        $refused = false;
        try { $archive->rotate($path); } catch (RuntimeException) { $refused = true; }
        logCheck($refused, 'unsafe active path rejected');
    }
    echo "$checks log archive checks passed".PHP_EOL;
} finally {
    $archive->close();
    Backup::removeTree($root);
}
