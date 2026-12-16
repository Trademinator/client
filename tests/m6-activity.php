<?php

declare(strict_types=1);

require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Config, Daemon, EventRecord, Paths};
use Trademinator\Client\M6\Activity;

$count = 0;
function check(bool $ok, string $why): void
{
    global $count;
    if (!$ok) { throw new RuntimeException($why); }
    $count++;
}
function rejects(callable $callable): bool
{
    try { $callable(); } catch (InvalidArgumentException) { return true; }
    return false;
}
function removeTree(string $path): void
{
    if (is_link($path) || !is_dir($path)) { unlink($path); return; }
    foreach (scandir($path) ?: [] as $file) {
        if ($file !== '.' && $file !== '..') { removeTree($path.'/'.$file); }
    }
    rmdir($path);
}

$dir = sys_get_temp_dir().'/tm6-activity-'.bin2hex(random_bytes(8));
$paths = new Paths($dir);
$paths->ensure();
try {
    $activity = new Activity($dir.'/m6', ['log_keep' => 2]);
    check($activity->history() === [], 'History starts empty.');
    foreach (['debug', 'info', 'notice', 'success', 'warning', 'error', 'critical'] as $severity) {
        $event = EventRecord::create($severity, 'paper_market_event', [
            'source_exchange' => 'bitso', 'execution_exchange' => 'kraken', 'symbol' => 'XRP/USD',
            'reason' => 'délai', 'totp' => 'hide-this', 'nested' => ['session_id' => 'hide-this'],
            'detail' => 'https://name:hide-this@example.test?api_key=hide-this',
        ], 'test', 'Bearer hide-this');
        $event['secret'] = 'hide-this';
        $entry = $activity->record($event);
        check(!str_contains(json_encode($entry), 'hide-this'), 'Redact and restrict the event envelope.');
        check(Activity::matches($entry, ['severity' => $severity, 'exchange' => 'Bitso', 'market' => 'xrp/usd',
            'event' => 'MARKET', 'search' => 'DÉLAI']), 'Match a live record by all filters.');
        check(Activity::matches($entry, ['exchange' => 'Kraken']), 'A separate paper execution venue is searchable.');
        check(!Activity::matches($entry, ['exchange' => 'unknown']) && !Activity::matches($entry, ['search' => 'hide-this']),
            'Do not match unrelated venues or redacted secrets.');
    }
    check(!file_exists($paths->logDir.'/client.jsonl'), 'Live activity never double writes the daemon log.');
    foreach ([['severity' => 'bad'], ['search' => []], ['market' => str_repeat('x', 129)], ['limit' => 501], ['file' => '/tmp']] as $bad) {
        check(rejects(fn() => Activity::filters($bad)), 'Reject malformed or unrecognized filters.');
    }

    $daemon = new Daemon(new Config(['data_dir' => $dir, 'log_max_bytes' => 4096, 'log_keep' => 2]));
    for ($i = 1; $i <= 90; $i++) {
        $daemon->log($i % 2 ? 'warning' : 'info', 'market_signal_received', [
            'exchange' => 'bitso', 'symbol' => 'XRP/USD', 'i' => $i, 'description' => str_repeat('a', 128),
            'password' => 'sensitive-data', 'error' => 'Authorization: Bearer sensitive-data',
        ]);
    }
    $log = $paths->logDir.'/client.jsonl';
    check(is_file($log.'.2') && !is_file($log.'.3'), 'M1 rotation obeys the configured retention.');
    foreach ([$log, $log.'.1', $log.'.2'] as $file) {
        check(!str_contains(file_get_contents($file), 'sensitive-data'), 'Redact secrets before persistence.');
        if (PHP_OS_FAMILY !== 'Windows') { check((fileperms($file) & 0777) === 0600, 'Private file mode.'); }
    }
    $rows = $activity->history();
    $indices = array_column(array_column($rows, 'context'), 'i');
    check(count($rows) > count(file($log)) && $indices === range($indices[0], 90), 'Ordered history spans rotations without duplicates.');
    $filtered = $activity->history(['limit' => 3, 'severity' => 'WARNING', 'exchange' => 'bitso', 'market' => 'XRP/USD']);
    check(array_column(array_column($filtered, 'context'), 'i') === [85, 87, 89], 'Apply the limit after filtering.');
    $warnings = new Activity($dir.'/m6', ['web_level' => 'warning']);
    check(array_column($warnings->history(['limit' => 2]), 'level') === ['warning', 'warning'],
        'The configured Web UI threshold applies before the history limit.');
    $historic = $event;
    $historic['context'] = ['password' => 'hide-this', 'detail' => 'Basic hide-this'];
    file_put_contents($log, json_encode($historic)."\n{broken}\n".json_encode($event), FILE_APPEND);
    $latest = $activity->history(['limit' => 1]);
    check($latest[0]['level'] === 'critical' && !str_contains(json_encode($latest), 'hide-this'),
        'Ignore incomplete and damaged records and reapply current credential protection.');
    if (PHP_OS_FAMILY !== 'Windows') {
        unlink($log);
        symlink($log.'.2', $log);
        check(count($activity->history()) === count(file($log.'.1')) + count(file($log.'.2')), 'Ignore log symlinks.');
        unlink($log);
    }
    $stream = fopen($log, 'wb');
    for ($i = 0; $i < 1000; $i++) {
        fwrite($stream, json_encode(EventRecord::create('info', 'book', ['i' => $i, 'data' => str_repeat('a', 900)], 'test'))."\n");
    }
    fclose($stream);
    $recent = $activity->history(['limit' => 500]);
    check(strlen(json_encode($recent)) < 200000 && count($recent) > 100, 'Bound large responses without reading entire logs.');
    check(array_column(array_column($recent, 'context'), 'i') === range(1000 - count($recent), 999), 'Records survive reverse chunk boundaries.');

    foreach (['udp://example.org:514', 'udp://127.0.0.1:65536', 'http://127.0.0.1:80', 'udp://[::1]:-1'] as $url) {
        check(rejects(fn() => Activity::validateSettings(['remote_syslog' => [['url' => $url]]])), 'Only explicit UDP IP endpoints.');
    }
    foreach ([['native_log' => true], ['remote_syslog' => null], ['remote_syslog' => [['url' => 'udp://127.0.0.1:514', 'level' => 'bad']]]] as $bad) {
        check(rejects(fn() => Activity::validateSettings($bad)), 'Reject an invalid forwarding policy.');
    }
    Activity::validateSettings(['native_log' => 'notice', 'remote_syslog' => [['url' => 'udp://[::1]:514']]]);
    // Loopback-only receivers exercise forwarding without writing to the workstation's system log.
    $receivers = $targets = [];
    foreach (['warning', 'critical'] as $level) {
        $socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        if (!$socket) { throw new RuntimeException('Cannot open test-only syslog receiver.'); }
        stream_set_blocking($socket, false);
        $targets[] = ['url' => 'udp://'.stream_socket_get_name($socket, false), 'level' => $level];
        $receivers[] = $socket;
    }
    $publisher = new Activity($dir.'/m6', ['remote_syslog' => $targets]);
    $publisher->record(EventRecord::create('warning', 'market_check', ['symbol' => 'ETH/USD', 'account_id' => 'private'], 'test', 'private'));
    $publisher->record(EventRecord::create('critical', 'market_unavailable', [], 'test'));
    $publisher->history(['limit' => 3]);
    foreach ($receivers as $i => $receiver) {
        $packets = [];
        $start = microtime(true);
        do {
            $read = [$receiver]; $write = $except = [];
            if (stream_select($read, $write, $except, 0, 20000) > 0) { $packets[] = stream_socket_recvfrom($receiver, 4096); }
        } while (microtime(true) - $start < 0.1);
        fclose($receiver);
        check(count($packets) === 2 - $i && str_contains(end($packets), 'market_unavailable'), 'Independent thresholds and no duplicated history.');
        check(str_starts_with(end($packets), '<10>1 ') && !str_contains(implode('', $packets), 'private'),
            'Forward a bounded RFC 5424 summary without context or error text.');
    }
    echo json_encode(['suite' => 'm6-activity', 'status' => 'passed', 'assertions' => $count]).PHP_EOL;
} finally {
    removeTree($dir);
}
