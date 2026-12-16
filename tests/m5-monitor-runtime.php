<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Config,Database,Ledger,Paths};
use Trademinator\Client\M2\Markets;
use Trademinator\Client\M5\{Journal,Qualification,Runtime,WorkerLease};

// Return only offline fixture data supplied by the test. No exchange or Server transport.
if (($argv[1] ?? null) === '--child') {
    $file = $argv[2];
    $dir = dirname($file);
    $job = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    $lease = new WorkerLease($dir.'/lease.json', $job, hash_file('sha256', $file), static fn(): int => $job['slot_ms']);
    $until = microtime(true) + 8;
    while (microtime(true) < $until && $lease->active()) {
        if (is_file($dir.'/reply.json')) {
            $reply = json_decode(file_get_contents($dir.'/reply.json'), true, 32, JSON_THROW_ON_ERROR);
            Paths::atomicStatusJson($dir.'/status.json', [
                'version' => 'm5-worker-status-v1', 'job_id' => $job['job_id'], 'generation' => $job['generation'],
                'operation' => $job['operation'], 'updated_at_ms' => $job['slot_ms'],
                'private_fixture' => 'never-public',
            ] + $reply);
            exit(0);
        }
        usleep(10000);
    }
    exit(0);
}

$passed = 0;
function checkMonitor(bool $ok, string $text): void
{
    global $passed;
    if (!$ok) { throw new RuntimeException($text); }
    ++$passed;
    echo 'PASS '.$text.PHP_EOL;
}
function monitorWait(Runtime $runtime, callable $test): void
{
    $end = microtime(true) + 4;
    do {
        $runtime->tick();
        if ($test()) { return; }
        usleep(10000);
    } while (microtime(true) < $end);
    throw new RuntimeException('Timed out waiting for offline observation.');
}
function monitorJob(string $dir, string $operation): array
{
    foreach (glob($dir.'/runtime/execution-*/job.json') ?: [] as $file) {
        $job = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if ($job['operation'] === $operation) { return [dirname($file), $job]; }
    }
    throw new RuntimeException('Expected a private '.$operation.' job.');
}

$data = sys_get_temp_dir().'/m5-monitor-'.bin2hex(random_bytes(6));
Backup::ensureDirectory($data);
$runtime = null;
try {
    $db = new Database($data.'/client.sqlite');
    $ledger = new Ledger($db);
    $account = $ledger->createAccount('ndax', 'Offline observation');
    $subscription = ['subscription_id'=>'00000000-0000-4000-8000-000000000023', 'exchange'=>'ndax',
        'symbol'=>'SOL/CAD', 'period'=>'4h', 'is_active'=>true];
    $market = (new Markets($db))->activate($account, $subscription, 3);
    $scope = Journal::market($market);
    $base = ['data_dir'=>$data, 'server_url'=>'', 'exchange'=>['accounts'=>[]], 'paper_trading'=>['enabled'=>false]];
    $policy = ['enabled'=>true, 'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS', 'scopes'=>[$scope]];
    $enabled = new Config($base + ['live_execution'=>$policy]);
    $disabled = new Config($base);
    $qualification = new Qualification([$scope + ['offline'=>true, 'read_only'=>true, 'controlled_live'=>true]]);
    $now = 1800000000000;
    $clock = static function () use (&$now): int { return $now; };
    $events = $wallets = [];
    $log = static function (string $level, string $event, array $context) use (&$events): void { $events[] = [$event, $context]; };
    $wallet = static function (string $exchange, string $id) use (&$wallets): void { $wallets[] = [$exchange, $id]; };
    $command = [PHP_BINARY, __FILE__, '--child'];
    foreach ([[$enabled, null], [$disabled, $qualification]] as [$config, $q]) {
        $runtime = new Runtime($config, $db, $log, $command, $clock, $q);
        $runtime->tick();
        $runtime->scheduleObservation($market, '4h', $now+3000);
        $runtime->requestCheck('refresh');
        $runtime->tick();
        checkMonitor($runtime->status()['observer_count'] === 0, $q ? 'disabled scope cannot observe' : 'unqualified scope cannot observe');
        $runtime->close();
    }
    $runtime = new Runtime($enabled, $db, $log, $command, $clock, $qualification, onWalletReview: $wallet);
    $runtime->tick();
    $evaluation = $now + 4800000;
    $runtime->scheduleObservation($market, '4h', $evaluation);
    $runtime->requestCheck('wallet', 'ndax', 'unrelated');
    $runtime->requestCheck('wallet', 'bitso', $account);
    $idle = static function (string $message) use ($runtime): void {
        $runtime->tick();
        checkMonitor(!$runtime->hasWorker() && $runtime->status()['observer_count'] === 0, $message);
    };
    $observe = static function (string $reason, array $reply = []) use ($runtime, $data): array {
        $runtime->tick();
        [$dir, $job] = monitorJob($data, 'observe');
        checkMonitor(in_array($reason, $job['reasons'], true) && !$runtime->hasWorker() && !$runtime->deferFinancialStart()
            && $job['next_evaluation_ms'] === 0 && $job['subscription'] === null, $reason.' is read-only and separate from execution');
        Paths::atomicJson($dir.'/reply.json', $reply + ['state'=>'observed', 'reason'=>'market_observed', 'open'=>false,
            'partial'=>false, 'open_indices'=>[]]);
        monitorWait($runtime, static fn():bool => $runtime->status()['observer_count'] === 0);
        return $job;
    };
    $now += 3599999;
    $idle('no idle checks before 1h or for unrelated wallets');
    ++$now;
    $observe('lower_candle');
    $runtime->requestCheck('refresh');
    $runtime->requestCheck('refresh');
    $runtime->requestCheck('wallet', 'ndax', $account);
    $check = $observe('refresh');
    checkMonitor(in_array('wallet', $check['reasons'], true) && count($check['reasons']) === 2, 'coalesced refresh and matching wallet');
    checkMonitor(!is_dir($data.'/live'), 'observation requires no writable live journal');
    $now = $evaluation - 3000;
    $runtime->tick();
    [$slow, $job] = monitorJob($data, 'observe');
    checkMonitor($job['reasons'] === ['pre_evaluation'], 'pre-check starts three seconds before the scheduled slot');
    $now = $evaluation;
    $context = ['market'=>$market, 'subscription'=>$subscription, 'period'=>'4h',
        'slot'=>['at_ms'=>$now,'deadline_ms'=>$now+1000], 'next_evaluation_ms'=>$now+4800000];
    checkMonitor($runtime->ready($context), 'a slow observer leaves the current dispatch window available');
    $runtime->dispatch($context);
    checkMonitor(!is_file($slow.'/lease.json') && $runtime->hasWorker(), 'scheduled work preempts the private observer');
    [$dir, $job] = monitorJob($data, 'evaluate');
    $journal = new Journal($data.'/live');
    $journal->locked($scope, fn() => $journal->mark($scope, $now, 'awaiting_evaluation', ['fixture-first', 'fixture-second'], $now));
    Paths::atomicJson($dir.'/reply.json', ['state'=>'completed', 'reason'=>'submitted', 'wallet_reviewed'=>true,
        'open'=>true, 'partial'=>false, 'fill_estimates_ms'=>[$now+45000, $now+120000]]);
    $runtime->scheduleObservation($market, '4h', $now+4800000);
    monitorWait($runtime, static function () use ($runtime, $data): bool {
        if ($runtime->hasWorker() || $runtime->status()['observer_count'] !== 1) { return false; }
        [, $job] = monitorJob($data, 'observe');
        return $job['reasons'] === ['wallet'];
    });
    $open = ['open'=>true, 'open_indices'=>[0,1]];
    $check = $observe('wallet', $open);
    checkMonitor($wallets === [['ndax', $account]] && $check['exchange_ids'] === ['fixture-first','fixture-second'],
        'private account-specific wallet review reaches both monitors');
    $now += 2999;
    $idle('post-check waits until its own deadline');
    ++$now;
    $observe('post_evaluation', $open);
    $now = $evaluation + 30000;
    $observe('before_fill', ['partial'=>true] + $open);
    $now = $evaluation + 60000;
    $observe('after_fill', ['partial'=>true, 'open'=>true, 'open_indices'=>[0]]);
    $now = $evaluation + 89999;
    $idle('later observations do not move the partial deadline');
    ++$now;
    $observe('partial', ['state'=>'failed', 'reason'=>'worker_failed']);
    $now = $evaluation + 135000;
    $idle('a terminal order drops its own remaining estimates');
    $now = $evaluation + 150000;
    $observe('partial');
    $now += 60000;
    $idle('an observation failure retained partial tracking, then a terminal result stopped it');
    $public = json_encode([$runtime->status(), $events], JSON_THROW_ON_ERROR);
    checkMonitor(!str_contains($public, 'fixture-first') && !str_contains($public, 'never-public') &&
        !str_contains($public, 'fill_estimates_ms') && str_contains($public, 'live_market_event'), 'only safe monitoring telemetry is published');
    checkMonitor($journal->state($market)['phase'] === 'awaiting_evaluation', 'observers never settle or cancel the execution journal');

    $markets = new Markets($db, fn(array $m): bool => $runtime->pending($m));
    checkMonitor($markets->stop($market['id'])['state'] === 'STOPPING', 'journal still holds the stopping market');
    $runtime->invalidate($market['id']);
    $runtime->requestCheck('refresh');
    $check = $observe('refresh', ['state'=>'failed', 'reason'=>'worker_failed', 'partial'=>true] + $open);
    checkMonitor($check['market']['state'] === 'STOPPING' && $check['period'] === null, 'stopping order remains observable without intelligence');
    $now += 60000;
    $observe('partial');
    $now += 60000;
    $idle('a partial seen during an incomplete read still schedules a minute check until resolved');
    $runtime->requestCheck('refresh');
    $runtime->tick();
    [$dir] = monitorJob($data, 'observe');
    $runtime->reconfigure($disabled);
    checkMonitor(!is_file($dir.'/lease.json'), 'reload revokes observation immediately');
    $runtime->close();
    checkMonitor(glob($data.'/runtime/execution-*') === [], 'shutdown reaps every private child');
    echo json_encode(['suite'=>'m5-monitor-runtime','status'=>'passed','checks'=>$passed,'network_requests'=>0,
        'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $runtime?->close();
    unset($journal, $runtime, $markets, $ledger, $db, $idle, $observe);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($data, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($data);
}
