<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

/** Another preparation/evaluation owns the ledger; the caller must defer without invalidating it. */
final class FinancialPreparationBusy extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another financial preparation or evaluation owns this client ledger.');
    }
}
