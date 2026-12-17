<?php
declare(strict_types=1);

require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M2\CommercialState;

$now = time();
$state = ['protocol_version'=>1, 'checked_at'=>gmdate('c', $now), 'markets'=>[[
    'id'=>'test', 'exchange'=>'bitso', 'symbol'=>'XRP/USD', 'state'=>'active',
    'owned_by_this_instance'=>true, 'paid'=>true, 'paid_until'=>gmdate('c', $now+60),
    'renewal_enabled'=>true, 'permissions'=>['live_trading'=>true,'paper_trading'=>true,'intelligence'=>true],
]]];
foreach ([null, false, 'true', 1, true] as $accepted) {
    if ($accepted !== null) { $state['live_disclosures_current'] = $accepted; }
    foreach (['live_trading','paper_trading','intelligence'] as $permission) {
        $expected = $permission !== 'live_trading' || $accepted === true;
        if (CommercialState::permits($state, 'bitso', 'XRP/USD', $permission, $now) !== $expected) {
            throw new RuntimeException('Incorrect disclosure policy for '.$permission);
        }
    }
}
$state['markets'][0]['permissions']['live_trading'] = false;
if (CommercialState::permits($state, 'bitso', 'XRP/USD', 'live_trading', $now)) {
    throw new RuntimeException('Disclosure acceptance cannot grant trading authority.');
}
echo "PASS 16 disclosure checks\n";
