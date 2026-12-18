<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** One in-memory observation timetable per market. No signal or order operations. */
final class MarketChecks
{
    private const OFFSET_MS = 3000;
    private const FILL_OFFSET_MS = 15000;
    private const MINUTE_MS = 60000;
    private int $interval;
    private ?int $planned = null;
    private array $deadlines = [];
    private array $fills = [];

    public function __construct(int $periodMs, int $nowMs)
    {
        $this->reschedule($periodMs, $nowMs);
    }

    public function reschedule(int $periodMs, int $nowMs): void
    {
        // Server candle_period.periods, in descending minutes. One minute is the floor.
        $interval = self::MINUTE_MS;
        foreach ([1440, 240, 60, 30, 15, 5, 3, 1] as $minutes) {
            if ($minutes * self::MINUTE_MS < $periodMs) {
                $interval = $minutes * self::MINUTE_MS;
                break;
            }
        }
        $this->interval = $interval;
        $this->deadlines['lower_candle'] = $nowMs + $interval;
    }

    public function plan(int $nextEvaluationMs): void
    {
        if ($this->planned === $nextEvaluationMs) { return; }
        $this->planned = $nextEvaluationMs;
        $this->deadlines['pre_evaluation'] = $nextEvaluationMs - self::OFFSET_MS;
    }

    public function evaluated(int $completedMs): void
    {
        if ($this->planned !== null && $this->planned <= $completedMs) { unset($this->deadlines['pre_evaluation']); }
        $this->deadlines['post_evaluation'] = $completedMs + self::OFFSET_MS;
    }

    public function unschedule(): void
    {
        $this->planned = null;
        unset($this->deadlines['lower_candle'], $this->deadlines['pre_evaluation'], $this->deadlines['post_evaluation']);
    }

    public function request(string $reason): void
    {
        if (in_array($reason, ['refresh','wallet'], true)) { $this->deadlines[$reason] = 0; }
    }

    /** Stable order keys keep a second check from rearming a consumed reminder. */
    public function orders(bool $partial, int $nowMs, ?array $estimates = null): void
    {
        if ($partial) { $this->deadlines['partial'] ??= $nowMs + self::MINUTE_MS; }
        else { unset($this->deadlines['partial']); }
        if ($estimates === null) { return; }
        $pending = [];
        foreach ($estimates as $id => $eta) {
            if (!is_int($eta) || $eta < 0 || $eta > PHP_INT_MAX - self::FILL_OFFSET_MS) { continue; }
            $pending[$id] = ($this->fills[$id]['eta'] ?? null) === $eta
                ? $this->fills[$id]
                : ['eta' => $eta, 'before_fill' => max($nowMs, $eta - self::FILL_OFFSET_MS),
                    'after_fill' => $eta + self::FILL_OFFSET_MS];
        }
        $this->fills = $pending;
    }

    /** Reasons sharing a deadline are served by the same network read. */
    /** Inspect the planned observation without consuming or moving it. */
    public function nextObservation(): ?int
    {
        $times = array_values($this->deadlines);
        foreach ($this->fills as $fill) {
            foreach (['before_fill','after_fill'] as $key) {
                if (isset($fill[$key])) { $times[] = $fill[$key]; }
            }
        }
        // Zero denotes an unscheduled wallet or manual refresh request.
        $times = array_filter($times, static fn(int $time):bool => $time > 0);
        return $times ? min($times) : null;
    }

    public function due(int $nowMs): array
    {
        $reasons = [];
        foreach ($this->deadlines as $name => $at) {
            if ($at <= $nowMs) { $reasons[$name] = true; }
        }
        foreach ($this->fills as $fill) {
            foreach (['before_fill','after_fill'] as $name) {
                if (isset($fill[$name]) && $fill[$name] <= $nowMs) { $reasons[$name] = true; }
            }
        }
        return array_keys($reasons);
    }

    public function consume(int $nowMs): array
    {
        $reasons = $this->due($nowMs);
        foreach ($reasons as $name) {
            if ($name === 'lower_candle') {
                // Skip elapsed intervals after a stall. Extra checks never shift this cadence.
                $this->deadlines[$name] += (1 + intdiv($nowMs - $this->deadlines[$name], $this->interval)) * $this->interval;
            } elseif ($name === 'partial') {
                $this->deadlines[$name] = $nowMs + self::MINUTE_MS;
            } else { unset($this->deadlines[$name]); }
        }
        foreach ($this->fills as $id => $fill) {
            foreach (['before_fill','after_fill'] as $name) {
                if (isset($fill[$name]) && $fill[$name] <= $nowMs) { unset($this->fills[$id][$name]); }
            }
        }
        return $reasons;
    }
}
