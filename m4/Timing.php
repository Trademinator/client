<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/**
 * Opt-in, bounded, in-memory M4 timing observations. No event is persisted to
 * the financial ledger; summaries are emitted to the ordinary diagnostic log.
 */
final class Timing
{
    private static array $metrics = [];
    private static ?float $lastFlushAt = null;

    public static function enabled(): bool
    {
        return getenv('TRADEMINATOR_M4_TIMING') === '1';
    }

    public static function start(): int { return self::enabled() ? hrtime(true) : 0; }

    public static function elapsed(int $started): float
    {
        return $started === 0 ? 0.0 : max(0.0, (hrtime(true) - $started) / 1e6);
    }

    public static function record(string $metric, float $milliseconds): void
    {
        if (!self::enabled()) { return; }
        // Keep a fixed number of counters, no samples or payloads on disk.
        if (strlen($metric) > 128 || !preg_match('/^[A-Za-z0-9_.\/:-]+$/D', $metric)
            || !is_finite($milliseconds) || $milliseconds < 0) { return; }
        // Limit metric cardinality even when user-supplied symbols appear in labels.
        if (!isset(self::$metrics[$metric]) && count(self::$metrics) >= 1024) { return; }
        $m = self::$metrics[$metric] ?? ['count' => 0, 'sum_ms' => 0.0, 'max_ms' => 0.0, 'buckets' => array_fill(0, 9, 0)];
        $m['count']++;
        $m['sum_ms'] += $milliseconds;
        $m['max_ms'] = max($m['max_ms'], $milliseconds);
        $boundaries = [1, 5, 20, 100, 500, 1000, 5000, 30000];
        $bucket = 8;
        foreach ($boundaries as $i => $limit) {
            if ($milliseconds <= $limit) { $bucket = $i; break; }
        }
        $m['buckets'][$bucket]++;
        self::$metrics[$metric] = $m;
    }

    /** Emit only a compact periodic diagnostic; status propagation is separate. */
    public static function flush(callable $emit, bool $force = false): void
    {
        if (!self::enabled() || self::$metrics === []) { return; }
        $now = microtime(true);
        self::$lastFlushAt ??= $now;
        $interval = (int) (getenv('TRADEMINATOR_M4_TIMING_INTERVAL_MS') ?: 60000);
        $interval = max(1000, $interval);
        if (!$force && ($now - self::$lastFlushAt) * 1000 < $interval) { return; }
        $summary = [];
        foreach (self::$metrics as $name => $m) {
            $summary[$name] = [
                'count' => $m['count'],
                'mean_ms' => round($m['sum_ms'] / $m['count'], 3),
                'max_ms' => round($m['max_ms'], 3),
                'bucket_counts' => $m['buckets'],
            ];
        }
        // Retain measurements if the emitter throws.
        // EventRecord bounds each context to 128 nested nodes. Keep each
        // chunk well below that limit even with nine histogram buckets.
        $chunks = array_chunk($summary, 6, true);
        try {
            foreach ($chunks as $index => $metrics) {
                $emit('info', 'paper_timing', [
                    'window_ms' => (int) round(($now - self::$lastFlushAt) * 1000),
                    'part' => $index + 1,
                    'parts' => count($chunks),
                    'bucket_upper_ms' => [1, 5, 20, 100, 500, 1000, 5000, 30000, null],
                    'metrics' => $metrics,
                ]);
            }
            self::$metrics = [];
            self::$lastFlushAt = $now;
        } catch (\Throwable) {
            // Diagnostics are best effort; a blocked log/status publication must
            // never change trading decisions, retries, or ledger handling.
        }
    }
}
