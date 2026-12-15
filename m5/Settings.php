<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use InvalidArgumentException;
use Throwable;

/** Explicit local selection. Reviewed execution qualification is never configuration. */
final class Settings
{
    public static function validate(?array $values = null): array
    {
        $values ??= [];
        if (array_diff(array_keys($values), ['enabled', 'acknowledgement', 'scopes']) !== []) {
            throw new InvalidArgumentException('Unknown live_execution field. Qualification cannot be supplied in configuration.');
        }
        $enabled = array_key_exists('enabled', $values) ? $values['enabled'] : false;
        $acknowledgement = $values['acknowledgement'] ?? null;
        $scopes = array_key_exists('scopes', $values) ? $values['scopes'] : [];
        if (!is_bool($enabled)) { throw new InvalidArgumentException('live_execution.enabled must be a boolean.'); }
        if ($acknowledgement !== null && $acknowledgement !== 'I_AUTHORIZE_LIVE_ORDERS') {
            throw new InvalidArgumentException('Invalid live_execution acknowledgement.');
        }
        if (!is_array($scopes) || !array_is_list($scopes) || count($scopes) > 32) {
            throw new InvalidArgumentException('live_execution.scopes must contain at most 32 exact account and market selections.');
        }
        $normalized = []; $seen = [];
        foreach ($scopes as $scope) {
            if (!is_array($scope) || array_diff(array_keys($scope), ['account_id', 'exchange', 'symbol']) !== []) {
                throw new InvalidArgumentException('Each live_execution scope requires only account_id, exchange and symbol.');
            }
            try { $scope = Journal::market($scope); }
            catch (Throwable) { throw new InvalidArgumentException('Invalid exact live_execution account or market scope.'); }
            $key = $scope['account_id']."\0".$scope['exchange']."\0".$scope['symbol'];
            if (isset($seen[$key])) { throw new InvalidArgumentException('Duplicate live_execution scope.'); }
            $seen[$key] = true; $normalized[] = $scope;
        }
        if ($enabled && ($acknowledgement !== 'I_AUTHORIZE_LIVE_ORDERS' || $normalized === [])) {
            throw new InvalidArgumentException('Enabling live_execution requires explicit acknowledgement and at least one exact scope.');
        }
        return ['enabled' => $enabled, 'acknowledgement' => $acknowledgement, 'scopes' => $normalized];
    }
}
