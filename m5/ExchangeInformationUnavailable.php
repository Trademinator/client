<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;

/** No usable fee/rule evidence: block new exchange orders, not safe cancellation or accounting. */
final class ExchangeInformationUnavailable extends RuntimeException
{
    public function __construct(public readonly array $context)
    {
        parent::__construct('Exchange trading blocked: '.$context['reason'].'. '.$context['action']);
    }
}
