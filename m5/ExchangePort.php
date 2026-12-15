<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** All production implementations use CCXT unified spot methods only. */
interface ExchangePort
{
    /** Read-only capability check, including account-specific fee and market rules. */
    public function rules(array $market): array;
    /** Exchange IDs only; never synthesize an order identity. */
    public function openOrders(array $market): array;
    public function order(array $market, string $exchangeId): array;
    public function cancel(array $market, string $exchangeId): void;
    /** Invoke the financial/expiry guard after all reads and immediately before the exchange write. */
    public function submit(array $market, array $order, ?\Closure $beforeWrite = null): array;
    /** Complete normalized account free/used/total balances. */
    public function balances(array $market): array;
}
