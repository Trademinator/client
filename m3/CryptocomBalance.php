<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use Throwable;

/** Compare complete spot units only. Valuation changes are not wallet movements. */
final class CryptocomBalance
{
    /**
     * With zero positions, CCXT Pro emits info only. This identifies repeated
     * observations, never a ledger balance. Cached per-asset rows fail closed.
     */
    public static function emptyFingerprint(mixed $payload): ?string
    {
        if (!is_array($payload) || array_keys($payload) !== ['info']
            || !is_array($payload['info']) || array_keys($payload['info']) !== [0]) { return null; }
        $account = $payload['info'][0];
        if (!is_array($account) || ($account['position_balances'] ?? null) !== []
            || !empty($account['is_liquidating']) || !empty($account['has_risk'])
            || !empty($account['debt'])) { return null; }
        try {
            if (array_key_exists('total_borrow', $account) && Numbers::decimal($account['total_borrow']) !== '0') {
                return null;
            }
            // Ignore only publication times. Changed account fields require a new check.
            unset($account['timestamp'], $account['update_time'], $account['update_time_ns']);
            ksort($account);
            return hash('sha256', json_encode($account, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        } catch (Throwable) {
            return null;
        }
    }

    public static function units(mixed $payload): ?array
    {
        try {
            if (!is_array($payload) || !is_array($payload['info'] ?? null)
                || array_keys($payload['info']) !== [0] || !empty($payload['debt'])) { return null; }
            $account = $payload['info'][0];
            $positions = $account['position_balances'] ?? null;
            if (!is_array($positions) || !$positions || !array_is_list($positions)
                || !empty($account['is_liquidating']) || !empty($account['has_risk'])
                || Numbers::decimal($account['total_borrow'] ?? '0') !== '0') { return null; }
            // CCXT can retain currency rows between messages. Never compare a
            // partial raw update as if its cached unified fields were a full update.
            $units = Normalize::balances($payload);
            foreach (['total','free','used'] as $field) {
                if (!is_array($payload[$field] ?? null) || count($payload[$field]) !== count($positions)) { return null; }
            }
            $seen = [];
            foreach ($positions as $position) {
                $asset = Normalize::currency($position['instrument_name'] ?? null);
                if (isset($seen[$asset]) || !isset($units[$asset])) { return null; }
                $seen[$asset] = true;
                foreach (['quantity'=>'total','reserved_qty'=>'used'] as $raw=>$field) {
                    $amount = $position[$raw] ?? null;
                    if ((!is_string($amount) && !is_int($amount))
                        || Numbers::decimal($amount) !== $units[$asset][$field]) { return null; }
                }
            }
            return $units;
        } catch (Throwable) {
            return null;
        }
    }
}
