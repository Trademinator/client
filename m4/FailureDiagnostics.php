<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Safe, actionable metadata for failures of public feeds and Server inference. */
final class FailureDiagnostics
{
    public static function describe(\Throwable $error, string $exchange, string $operation, string $transport): array
    {
        $reported = trim($error->getMessage());
        // CCXT can raise an exception whose entire message is just "cryptocom ".
        $uninformative = $reported === '' || strcasecmp($reported, $exchange) === 0;
        $details = [
            'message' => $uninformative
                ? 'Unclassified '.$exchange.' failure during '.$operation.' via '.$transport.'.'
                : $error->getMessage(),
            'exchange' => $exchange,
            'operation' => $operation,
            'transport' => $transport,
            'exception_class' => get_class($error),
            'exception_code' => $error->getCode(),
            // No raw response bodies, URLs, headers, or exception stack traces.
            'exception_file' => basename($error->getFile()),
            'exception_line' => $error->getLine(),
            'message_uninformative' => $uninformative,
        ];
        if ($error->getPrevious() !== null) {
            $details['previous_exception_class'] = get_class($error->getPrevious());
        }
        if ($error instanceof ServerRequestFailed) {
            $details['http_status'] = $error->status;
            if ($error->reason!==null) { $details['reason']=$error->reason; }
        }
        return $details;
    }
}
