<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** M3 is the financial authority; a market cycle consumes only verified evidence. */
interface AccountingPort
{
    /** Own shared M3/M5 financial preparation through the complete evaluation or recovery. */
    public function withOwnership(array $market, callable $work): mixed;
    /** Full account reconciliation after cancellation, with actual terminal IDs and fills. */
    public function reconcile(array $market,array $exchangeIds,int $afterMs): array;
    /** Mark the authoritative ledger unverified before any possible exchange write. */
    public function invalidate(array $market): void;
    /** Confirm the financial revision used by the current evaluation has not changed. */
    public function assertCurrent(array $market): void;
    /** Returns the profitable SELL capacity; reserved base is deducted using Comptability LIFO. */
    public function sellCapacity(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase): string;
}
