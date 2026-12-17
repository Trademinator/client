<?php
declare(strict_types=1);

require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M2\CommercialState;

$now = time();
$state = ['protocol_version'=>1, 'checked_at'=>gmdate('c', $now), 'fallback_required'=>true,
    'live_disclosures_current'=>true, 'markets'=>[[
        'id'=>'test', 'exchange'=>'bitso', 'symbol'=>'XRP/USD', 'state'=>'active',
        'owned_by_this_instance'=>true, 'paid'=>true, 'paid_until'=>gmdate('c', $now+60),
        'renewal_enabled'=>false, 'free_fallback'=>true,
        'permissions'=>['live_trading'=>true,'paper_trading'=>true,'intelligence'=>true],
    ]]];
$check = static function (string $permission, bool $expected, int $delay=0) use (&$state, $now): void {
    if (CommercialState::permits($state, 'bitso', 'XRP/USD', $permission, $now+$delay) !== $expected) {
        throw new RuntimeException('Unexpected permission for '.$permission);
    }
};
$check('live_trading', true);
$check('live_trading', false, 60);
$state['markets'][0]['paid'] = false;
$check('paper_trading', false);
$check('intelligence', false);
$state['fallback_required'] = false;
$check('paper_trading', true);
$check('live_trading', false);
$check('intelligence', false, 120);
$state['markets'][0]['owned_by_this_instance'] = false;
$check('intelligence', false);
echo "PASS 8 COM9 permission checks\n";
