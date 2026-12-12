<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;

/** Incomplete market-limit evidence: never treat missing constraints as zero. */
final class MarketRulesUnavailable extends RuntimeException
{
    public function __construct(public readonly array $rules,public readonly array $missing)
    {
        parent::__construct('Missing CCXT minimum: '.implode(', ',$missing));
    }
}
