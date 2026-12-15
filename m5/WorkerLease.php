<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;

/** A child loses permission permanently when its supervisor revokes or replaces its job. */
final class WorkerLease
{
    public const TIMEOUT_MS = 60000;
    private const CLOCK_SKEW_MS = 5000;
    private readonly Closure $clock;
    private ?array $stopped = null;

    public function __construct(private readonly string $file, private readonly array $job,
        private readonly string $jobSha256, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => (int) floor(microtime(true) * 1000);
    }

    public function active(): bool
    {
        if ($this->stopped !== null) { return false; }
        $state = $this->inspect();
        if (!$state['valid']) { $this->stopped = $state; }
        return $state['valid'];
    }

    public function assertActive(): void
    {
        if (!$this->active()) { throw new RuntimeException('M5 worker supervision is no longer valid.'); }
    }

    /** @return array{valid: bool, reason: string} */
    public function state(): array
    {
        $this->active();
        return $this->stopped ?? ['valid' => true, 'reason' => 'active'];
    }

    private function inspect(): array
    {
        clearstatcache(true, $this->file);
        if (is_link($this->file)) { return ['valid' => false, 'reason' => 'supervisor_lease_invalid']; }
        if (!is_file($this->file)) { return ['valid' => false, 'reason' => 'supervisor_lease_removed']; }
        $size = @filesize($this->file);
        $bytes = $size !== false && $size > 0 && $size <= 4096 ? @file_get_contents($this->file) : false;
        if ($bytes === false) { return ['valid' => false, 'reason' => 'supervisor_lease_unreadable']; }
        try { $lease = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { return ['valid' => false, 'reason' => 'supervisor_lease_invalid']; }
        if (!is_array($lease) || array_is_list($lease)
            || !is_string($lease['job_id'] ?? null) || !is_string($lease['generation'] ?? null)
            || !is_string($lease['job_sha256'] ?? null) || !is_int($lease['heartbeat_ms'] ?? null)) {
            return ['valid' => false, 'reason' => 'supervisor_lease_invalid'];
        }
        if (!hash_equals($this->job['generation'], $lease['generation'])) {
            return ['valid' => false, 'reason' => 'supervisor_generation_changed'];
        }
        if (!hash_equals($this->job['job_id'], $lease['job_id']) || !hash_equals($this->jobSha256, $lease['job_sha256'])) {
            return ['valid' => false, 'reason' => 'supervisor_job_changed'];
        }
        $now = ($this->clock)();
        if ($lease['heartbeat_ms'] < 0 || $now < 0 || $lease['heartbeat_ms'] > $now + self::CLOCK_SKEW_MS) {
            return ['valid' => false, 'reason' => 'supervisor_clock_invalid'];
        }
        if ($now - $lease['heartbeat_ms'] >= self::TIMEOUT_MS) {
            return ['valid' => false, 'reason' => 'supervisor_heartbeat_expired'];
        }
        return ['valid' => true, 'reason' => 'active'];
    }
}
