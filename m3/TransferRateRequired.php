<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

final class TransferRateRequired extends \RuntimeException
{
    public function __construct(public readonly string $receiver)
    {
        parent::__construct('Transfer quote currencies differ; an audited historical conversion is required.');
    }
}
