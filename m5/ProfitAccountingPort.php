<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** The production accounting bridge supplies the complete normalized calculation. */
interface ProfitAccountingPort extends AccountingPort
{
    public function sellDecision(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase): array;
}
