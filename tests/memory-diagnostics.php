<?php
declare(strict_types=1);

use Trademinator\Client\M1\{Diagnostics, EventRecord};

require dirname(__DIR__).'/m1/bootstrap.php';

if (str_starts_with($argv[1] ?? '', '--child=')) {
    $mode = substr($argv[1], 8);
    if ($mode === 'memory') { echo ini_get('memory_limit'); exit(0); }
    Diagnostics::start($argv[2], 'paper_discovery');
    EventRecord::hideSecret('CANARY_KNOWN_SECRET');
    EventRecord::create('error', 'paper_discovery_failed', [
        'exit_code'=>255, 'exchange'=>'ndax', 'stage'=>'parse_response',
        'api_key'=>'CANARY_KEY', 'account_id'=>'CANARY_ACCOUNT',
        'response'=>'CANARY_RESPONSE', 'message'=>'CANARY_MESSAGE',
    ], 'CANARY_RUN_ID', 'CANARY_RAW_MESSAGE');
    if ($mode === 'oom') {
        ini_set('memory_limit', '16M');
        $chunks = [];
        while (true) { $chunks[] = str_repeat('X', 1048576); }
    }
    if ($mode === 'exception') { Diagnostics::failure(new RuntimeException('CANARY_EXCEPTION_BODY')); }
    if ($mode === 'fatal') { trigger_error('CANARY_FATAL_BODY', E_USER_ERROR); }
    if ($mode === 'bounded') {
        for ($i = 0; $i < 100; ++$i) {
            EventRecord::create('info', 'sample_event', [], '');
            Diagnostics::sample(true);
        }
    }
    exit(0);
}

$directory = sys_get_temp_dir().'/trademinator-diagnostics-test-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('FAIL '.$name); }
    ++$checks; echo 'PASS '.$name.PHP_EOL;
};
$run = static function (string $mode, string $dir, string $limit = '128M', string $override = ''): array {
    $environment = getenv();
    $environment['TRADEMINATOR_MEMORY_LIMIT'] = $override;
    $process = proc_open([PHP_BINARY, '-n', '-d', 'memory_limit='.$limit, __FILE__, '--child='.$mode, $dir],
        [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, null, $environment);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture.'); }
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $out, $err];
};
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) as $name) { if ($name !== '.' && $name !== '..') { $remove($path.'/'.$name); } }
        rmdir($path);
    } else { unlink($path); }
};
try {
    $check($run('memory', $directory)[1] === '512M', '128M defaults to 512M');
    $check($run('memory', $directory, '1G')[1] === '512M', 'role default bounds an inherited large limit');
    $check($run('memory', $directory, '-1')[1] === '512M', 'role default bounds an inherited unlimited limit');
    $check($run('memory', $directory, '128M', '64M')[1] === '64M', 'explicit environment override supported');
    $check($run('memory', $directory, '128M', 'invalid')[0] !== 0, 'invalid override rejected');
    $check($run('memory', $directory, (string)ini_get('memory_limit'))[1] === ini_get('memory_limit'), 'worker inherits parent budget');
    $check($run('bounded', $directory)[0] === 0, 'recording does not interrupt worker');
    $report = Diagnostics::report($directory);
    $record = $report['records'][0];
    $check(count($record['samples']) === 60 && count($record['events']) === 48, 'memory and event history bounded');
    $check($record['state'] === 'stopped', 'clean shutdown recorded');
    $check(count($record['errors']) === 1 && $record['errors'][0]['counters']['exit_code'] === 255,
        'errors survive routine event churn');
    $check($record['errors'][0]['labels']['exchange'] === 'ndax', 'exchange context retained');
    $check(!str_contains(json_encode($report), 'CANARY_'), 'credentials payloads messages account and run IDs excluded');
    if (PHP_OS_FAMILY !== 'Windows') {
        $file = glob($directory.'/diagnostics/process-*.json')[0];
        $check((fileperms($file) & 0777) === 0600 && (fileperms(dirname($file)) & 0777) === 0700, 'private evidence permissions');
    }
    [$exit] = $run('oom', $directory.'/oom');
    $oom = Diagnostics::report($directory.'/oom')['records'][0] ?? [];
    $check($exit !== 0 && ($oom['failure']['kind'] ?? '') === 'memory_exhausted', 'real child memory exhaustion captured');
    $check($oom['failure']['limit_bytes'] === 16*1024*1024 && $oom['failure']['allocation_bytes'] > 0,
        'OOM limit and attempted allocation retained');
    $check($oom['failure']['file'] === 'tests/memory-diagnostics.php' && $oom['failure']['line'] > 0, 'relative failure location retained');
    $run('exception', $directory.'/exception');
    $exception = Diagnostics::report($directory.'/exception')['records'][0];
    $check($exception['state'] === 'failed' && $exception['failure']['class'] === RuntimeException::class,
        'caught failure survives normal shutdown');
    $run('fatal', $directory.'/fatal');
    $fatal = Diagnostics::report($directory.'/fatal');
    $check($fatal['records'][0]['failure']['kind'] === 'fatal' && !str_contains(json_encode($fatal), 'CANARY_'),
        'generic fatal captured without raw message');
    $check(!str_contains(json_encode($oom), dirname(__DIR__)), 'local absolute source paths excluded');
    for ($i = 0; $i < 18; ++$i) { $run('normal', $directory.'/retention'); $run('exception', $directory.'/retention'); }
    $retained = Diagnostics::report($directory.'/retention')['records'];
    $check(count($retained) <= 32 && count(glob($directory.'/retention/diagnostics/failure-*.json')) === 16,
        'independent failure and process retention bounded');
    $failures = glob($directory.'/retention/diagnostics/failure-*.json');
    for ($i = 0; $i < 18; ++$i) { $run('normal', $directory.'/retention'); }
    $check(count(glob($directory.'/retention/diagnostics/process-*.json')) === 16
        && $failures === glob($directory.'/retention/diagnostics/failure-*.json'), 'normal churn preserves crash evidence');
    file_put_contents($directory.'/diagnostics/process-'.str_repeat('a',24).'.json', '{broken');
    file_put_contents($directory.'/diagnostics/process-'.str_repeat('b',24).'.json', str_repeat('x',131073));
    $check(Diagnostics::report($directory)['skipped_records'] === 2, 'malformed and oversized evidence skipped');
    file_put_contents($directory.'/config.json', json_encode(['data_dir'=>'relative-state', 'api_key'=>'CANARY_CONFIG']));
    $check(Diagnostics::dataDirectory($directory.'/config.json', null) === $directory.'/relative-state',
        'configured relative data directory resolved');
    $check(Diagnostics::dataDirectory($directory.'/config.json', 'other') === $directory.'/other',
        'data directory override resolved consistently');
    $check(Diagnostics::report($directory.'/missing')['records'] === [], 'missing evidence handled offline');
    file_put_contents($directory.'/blocked', 'not a directory');
    $check($run('normal', $directory.'/blocked')[0] === 0, 'unavailable evidence storage cannot crash worker');
    // Exercise the actual CLI without Composer, BCMath, SQLite, configuration validation or network access.
    $process = proc_open([PHP_BINARY,'-n',dirname(__DIR__).'/bin/client.php','diagnostics','--data-dir='.$directory],
        [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    fclose($pipes[0]); $json = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $check(proc_close($process) === 0 && is_array(json_decode($json,true)) && $err === '', 'actual diagnostics CLI works offline without trading extensions');
    echo $checks.' checks passed; no network requests or exchange orders.'.PHP_EOL;
} finally { $remove($directory); }
