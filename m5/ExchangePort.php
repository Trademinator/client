<?php

declare(strict_types=1);

namespace Trademinator\Client\M5;

/**
 * Exchange-specific adapter contract. M5.1 deliberately ships no real adapter.
 *
 * Responses must be authoritative normalized snapshots with:
 * client_order_id, exchange_order_id, symbol, side, price, quantity, filled,
 * status (open|partially_filled|filled|cancelled|rejected|expired).
 * A null response or an exception means that the outcome is UNKNOWN, not failed.
 *
 * Implementations MUST support reliable client-order-ID lookup, including after
 * process restart, before live write capability can be enabled.
 */
interface ExchangePort
{
    public function submit(array $intent): ?array;
    public function find(array $intent): ?array;
    public function cancel(array $intent): ?array;
}
