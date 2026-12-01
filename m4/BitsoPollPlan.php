<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Optional, conservative polling-budget redistribution for Bitso public REST. */
final class BitsoPollPlan
{
    /** @return list<string> The pairs that must be polled in this cycle. */
    public static function select(array $config, array $state, array $next, int $now): array
    {
        $markets = $config['markets'] ?? [];
        $all = array_keys($markets);
        // Unmodified behavior by default, and never change other exchanges.
        if (getenv('TRADEMINATOR_M4_BITSO_PRIORITY') !== '1'
            || ($config['source_exchange'] ?? null) !== 'bitso'
            || count($markets) < 3) { return $all; }
        $periods = [];
        foreach ($markets as $symbol => $market) {
            $periods[$symbol] = $market['evaluation_ms'] ?? PHP_INT_MAX;
        }
        $fastest = min($periods);
        $priorities = array_keys(array_filter($periods,static fn($ms) => $ms === $fastest));
        // Prioritize one unequivocal short interval; do not guess with ties.
        if (count($priorities) !== 1 || $fastest > 300000) { return $all; }
        $primary = $priorities[0];
        // Never suppress polling when a financial action is in flight.
        foreach ($state['orders'] ?? [] as $order) {
            if (is_array($order) && Engine::open($order)) { return $all; }
        }
        // Fail closed when paused, missing a book, or approaching stale age.
        $stale = (int) ($config['stale_ms'] ?? 30000);
        $bufferMs = min(16000, max(0, intdiv($stale,2)));
        $threshold = max(0, $stale - $bufferMs);
        $oldest = [];
        foreach ($all as $symbol) {
            if (($state['paused'][$symbol] ?? false) === true) { return $all; }
            $last = $state['books'][$symbol]['time_ms'] ?? null;
            if (!is_int($last) || $last > $now || $now - $last >= $threshold) { return $all; }
            if (isset($next[$symbol]) && $now >= $next[$symbol]) { return $all; }
            if ($symbol !== $primary) { $oldest[$symbol] = $last; }
        }
        // Always include the highest-priority pair; alternate the remaining
        // budget according to age, not iteration count, so retries cannot
        // indefinitely starve a slower pair.
        asort($oldest, SORT_NUMERIC);
        return [$primary, array_key_first($oldest)];
    }
}
