<?php

declare(strict_types=1);

require_once __DIR__.'/../m1/Ledger.php';
require_once __DIR__.'/../m4/Decimal.php';
require_once __DIR__.'/../m5/ExchangePort.php';
require_once __DIR__.'/../m5/Authorization.php';
require_once __DIR__.'/../m5/Journal.php';
require_once __DIR__.'/../m5/Execution.php';

use Trademinator\Client\M5\Authorization;
use Trademinator\Client\M5\ExchangePort;
use Trademinator\Client\M5\Execution;
use Trademinator\Client\M5\Journal;

final class M5FakeExchange implements ExchangePort
{
    public int $submissions = 0;
    public int $cancellations = 0;
    public int $lookups = 0;
    public bool $lostSubmit = false;
    public bool $lostCancel = false;
    public bool $invalidAck = false;
    public bool $lookupHidden = false;
    public array $orders = [];

    public function submit(array $intent): ?array
    {
        ++$this->submissions;
        $order = [
            'client_order_id' => $intent['client_order_id'],
            'exchange_order_id' => 'fake-'.$this->submissions,
            'symbol' => $intent['symbol'], 'side' => $intent['side'],
            'price' => $intent['price'], 'quantity' => $intent['quantity'],
            'filled' => '0', 'status' => 'open',
        ];
        $this->orders[$intent['client_order_id']] = $order;
        if ($this->lostSubmit) { $this->lostSubmit = false; throw new RuntimeException('Response lost after exchange acceptance.'); }
        if ($this->invalidAck) { $this->invalidAck = false; $order['client_order_id'] = 'someone-elses-order'; }
        return $order;
    }

    public function find(array $intent): ?array
    {
        ++$this->lookups;
        return $this->lookupHidden ? null : ($this->orders[$intent['client_order_id']] ?? null);
    }

    public function cancel(array $intent): ?array
    {
        ++$this->cancellations;
        $id = $intent['client_order_id'];
        $this->orders[$id]['status'] = 'cancelled';
        if ($this->lostCancel) { $this->lostCancel = false; throw new RuntimeException('Cancel response lost.'); }
        return $this->orders[$id];
    }
}

function m5Check(bool $valid, string $label): void
{
    if (!$valid) { throw new RuntimeException('M5.1 FAIL: '.$label); }
    echo "PASS ".$label.PHP_EOL;
}

function m5Fails(callable $action, string $label): void
{
    try { $action(); }
    catch (Throwable) { echo "PASS ".$label.PHP_EOL; return; }
    throw new RuntimeException('M5.1 FAIL: '.$label);
}

$path = sys_get_temp_dir().'/tm-m5-'.bin2hex(random_bytes(8));
$time = 2000000;
$clock = static function () use (&$time): int { return $time; };
$journal = new Journal($path);
$exchange = new M5FakeExchange();
$intent = static function (string $key, string $role='main', ?string $parent=null, string $symbol='XRP/USD', string $side='buy', string $price='2', int $expires=0) use (&$time): array {
    return [
        'idempotency_key'=>$key, 'account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>$symbol,
        'side'=>$side, 'role'=>$role, 'parent_key'=>$parent, 'price'=>$price, 'quantity'=>'5',
        'valid_until_ms'=>$expires ?: $time+10000,
    ];
};
$off = new Execution($journal, $exchange, clock:$clock);
$main = $off->plan($intent('main-1'));
m5Check($main['status'] === 'ready', 'Main persisted as ready');
m5Fails(static fn() => $off->submit('main-1'), 'Live write blocked by default');
m5Check($exchange->submissions === 0, 'No exchange submission while disabled');
$policy = new Authorization([
    'enabled'=>true, 'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS',
    'scopes'=>[
        ['account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>'XRP/USD'],
        ['account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>'ETH/USD'],
        ['account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>'BTC/USD'],
        ['account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>'LTC/USD'],
        ['account_id'=>'account-1', 'exchange'=>'bitso', 'symbol'=>'SOL/USD'],
    ],
]);
$service = new Execution($journal, $exchange, $policy, $clock);
m5Check($service->plan($intent('main-1'))['client_order_id'] === $main['client_order_id'], 'Same intent reuses stable client order ID');
m5Fails(static fn() => $service->plan($intent('main-1', price:'3')), 'Idempotency-key collision rejected');
$backup = $service->plan($intent('backup-1', 'backup', 'main-1', price:'1.8'));
m5Check($backup['status'] === 'waiting_main', 'Backup awaits verified Main fill');
m5Fails(static fn() => $service->plan($intent('backup-bad', 'backup', 'main-1', price:'2.1')), 'Unfavourable Backup price rejected');
m5Fails(static fn() => $service->plan($intent('second-main')), 'Second active Main blocked');
m5Check($service->submit('backup-1')['status'] === 'waiting_main', 'Backup cannot transmit early');
m5Check($exchange->submissions === 0, 'No premature Backup exchange call');
$sent = $service->submit('main-1');
m5Check($sent['status'] === 'open' && $exchange->submissions === 1, 'Main accepted once');
$service->submit('main-1');
m5Check($exchange->submissions === 1, 'Repeated submit is idempotent');
$exchange->orders[$sent['client_order_id']]['status'] = 'partially_filled';
$exchange->orders[$sent['client_order_id']]['filled'] = '2';
m5Check($service->reconcile('main-1')['status'] === 'partially_filled', 'Partial fill stays open');
m5Check($journal->get('backup-1')['status'] === 'waiting_main', 'Partial Main cannot activate Backup');
$exchange->orders[$sent['client_order_id']]['filled'] = '5';
$exchange->orders[$sent['client_order_id']]['status'] = 'filled';
m5Check($service->reconcile('main-1')['status'] === 'filled', 'Authoritative full fill recorded');
m5Check($journal->get('backup-1')['status'] === 'ready', 'Main fill unlocks Backup');
$backSent = $service->submit('backup-1');
m5Check($backSent['status'] === 'open' && $exchange->submissions === 2, 'Backup submitted only after Main fill');
m5Fails(static fn() => $service->plan($intent('third-main')), 'Open Backup blocks another Main');
$exchange->orders[$backSent['client_order_id']]['status'] = 'cancelled';
m5Check($service->reconcile('backup-1')['status'] === 'cancelled', 'Backup terminal cancellation verified');

$exchange->lostSubmit = true;
$unreliable = $service->plan($intent('uncertain-1', symbol:'ETH/USD'));
m5Check($service->submit('uncertain-1')['status'] === 'unknown', 'Lost submit ACK produces unknown state');
$calls = $exchange->submissions;
$service->submit('uncertain-1');
m5Check($exchange->submissions === $calls, 'Unknown submit never retransmitted');
$exchange->lookupHidden = true;
m5Check($service->reconcile('uncertain-1')['status'] === 'unknown', 'Order absence is not a rejection');
m5Fails(static fn() => $service->plan($intent('unsafe-second', symbol:'ETH/USD')), 'Unknown submission blocks its market');
$exchange->lookupHidden = false;
m5Check($service->reconcile('uncertain-1')['status'] === 'open', 'Client order ID resolves unknown submission');
m5Check($journal->get('uncertain-1')['exchange_order_id'] !== null, 'Exchange ID captured durably');

$exchange->lostCancel = true;
m5Check($service->cancel('uncertain-1')['status'] === 'cancel_unknown', 'Lost cancel ACK remains uncertain');
$cancels = $exchange->cancellations;
$service->cancel('uncertain-1');
m5Check($exchange->cancellations === $cancels, 'Uncertain cancellation not repeated blindly');
$exchange->orders[$unreliable['client_order_id']]['status'] = 'open';
m5Check($service->reconcile('uncertain-1')['status'] === 'cancel_unknown', 'Open readback cannot clear cancellation ambiguity');
$exchange->orders[$unreliable['client_order_id']]['status'] = 'cancelled';
m5Check($service->reconcile('uncertain-1')['status'] === 'cancelled', 'Cancel verified on read-only lookup');

$exchange->invalidAck = true;
$bad = $service->plan($intent('mismatch-1', symbol:'BTC/USD'));
m5Check($service->submit('mismatch-1')['status'] === 'unknown', 'Mismatched exchange ACK never trusted');
m5Check($service->reconcile('mismatch-1')['status'] === 'open', 'Valid later lookup recovers bad ACK');
$exchange->orders[$bad['client_order_id']]['filled'] = '3';
$exchange->orders[$bad['client_order_id']]['status'] = 'partially_filled';
m5Check($service->reconcile('mismatch-1')['filled'] === '3', 'Cumulative fill persisted');
$exchange->orders[$bad['client_order_id']]['filled'] = '2';
m5Check($service->reconcile('mismatch-1')['status'] === 'unknown', 'Decreasing cumulative fill fails closed');
$exchange->orders[$bad['client_order_id']]['filled'] = '3';
m5Check($service->reconcile('mismatch-1')['status'] === 'partially_filled', 'Fresh monotonic snapshot recovers uncertainty');
$exchange->orders[$bad['client_order_id']]['status'] = 'cancelled';
m5Check($service->reconcile('mismatch-1')['status'] === 'cancelled', 'Partial then cancel is preserved');

$time += 100;
$expiring = $service->plan($intent('short-lived',symbol:'LTC/USD',expires:$time+10));
m5Check($expiring['status'] === 'ready', 'Expiring order planned without exchange transport');
$time += 11;
m5Check($service->submit('short-lived')['status'] === 'expired', 'Expired intent never transmits');
m5Check($exchange->submissions === $calls + 1, 'No additional exchange writes for expired intent');
$time -= 11;
$local = $service->plan($intent('local-cancel', symbol:'LTC/USD'));
m5Check($service->cancel('local-cancel')['status'] === 'cancelled', 'Unsent local intent can be cancelled');

$restartIntent = $service->plan($intent('restart-unknown', symbol:'SOL/USD'));
$exchange->lostSubmit = true;
m5Check($service->submit('restart-unknown')['status'] === 'unknown', 'Pending submission survives lost ACK');
$sentBeforeRestart = $exchange->submissions;
$reopened = new Journal($path);
$resumed = new Execution($reopened, $exchange, clock:$clock);
m5Check($reopened->get('main-1')['status'] === 'filled', 'Journal survives process reconstruction');
m5Check(($resumed->recover()['restart-unknown'] ?? null) === 'open', 'Restart recovers uncertain submission by read-only lookup');
m5Check($exchange->submissions === $sentBeforeRestart, 'Recovery never retransmits a submission');
$exchange->orders[$restartIntent['client_order_id']]['status'] = 'cancelled';
m5Check(($resumed->recover()['restart-unknown'] ?? null) === 'cancelled', 'Recovery observes authoritative terminal status');
m5Check($resumed->recover() === [], 'Terminal orders no longer require recovery');
m5Check(count($reopened->events('main-1')) >= 3, 'Append-only lifecycle audit exists');
m5Check(is_file($path.'/live-orders.sqlite') && !is_file($path.'/paper.sqlite'), 'Live state is isolated from paper state');

echo "M5.1 offline acceptance passed. No real exchange transport exists.\n";
