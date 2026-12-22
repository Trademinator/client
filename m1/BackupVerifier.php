<?php
declare(strict_types=1);

namespace Trademinator\Client\M1;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M6\Resources;

/** One supervised child; hashing and SQLite checks never execute in poll(). */
final class BackupVerifier
{
    private const INTERVAL_MS = 86_400_000;
    private const TIMEOUT_SECONDS = 21_600;
    private ?string $reservation=null;
    private mixed $process = null;
    private mixed $output = null;
    private float $nextCheck = 0;
    private float $started = 0;
    private Closure $log;

    public function __construct(private readonly string $dataDir, callable $log)
    {
        $this->log = Closure::fromCallable($log);
    }

    public function poll(): void
    {
        $now = hrtime(true) / 1e9;
        try {
            if (is_resource($this->process)) {
                $status = proc_get_status($this->process);
                if ($status['running']) {
                    if ($now - $this->started >= self::TIMEOUT_SECONDS) {
                        $this->close();
                        throw new RuntimeException('Backup verification worker exceeded six hours.');
                    }
                    return;
                }
                proc_close($this->process);
                $this->process = null;WorkerBudget::release($this->reservation);$this->reservation=null;
                rewind($this->output);
                $json = stream_get_contents($this->output, 65537);
                fclose($this->output);
                $this->output = null;
                $result = is_string($json) && strlen($json) <= 65536 ? json_decode($json, true) : null;
                if (!in_array($status['exitcode'], [0, 1], true) || !is_array($result)) {
                    throw new RuntimeException('Backup verification worker failed; verification will retry.');
                }
                $this->nextCheck = $now + 60;
                if (($result['status'] ?? null) === 'busy') { return; }
                if (($result['status'] ?? null) !== 'complete' || !isset($result['checked'], $result['failed'], $result['pruned'])) {
                    throw new RuntimeException('Backup verification worker returned an incomplete result.');
                }
                $failed = $result['failed'] > 0;
                ($this->log)($failed ? 'warning' : 'info', $failed ? 'backup_verification_failed' : 'backup_verification_complete',
                    $result, $failed ? 'Some backup snapshots failed verification; details are in the backup verification report.'
                        : 'Backup snapshots verified; scheduled retention cleanup completed.');
                return;
            }
            if ($now < $this->nextCheck) { return; }
            $this->nextCheck = $now + 60;
            if (!Resources::allow($this->dataDir, 'maintenance')) { return; }
            $root = rtrim($this->dataDir, '/\\') . '/backups';
            $report = self::metadata($root . '/verification-status.json');
            $request = self::metadata($root . '/verification-request.json');
            $wall = (int) floor(microtime(true) * 1000);
            $at = $report['completed_at_ms'] ?? null;
            if (($report['status'] ?? null) === 'complete' && is_int($at) && $wall >= $at
                && $wall - $at < self::INTERVAL_MS && ($report['request_id'] ?? null) === ($request['id'] ?? null)) {
                return;
            }
            $this->launch($now);
        } catch (Throwable $error) {
            $this->close();
            $this->nextCheck = $now + 900;
            try {
                ($this->log)('warning', 'backup_verification_unavailable', ['error' => $error->getMessage()],
                    'Background backup verification is unavailable; retrying in 15 minutes.');
            } catch (Throwable) { /* Optional maintenance cannot stop the daemon. */ }
        }
    }

    private static function metadata(string $path): array
    {
        if (!is_file($path)) { return []; }
        $json = @file_get_contents($path, false, null, 0, 65537);
        $data = is_string($json) && strlen($json) <= 65536 ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }

    private function launch(float $now): void
    {
        if (!function_exists('proc_open')) { throw new RuntimeException('PHP proc_open is unavailable.'); }
        $this->reservation=WorkerBudget::reserve($this->dataDir,'backup',21660);if($this->reservation===null){return;}
        $this->output = tmpfile();
        if (!is_resource($this->output)) { throw new RuntimeException('Cannot create backup worker output.'); }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'memory_limit=' . WorkerBudget::limit('backup'),
            dirname(__DIR__) . '/tools/verify-backups.php', '--data-dir=' . $this->dataDir],
            [['file', $null, 'r'], $this->output, ['file', $null, 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($this->process)) { throw new RuntimeException('Cannot launch backup verification worker.'); }
        WorkerBudget::attach($this->reservation,proc_get_status($this->process)['pid']);$this->started = $now;
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) { @proc_terminate($this->process, 9); }
            proc_close($this->process);
        }
        WorkerBudget::release($this->reservation);$this->reservation=null;
        if (is_resource($this->output)) { fclose($this->output); }
        $this->process = $this->output = null;
    }

    public function __destruct() { $this->close(); }
}
