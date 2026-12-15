<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

/** A derived strategy and financial preparation must share one ledger authority. */
interface StrategyAccountingPort extends AccountingPort
{
    public function assertStrategyScope(StrategyLedger $ledger):void;
}
