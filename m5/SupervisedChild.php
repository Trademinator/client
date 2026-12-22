<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\Paths;

/** Private supervised process and lease. An observer never borrows the execution child's identity. */
final class SupervisedChild
{
    private const MAX_WORKER_MS = 300000;
    private mixed $process = null;
    private ?string $directory = null;
    private ?array $job = null;
    private ?string $jobHash = null;
    private int $heartbeatAt = 0;
    private int $startedAt = 0;
    private ?float $revokedAt = null;
    private bool $termSent = false;
    private bool $killSent = false;
    private array $last = [];
    public function __construct(private readonly Closure $clock) {}
    private function now(): int { return ($this->clock)(); }
    public function busy(): bool { return $this->process !== null; }
    public function revoked(): bool { return $this->revokedAt !== null; }
    public function job(): ?array { return $this->job; }
    public function status(): array { return $this->last; }
    public function result(string $state, string $reason): void { $this->last = compact('state', 'reason'); }

    public function start(string $base, array $values, array $job, ?array $workerCommand): bool
    {
        if ($this->busy()) { throw new RuntimeException('Worker already running.'); }
        try {
            if (is_link($base) || (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base))) { throw new RuntimeException('Cannot create runtime directory.'); }
            $directory = $base.'/execution-'.bin2hex(random_bytes(16));
            if (!mkdir($directory, 0700)) { throw new RuntimeException('Cannot create execution directory.'); }
            $this->directory = $directory;
            Paths::atomicJson($this->directory.'/config.json', $values);
            $this->job = $job;
            $this->job['config_sha256'] = hash_file('sha256', $this->directory.'/config.json');
            Paths::atomicJson($this->directory.'/job.json', $this->job);
            $this->jobHash = hash_file('sha256', $this->directory.'/job.json');
            $this->renew();
            $command = $workerCommand ?? [PHP_BINARY, '-d', 'memory_limit='.\Trademinator\Client\M1\WorkerBudget::limit('execution'), dirname(__DIR__).'/tools/m5-worker.php'];
            $command[] = $this->directory.'/job.json';
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $this->process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($this->process)) { $this->process = null; throw new RuntimeException('Cannot start execution worker.'); }
            $this->startedAt = $this->now(); $this->revokedAt = null; $this->termSent = false; $this->killSent = false;
            $this->last = ['state' => $job['operation'] === 'recover' ? 'recovering' : 'starting', 'operation' => $job['operation']];
            return true;
        } catch (Throwable) {
            $this->revoke('worker_start_failed');
            $this->result('failed', 'worker_start_failed');
            if (!$this->busy()) { $this->cleanup(); }
            return false;
        }
    }
    private function renew(): void
    {
        if ($this->directory === null || $this->job === null) { return; }
        $this->heartbeatAt = $this->now();
        Paths::atomicStatusJson($this->directory.'/lease.json', ['job_id' => $this->job['job_id'], 'generation' => $this->job['generation'],
            'job_sha256' => $this->jobHash, 'heartbeat_ms' => $this->heartbeatAt]);
    }
    private function readChild(): array
    {
        if ($this->directory === null || $this->job === null || $this->revokedAt !== null) { return []; }
        $path = $this->directory.'/status.json';
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || filesize($path) > 8192) { return []; }
        try { $state = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR); }
        catch (Throwable) { return []; }
        if (!is_array($state) || ($state['version'] ?? null) !== 'm5-worker-status-v1'
            || ($state['job_id'] ?? null) !== $this->job['job_id'] || ($state['generation'] ?? null) !== $this->job['generation']
            || ($state['operation'] ?? null) !== $this->job['operation'] || !is_int($state['updated_at_ms'] ?? null)
            || $state['updated_at_ms'] < 0 || $state['updated_at_ms'] > PHP_INT_MAX - 60000
            || !in_array($state['state'] ?? null, ['starting', 'observed', 'recovering', 'evaluating', 'completed', 'recovered', 'blocked', 'deferred', 'failed', 'revoked'], true)) { return []; }
        $this->last = array_intersect_key($state, array_flip(['state', 'operation', 'updated_at_ms']));
        if (in_array($state['reason'] ?? null, ['market_observed','validating_job','authorization_required','qualification_required','dispatch_window_expired',
            'recovering_journal','recovered','nothing_to_recover','evaluating_slot','evaluation_complete','duplicate_or_expired_slot',
            'expired_slot','blocked_shared_currency','blocked_exchange_information','blocked_fee_policy','hold','expired_signal','no_order','submitted','retained','communication_warning',
            'configuration_changed','market_scope_changed','evaluation_expired','financial_preparation_busy','worker_failed',
            'supervisor_lease_invalid','supervisor_lease_removed','supervisor_lease_unreadable','supervisor_generation_changed',
            'supervisor_job_changed','supervisor_clock_invalid','supervisor_heartbeat_expired'], true)) { $this->last['reason'] = $state['reason']; }
        return $state;
    }

    /** A non-null return means the child was reaped. Only status() can be exposed to clients. */
    public function poll(): ?array
    {
        if (!$this->busy()) { return null; }
        if (!proc_get_status($this->process)['running']) {
            $state = $this->readChild();
            if (!in_array($this->last['state'] ?? null, ['observed', 'completed', 'recovered', 'blocked', 'deferred', 'failed', 'revoked'], true)) {
                $this->result('failed', 'worker_exited');
            }
            $this->cleanup();
            return $state;
        }
        $this->readChild();
        if ($this->revokedAt === null && (($this->job['operation'] === 'evaluate' && $this->now() >= $this->job['next_evaluation_ms'])
            || ($this->job['operation'] === 'observe' && $this->now() >= $this->job['dispatch_deadline_ms'])
            || $this->now() - $this->startedAt >= self::MAX_WORKER_MS)) { $this->revoke('worker_deadline_expired'); }
        if ($this->revokedAt !== null) {
            $age = microtime(true) - $this->revokedAt;
            if ($age >= 0.25 && !$this->termSent) { proc_terminate($this->process); $this->termSent = true; }
            if ($age >= 0.75 && !$this->killSent) { proc_terminate($this->process, 9); $this->killSent = true; }
        } elseif ($this->now() - $this->heartbeatAt >= 1000) {
            try { $this->renew(); } catch (Throwable) { $this->revoke('supervisor_lease_failed'); }
        }
        return null;
    }
    public function revoke(string $reason): void
    {
        if ($this->revokedAt !== null || $this->directory === null) { return; }
        $path = $this->directory.'/lease.json';
        if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
            // If the lease cannot be removed, stop the owned process immediately.
            if (is_resource($this->process)) { proc_terminate($this->process, 9); }
        }
        $this->revokedAt ??= microtime(true);
        if ($this->job !== null) { $this->last = ['state' => 'revoked', 'reason' => $reason, 'operation' => $this->job['operation']]; }
    }
    private function cleanup(): void
    {
        if (is_resource($this->process)) { proc_close($this->process); }
        $this->process = null;
        if ($this->directory !== null) {
            foreach (glob($this->directory.'/*') ?: [] as $path) { if (is_file($path) || is_link($path)) { @unlink($path); } }
            @rmdir($this->directory);
        }
        $this->directory = null; $this->job = null; $this->jobHash = null; $this->revokedAt = null;
    }
}
