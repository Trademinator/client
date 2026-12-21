<?php
declare(strict_types=1);

require dirname(__DIR__) . '/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, BackupVerifier, Database, Paths};

$root = sys_get_temp_dir() . '/tm-backups-' . bin2hex(random_bytes(8));
Backup::ensureDirectory($root);
$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) { throw new RuntimeException($name); }
    ++$checks;
    echo 'PASS ' . $name . PHP_EOL;
};
$rejects = static function (callable $fn): bool { try { $fn(); return false; } catch (Throwable) { return true; } };
$events = [];
$logger = static function (string $level, string $event, array $context, string $message) use (&$events): void {
    $events[] = compact('level', 'event', 'context', 'message');
};
$wait = static function (BackupVerifier $verifier) use (&$events): array {
    $before = count($events);
    $deadline = microtime(true) + 20;
    do {
        $verifier->poll();
        if (count($events) > $before) { return $events[count($events) - 1]; }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Backup worker did not complete.');
};
$verifier = null; $lock = null;
try {
    $db = new Database($root . '/client.sqlite');
    $backup = new Backup($db, $root);
    $day = 1_800_000_000_000;
    $snapshots = $backup->tick($day, 1000);
    $check(isset($snapshots['daily'], $snapshots['trades']), 'Daily and trade schedules create independently');
    $check($backup->tick($day + 60000, 1000) === [], 'Idle scheduling creates no duplicate');

    // Change bytes without changing length. Scheduling must not open SQLite or hash this file.
    $path = $snapshots['daily']['path'];
    $original = file_get_contents($path);
    $broken = $original; $broken[0] = '!';
    file_put_contents($path, $broken);
    $check($backup->tick($day + 60001, 1000) === [], 'Same-size corruption is not synchronously scanned on a tick');
    $check($rejects(fn() => Backup::verifySnapshot($path, $snapshots['daily']['database']['sha256'])), 'Full verification still rejects changed bytes');

    $verifier = new BackupVerifier($root, $logger);
    $start = microtime(true);
    $verifier->poll();
    $check(microtime(true) - $start < 1 && $events === [], 'Worker launch returns without waiting for verification');
    $event = $wait($verifier);
    $check($event['event'] === 'backup_verification_failed' && $event['context']['failed'] === 1,
        'Separate worker reports corruption');
    $health = Backup::readJson(dirname($path) . '/verification.json');
    $check($health['ok'] === false, 'Worker records unusable snapshot');
    $replacement = $backup->tick($day + 60002, 1000);
    $check(isset($replacement['daily']) && !isset($replacement['trades']), 'Known failed daily snapshot is replaced without disturbing trade schedule');
    $verifier->close();

    // A new publication requests another sweep even inside the daily verification interval.
    $verifier = new BackupVerifier($root, $logger);
    $event = $wait($verifier);
    $check($event['context']['checked'] === 3, 'Newly published backup requests verification and retention');
    $statusPath = $root . '/backups/verification-status.json';
    $status = file_get_contents($statusPath);
    $verifier->close();
    $verifier = new BackupVerifier($root, $logger);
    $before = count($events);
    $verifier->poll();
    usleep(30000);
    $verifier->poll();
    $check(count($events) === $before && file_get_contents($statusPath) === $status,
        'Successful sweep schedule survives daemon restart');
    $verifier->close();

    // No publication is needed for the periodic full sweep to discover later corruption.
    $tradePath = $snapshots['trades']['path'];
    $tradeOriginal = file_get_contents($tradePath);
    file_put_contents($tradePath, $broken);
    $report = Backup::readJson($statusPath);
    $report['completed_at_ms'] -= 86_400_001;
    Backup::atomicJson($statusPath, $report);
    $verifier = new BackupVerifier($root, $logger);
    $event = $wait($verifier);
    $check($event['context']['failed'] === 2, '24-hour sweep rechecks previously verified snapshots');
    $verifier->close();
    $replacement = $backup->tick($day + 60003, 1000);
    $check(isset($replacement['trades']), 'Corrupt trade snapshot is replaced at the same trade count');

    // Legacy files have no health sidecar; a successful fresh verification can also clear a failure.
    file_put_contents($path, $original);
    file_put_contents($tradePath, $tradeOriginal);
    $report = Backup::verifyRetained($root);
    $check($report['failed'] === 0 && Backup::readJson(dirname($path) . '/verification.json')['ok'], 'Repaired snapshots are reverified, never permanently trusted or blacklisted');

    $latestDaily = $backup->list('daily');
    $latestDaily = $latestDaily[count($latestDaily) - 1];
    unlink($latestDaily['path']);
    // The earlier valid backup is sufficient for this same UTC day.
    $check($backup->tick($day + 60004, 1000) === [], 'Missing newest snapshot falls back to a usable schedule manifest');
    unlink($path);
    $check(isset($backup->tick($day + 60005, 1000)['daily']), 'Missing scheduled database triggers a replacement');

    for ($i = 1; $i <= 9; ++$i) { $backup->tick($day + $i * 86_400_000, ($i + 1) * 1000); }
    $manual = $backup->create('manual', $day + 10 * 86_400_000);
    $migration = $backup->preMigration($day + 10 * 86_400_000 + 1);
    $check(count($backup->list('daily')) > 7, 'Retention cleanup is deferred out of the daemon');
    $report = Backup::verifyRetained($root);
    $check(count($backup->list('daily')) === 7 && count($backup->list('trades')) === 7 && $report['pruned'] > 0,
        'Worker retains seven freshly verified daily and trade copies independently');
    $check(is_file($manual['path']) && is_file($migration['path']), 'Manual and pre-migration snapshots are not pruned');

    $lock = fopen($root . '/backups/.lock', 'c');
    flock($lock, LOCK_EX);
    $start = microtime(true);
    $check($backup->tick($day + 11 * 86_400_000, 11000) === [] && microtime(true) - $start < 1,
        'Busy verifier lock never blocks daemon scheduling');
    $check(Backup::verifyRetained($root)['status'] === 'busy', 'Concurrent verifier cannot start a second sweep');
    flock($lock, LOCK_UN); fclose($lock); $lock = null;
    $check(isset($backup->tick($day + 11 * 86_400_000, 11000)['daily']), 'Deferred backup runs after verifier releases its lock');

    $before = array_column($backup->list('daily'), 'path');
    $fault = new Backup($db, $root, static function (string $stage) use ($root): void {
        if ($stage === 'backup.after_snapshot') {
            foreach (glob($root . '/backups/daily/.stage-*/database.sqlite') ?: [] as $path) {
                file_put_contents($path, 'broken');
            }
        }
    });
    $check($rejects(fn() => $fault->create('daily', $day + 12 * 86_400_000)), 'Creation re-verifies snapshot bytes before publication');
    $check(array_column($backup->list('daily'), 'path') === $before, 'Failed creation never prunes existing verified copies');

    // System pressure defers the child, never falls back to running checks in the daemon.
    Paths::atomicStatusJson($root . '/background-budget.json', ['at' => time(), 'level' => 'suspended', 'budget' => 0]);
    $verifier = new BackupVerifier($root, $logger);
    $before = count($events);
    $verifier->poll(); usleep(30000); $verifier->poll();
    $check(count($events) === $before, 'Resource pressure defers optional verification');
    $verifier->close();
    unlink($root . '/background-budget.json');
    $verifier = new BackupVerifier($root, $logger);
    $event = $wait($verifier);
    $check($event['context']['checked'] > 0, 'Verification resumes with available resources');
    $verifier->close();

    // Worker failures are warnings, not fatal daemon ticks or false successful sweeps.
    $verifier = new BackupVerifier($root . '/missing-data-directory', $logger);
    $event = $wait($verifier);
    $check($event['event'] === 'backup_verification_unavailable' && $event['level'] === 'warning',
        'Worker startup failure is reported without stopping the caller');
    $before = count($events);
    for ($i = 0; $i < 10; ++$i) { $verifier->poll(); }
    $check(count($events) === $before, 'Failed worker retries are rate limited');
    $verifier->close();

    // Closing immediately must leave no child holding the backup lock. A complete
    // sweep may legitimately win the race before close(), but never a partial report.
    $cancelDir = $root . '/cancel';
    Backup::ensureDirectory($cancelDir);
    $cancelDb = new Database($cancelDir . '/client.sqlite');
    $cancelBackup = new Backup($cancelDb, $cancelDir);
    $cancelBackup->create('manual');
    $verifier = new BackupVerifier($cancelDir, $logger);
    $verifier->poll();
    $verifier->close();
    $cancelLock = fopen($cancelDir . '/backups/.lock', 'c');
    $check(flock($cancelLock, LOCK_EX | LOCK_NB), 'Shutdown leaves no verifier holding the backup lock');
    flock($cancelLock, LOCK_UN); fclose($cancelLock);
    $cancelReport = $cancelDir . '/backups/verification-status.json';
    $check(!is_file($cancelReport) || (Backup::readJson($cancelReport)['status'] ?? null) === 'complete',
        'Shutdown never publishes a partial verification report');
    unset($cancelDb, $cancelBackup);

    // Recovery ignores health metadata and checks even a snapshot that was previously good.
    $good = $backup->create('manual', $day + 13 * 86_400_000);
    $bad = $backup->create('manual', $day + 14 * 86_400_000);
    Backup::verifyRetained($root);
    file_put_contents($bad['path'], 'bad backup after successful audit');
    unset($backup, $fault, $db);
    file_put_contents($root . '/client.sqlite', 'broken primary');
    $recovery = Backup::restoreLatest($root, true);
    $check(realpath($recovery['source']) === realpath($good['path']) && count($recovery['skipped']) >= 1,
        'Recovery always re-verifies bytes and falls back from a newly corrupted backup');
    $db = new Database($root . '/client.sqlite');
    $check($db->integrityCheck()['ok'], 'Recovered database passes integrity checks');
} finally {
    $verifier?->close();
    if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
    unset($backup, $fault, $db);
    gc_collect_cycles();
    Backup::removeTree($root);
}
echo json_encode(['suite' => 'm1-backups', 'checks' => $checks, 'status' => 'passed']) . PHP_EOL;
