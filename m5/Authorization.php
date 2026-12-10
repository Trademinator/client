<?php

declare(strict_types=1);

namespace Trademinator\Client\M5;

use RuntimeException;

/** Explicit, per-account and per-market permission; defaults to fail-closed. */
final class Authorization
{
    public function __construct(private readonly array $policy = []) {}

    public function requireWrite(array $intent): void
    {
        if (($this->policy['enabled'] ?? null) !== true
            || ($this->policy['acknowledgement'] ?? null) !== 'I_AUTHORIZE_LIVE_ORDERS') {
            throw new RuntimeException('M5 live execution is disabled. No exchange write was attempted.');
        }
        foreach ($this->policy['scopes'] ?? [] as $scope) {
            if (is_array($scope)
                && ($scope['account_id'] ?? null) === $intent['account_id']
                && ($scope['exchange'] ?? null) === $intent['exchange']
                && ($scope['symbol'] ?? null) === $intent['symbol']) {
                return;
            }
        }
        throw new RuntimeException('M5 live execution is not authorized for this account and exact market.');
    }
}
