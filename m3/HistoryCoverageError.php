<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

/** Public range metadata only. Never contains account identities or financial amounts. */
final class HistoryCoverageError extends \RuntimeException
{
    public readonly array $diagnostic;

    public function __construct(int $requestedSince, int $supportedSince, int $until)
    {
        $this->diagnostic = [
            'reason' => 'history_retention_limit',
            'history_coverage_complete' => false,
            'requested_since_ms' => $requestedSince,
            'earliest_supported_since_ms' => $supportedSince,
            'capture_until_ms' => $until,
            'retention_policy' => 'conservative_180_days_within_published_six_months',
        ];
        parent::__construct('Crypto.com history starts before the supported retention boundary. '
            .'Older records require exchange support or an established accounting baseline. '
            .'The Client has not moved the requested boundary.');
    }
}
