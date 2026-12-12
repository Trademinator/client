<?php

declare(strict_types=1);

namespace Trademinator\Client\M5;

use Closure;
use Throwable;
use RuntimeException;

/**
 * M5.1 dormant transport coordinator: no CLI/daemon wiring or real exchange
 * adapter is supplied. All write paths require explicit per-market permission.
 */
final class Execution
{
    private readonly Authorization $authorization;
    private readonly Closure $clock;

    public function __construct(
        private readonly Journal $journal,
        private readonly ExchangePort $exchange,
        ?Authorization $authorization = null,
        ?Closure $clock = null,
    ) {
        $this->authorization = $authorization ?? new Authorization();
        $this->clock = $clock ?? static fn(): int => (int) floor(microtime(true) * 1000);
    }

    private function now(): int { return ($this->clock)(); }

    public function plan(array $intent): array
    {
        return $this->journal->reserve($intent, $this->now());
    }

    private static function payload(array $row): array
    {
        return [
            ...$row['intent'],
            'client_order_id' => $row['client_order_id'],
            'exchange_order_id' => $row['exchange_order_id'],
        ];
    }

    /**
     * Exactly one attempt for a reserved order. A failed/unknown attempt is
     * reconciled by client_order_id; it is NEVER blindly sent again.
     */
    public function submit(string $key): array
    {
        $row = $this->journal->get($key);
        if ($row['status'] !== 'ready') { return $row; }
        $this->authorization->requireWrite($row['intent']);
        $now = $this->now();
        if ($row['intent']['valid_until_ms'] <= $now) {
            return $this->journal->transition($key, ['ready'], 'expired', 'intent_expired', $now)
                ?? $this->journal->get($key);
        }
        $claimed = $this->journal->transition($key, ['ready'], 'submitting', 'exchange_submit_started', $now);
        if ($claimed === null) { return $this->journal->get($key); }
        try { $snapshot = $this->exchange->submit(self::payload($claimed)); }
        catch (Throwable) { return $this->journal->uncertain($key, 'submit_transport_uncertain', $this->now()); }
        if ($snapshot === null) { return $this->journal->uncertain($key, 'submit_response_missing', $this->now()); }
        try { return $this->journal->observe($key, $snapshot, $this->now()); }
        catch (Throwable) { return $this->journal->uncertain($key, 'submit_ack_unverified', $this->now()); }
    }

    /**
     * Cancellation itself may be uncertain. Never infer cancellation from
     * timeouts, open-order-list absence, or a failed cancel request.
     */
    public function cancel(string $key): array
    {
        $row = $this->journal->get($key);
        if (in_array($row['status'], ['ready', 'waiting_main'], true)) {
            return $this->journal->transition($key, [$row['status']], 'cancelled', 'local_intent_cancelled', $this->now())
                ?? $this->journal->get($key);
        }
        if (!in_array($row['status'], ['open', 'partially_filled'], true)) { return $row; }
        $this->authorization->requireWrite($row['intent']);
        $claimed = $this->journal->transition($key, ['open', 'partially_filled'], 'cancelling', 'exchange_cancel_started', $this->now());
        if ($claimed === null) { return $this->journal->get($key); }
        try { $snapshot = $this->exchange->cancel(self::payload($claimed)); }
        catch (Throwable) { return $this->journal->uncertain($key, 'cancel_transport_uncertain', $this->now()); }
        if ($snapshot === null) { return $this->journal->uncertain($key, 'cancel_response_missing', $this->now()); }
        try { return $this->journal->observe($key, $snapshot, $this->now()); }
        catch (Throwable) { return $this->journal->uncertain($key, 'cancel_ack_unverified', $this->now()); }
    }

    /** Read-only exchange verification; never retries submit or cancel. */
    public function reconcile(string $key): array
    {
        $row = $this->journal->get($key);
        if (!in_array($row['status'], ['submitting', 'unknown', 'open', 'partially_filled', 'cancelling', 'cancel_unknown'], true)) {
            return $row;
        }
        try { $snapshot = $this->exchange->find(self::payload($row)); }
        catch (Throwable) { return $this->journal->uncertain($key, 'lookup_transport_uncertain', $this->now()); }
        if ($snapshot === null) { return $this->journal->uncertain($key, 'lookup_unverified', $this->now()); }
        try { return $this->journal->observe($key, $snapshot, $this->now()); }
        catch (Throwable) { return $this->journal->uncertain($key, 'lookup_snapshot_unverified', $this->now()); }
    }

    /** Restart-safe recovery never creates an order or retries a cancellation. */
    public function recover(): array
    {
        $states = [];
        foreach ($this->journal->recoverable() as $key) {
            $states[$key] = $this->reconcile($key)['status'];
        }
        return $states;
    }
}
