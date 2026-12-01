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
        // Public REST book+trades consume approximately two 2-second
        // CCXT throttle slots. Account for the next worker loop, an extra
        // exchange request, and a small scheduling margin before deciding
        // whether a slower market must run ahead of the priority market.
        // This is a fixed conservative budget, NOT a higher API quota.
        $stale = (int) ($config['stale_ms'] ?? 30000);
        $estimatedCycleMs = 4500;
        $safetyMs = 3000;
        $reserveMs = $estimatedCycleMs + $safetyMs;
        $emergencyMs = max(0, $stale - $reserveMs);
        $oldest = [];
        $ages = [];
        foreach ($all as $symbol) {
            if (($state['paused'][$symbol] ?? false) === true) { return $all; }
            $last = $state['books'][$symbol]['time_ms'] ?? null;
            if (!is_int($last) || $last > $now) { return $all; }
            $ages[$symbol] = $last;
            if (isset($next[$symbol]) && $now >= $next[$symbol]) { return $all; }
            if ($symbol !== $primary) { $oldest[$symbol] = $last; }
        }
        // A delayed worker or unusually slow REST call can exhaust all
        // available slack. Fail back to the complete, oldest-first cycle.
        if ($now - min($ages) >= $emergencyMs) {
            asort($ages, SORT_NUMERIC);
            return array_keys($ages);
        }
        asort($oldest, SORT_NUMERIC);
        $oldestSlow = array_key_first($oldest);
        // Poll that slow market first if going through a full primary
        // book+trade cycle could exhaust its remaining freshness budget.
        if ($now - $oldest[$oldestSlow] + $estimatedCycleMs >= $emergencyMs) {
            return [$oldestSlow, $primary];
        }
        return [$primary, $oldestSlow];
    }
}
