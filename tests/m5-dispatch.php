<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M2\Runtime;

final class M5DispatchFixtureApi
{
    public array $sent = [];
    private ?array $request = null;
    private array $responses = [];
    public function __construct(private readonly \Closure $clock) {}
    private function start(string $id, string $kind, ?string $subscription = null): void
    {
        if ($this->request !== null) { throw new RuntimeException('Overlapping fixture requests.'); }
        $this->request = ['request_id' => $id, 'kind' => $kind, 'subscription' => $subscription, 'at_ms' => ($this->clock)()];
        $this->sent[] = $this->request;
    }
    public function markets(string $id): void { $this->start($id, 'catalog'); }
    public function risk(string $id): void { $this->start($id, 'risk'); }
    public function market(string $id, string $subscription): void { $this->start($id, 'market', $subscription); }
    public function pending(): int { return $this->request === null ? 0 : 1; }
    public function cancelAll(): void { $this->request = null; $this->responses = []; }
    public function respond(array $data): void
    {
        if ($this->request === null) { throw new RuntimeException('No fixture request.'); }
        $this->responses[] = ['request_id' => $this->request['request_id'], 'status' => 200, 'data' => $data, 'error' => null];
    }
    public function poll(?int $nowMs = null): array
    {
        $responses = $this->responses;
        if ($responses !== []) { $this->responses = []; $this->request = null; }
        return $responses;
    }
    public function marketRequests(): array
    {
        return array_values(array_filter($this->sent, static fn(array $row): bool => $row['kind'] === 'market'));
    }
}

final class M5DispatchFixtureOwner
{
    public bool $owned = true;
    public bool $available = true;
    public bool $pending = false;
    public bool $throwOwnership = false;
    public bool $throwReadiness = false;
    public bool $throwDispatch = false;
    public bool $throwPending = false;
    public array $symbols = ['ATOM/USD'];
    public array $observations = [];
    public function scheduleObservation(array $market, string $period, int $nextEvaluationMs): void
    {
        $this->observations[$market['id']] = [$period, $nextEvaluationMs];
    }
    public array $readiness = [];
    public array $dispatched = [];
    public array $invalidated = [];
    public ?\Closure $onReady = null;
    public function owns(array $market): bool
    {
        if ($this->throwOwnership) { throw new RuntimeException('Private fixture ownership failure.'); }
        return $this->owned && in_array($market['symbol'], $this->symbols, true);
    }
    public function ready(array $context): bool
    {
        $this->readiness[] = $context;
        if ($this->throwReadiness) { throw new RuntimeException('Private fixture readiness failure.'); }
        if ($this->onReady !== null) { ($this->onReady)(); }
        return $this->available;
    }
    public function dispatch(array $context): void
    {
        $this->dispatched[] = $context;
        if ($this->throwDispatch) { throw new RuntimeException('Private fixture launch failure.'); }
    }
    public function pending(array $market): bool
    {
        if ($this->throwPending) { throw new RuntimeException('Private fixture settlement failure.'); }
        return $this->pending;
    }
    public function invalidate(string $marketId): void { $this->invalidated[] = $marketId; }
}

final class M5DispatchFixture
{
    public const BASE = 1800000000000;
    public int $now = self::BASE;
    public Database $db;
    public Ledger $ledger;
    public Runtime $runtime;
    public M5DispatchFixtureApi $api;
    public string $account;
    public array $settings;
    public array $catalog;
    public array $events = [];
    public function __construct(?object $owner = null)
    {
        $this->db = new Database(':memory:');
        $this->ledger = new Ledger($this->db);
        $this->account = $this->ledger->createAccount('bitso', 'dispatch fixture', null, ['USD' => '1000']);
        $this->settings = ['enabled' => true, 'url' => 'https://fixture.invalid', 'token' => 'fixture-token',
            'timeout_ms' => 10000, 'catalog_interval_ms' => 600000, 'risk_interval_ms' => 600000,
            'checks_per_candle' => 3, 'min_request_interval_ms' => 600, 'retry_base_ms' => 1000, 'retry_max_ms' => 60000];
        $this->catalog = ['api_version' => 1, 'markets' => [
            ['subscription_id' => 'sub-1', 'active' => true, 'exchange' => ['class' => 'bitso', 'name' => 'Bitso'],
                'symbol' => 'ATOM/USD', 'period' => '1m', 'latest_signal_id' => null],
            ['subscription_id' => 'sub-2', 'active' => true, 'exchange' => ['class' => 'bitso', 'name' => 'Bitso'],
                'symbol' => 'XRP/USD', 'period' => '1m', 'latest_signal_id' => null],
        ]];
        $this->api = new M5DispatchFixtureApi(fn(): int => $this->now);
        $this->runtime = new Runtime($this->db, $this->settings, $this->api, fn(): int => $this->now,
            function (string $level, string $event, array $context, string $message): void {
                $this->events[] = ['level' => $level, 'event' => $event, 'context' => $context, 'message' => $message];
            }, $owner);
    }
    public function tick(int $offset): void { $this->now = self::BASE + $offset; $this->runtime->tick(); }
    public function ready(): void
    {
        $this->tick(0);
        $this->api->respond($this->catalog); $this->tick(1);
        $this->tick(600);
        $this->respondRisk(); $this->tick(601);
    }
    public function respondRisk(): void
    {
        $this->api->respond(['api_version' => 1, 'risk_factor' => '0.25', 'algorithm_version' => 'questionnaire-risk-v1', 'source' => 'default']);
    }
    public function activate(string $subscription = 'sub-1'): string
    {
        return $this->runtime->command('market-activate', ['account' => $this->account, 'subscription' => $subscription])['market']['id'];
    }
    public function status(string $id): array
    {
        foreach ($this->runtime->command('markets', [])['markets'] as $market) {
            if ($market['id'] === $id) { return $market; }
        }
        throw new RuntimeException('Fixture market missing.');
    }
    public function detail(): array
    {
        return ['api_version' => 1, 'market' => ['subscription_id' => 'sub-1', 'active' => true,
            'exchange' => ['class' => 'bitso', 'name' => 'Bitso'], 'symbol' => 'ATOM/USD', 'period' => '1m',
            'tick_size' => '0.01', 'settings' => ['max_order_quote' => '1000000'],
            'signal' => ['id' => 'fixture-signal', 'period' => '1m', 'model_id' => 'fixture-model', 'action' => 'buy',
                'reason' => 'supported', 'evidence_status' => 'supported', 'decision_at_ms' => $this->now - 60000,
                'recorded_at_ms' => $this->now - 1000, 'is_current_model' => true, 'is_fresh' => true,
                'expires_at_ms' => $this->now + 30000, 'confidence' => 0.8,
                'action_meaning' => 'supported_buy_by_outcome_action_matrix', 'reference_price' => '10.00',
                'reference_price_source' => 'closed_candle_close', 'prediction_input_basis' => 'completed_candle']]];
    }
    public function order(string $id, string $status = 'open'): array
    {
        $order = ['account_id' => $this->account, 'market_id' => $id, 'exchange_order_id' => 'fixture-order',
            'side' => 'BUY', 'quantity' => '1', 'filled_quantity' => '0', 'remaining_quantity' => '1',
            'price' => '10', 'status' => $status, 'occurred_at' => '2026-10-15T00:00:00Z'];
        $this->ledger->recordOrder($order);
        return $order;
    }
}

$checks = 0;
function dispatchCheck(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    ++$checks;
    echo 'PASS '.$message.PHP_EOL;
}

$f = new M5DispatchFixture(); $f->ready(); $id = $f->activate(); $f->tick(20000);
dispatchCheck(count($f->api->marketRequests()) === 1, 'no dispatcher preserves M2 Server polling');
$f->api->respond($f->detail()); $f->tick(20001);
dispatchCheck(count($f->runtime->opportunities()) === 1, 'M2-only signal validation remains available');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(16000);
dispatchCheck($owner->observations[$id] === ['1m', M5DispatchFixture::BASE+20000] && $owner->dispatched === [],
    'the observation timetable is available before the slot and never claims it');
$f->tick(20000);
$context = $owner->dispatched[0];
dispatchCheck(count($owner->dispatched) === 1 && $f->api->marketRequests() === [], 'one claimed slot has one execution owner and no M2 signal request');
dispatchCheck($context['market']['id'] === $id && $context['market']['account_id'] === $f->account
    && $context['market']['exchange'] === 'bitso' && $context['market']['symbol'] === 'ATOM/USD'
    && $context['market']['subscription_id'] === 'sub-1' && $context['subscription']['subscription_id'] === 'sub-1'
    && $context['period'] === '1m' && is_int($context['generation']), 'dispatch carries exact local selection and authenticated subscription period');
dispatchCheck($context['slot'] === ['at_ms' => M5DispatchFixture::BASE + 20000, 'deadline_ms' => M5DispatchFixture::BASE + 21000]
    && $context['next_evaluation_ms'] === M5DispatchFixture::BASE + 40000, 'next evaluation is distinct from the current claim deadline');
dispatchCheck($owner->readiness[0] === $context, 'readiness previews the complete context without consuming another slot');
$f->tick(20001); $f->tick(21000);
dispatchCheck(count($owner->dispatched) === 1 && $f->status($id)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 40000,
    'claimed evaluation cannot dispatch twice within its window');

$owner = new M5DispatchFixtureOwner(); $owner->owned = false;
$f = new M5DispatchFixture($owner); $f->ready(); $f->activate(); $f->tick(20000);
dispatchCheck($owner->dispatched === [] && count($f->api->marketRequests()) === 1, 'unowned markets retain M2-only polling');

$owner = new M5DispatchFixtureOwner(); $owner->available = false;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
dispatchCheck($owner->dispatched === [] && $f->api->marketRequests() === []
    && $f->status($id)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 20000, 'busy execution leaves its current slot unclaimed');
$owner->available = true; $f->tick(20500);
dispatchCheck(count($owner->dispatched) === 1 && $owner->dispatched[0]['slot']['at_ms'] === M5DispatchFixture::BASE + 20000,
    'a busy worker can accept the same slot before its deadline');

$owner = new M5DispatchFixtureOwner(); $owner->available = false;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
$missed = $f->status($id)['schedule']['missed_windows'];
$owner->available = true; $f->tick(21001);
dispatchCheck($owner->dispatched === [] && $f->status($id)['schedule']['missed_windows'] === $missed + 1,
    'an unclaimed expired window is discarded');
dispatchCheck(count($f->api->marketRequests())===1, 'Initial read-only intelligence can warm the cache between execution windows.');
$f->api->respond($f->detail());$f->tick(21002);
$f->tick(40000);
dispatchCheck(count($owner->dispatched) === 1 && $owner->dispatched[0]['slot']['at_ms'] === M5DispatchFixture::BASE + 40000,
    'recovery schedules the current evaluation without replaying missed work');
$f->tick(20000);
dispatchCheck(count($owner->dispatched) === 1, 'clock rollback cannot duplicate a consumed execution slot');

$owner = new M5DispatchFixtureOwner(); $owner->available = false;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000); $f->tick(20500);
$owner->available = true; $readiness = count($owner->readiness); $f->tick(20000);
dispatchCheck($owner->dispatched === [] && count($owner->readiness) === $readiness,
    'clock rollback blocks even an otherwise unclaimed live window');
$f->tick(20501);
dispatchCheck(count($owner->dispatched) === 1, 'execution resumes only after the observed clock high water');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $f->activate(); $f->tick(61000);
$context = $owner->dispatched[0];
dispatchCheck($context['slot']['at_ms'] === M5DispatchFixture::BASE + 59000
    && $context['slot']['deadline_ms'] === M5DispatchFixture::BASE + 61000
    && $context['next_evaluation_ms'] === M5DispatchFixture::BASE + 80000,
    'late final-candle dispatch keeps the inclusive claim deadline and next candle evaluation');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
$first = $owner->dispatched[0]; $invalidations = count($owner->invalidated);
$f->runtime->command('market-checks', ['market' => $id, 'checks' => 4]); $f->tick(30000);
$second = $owner->dispatched[1];
dispatchCheck($second['generation'] > $first['generation'] && $second['slot']['at_ms'] === M5DispatchFixture::BASE + 30000
    && $second['next_evaluation_ms'] === M5DispatchFixture::BASE + 45000, 'configured check count changes the sole scheduler and invalidates generation');
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'changing schedule checks revokes any in-flight dispatcher selection');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $invalidations = count($owner->invalidated);
$f->runtime->command('server-refresh', []); $f->tick(1200);
$catalog = $f->catalog; $catalog['markets'][0]['period'] = '5m'; $f->api->respond($catalog); $f->tick(1201);
$f->tick(1800); $f->respondRisk(); $f->tick(1801); $f->tick(100000);
dispatchCheck($owner->dispatched[0]['period'] === '5m' && $owner->dispatched[0]['subscription']['period'] === '5m'
    && $owner->dispatched[0]['slot']['at_ms'] === M5DispatchFixture::BASE + 100000
    && $owner->dispatched[0]['next_evaluation_ms'] === M5DispatchFixture::BASE + 200000,
    'a refreshed Server period controls both evaluation and expiry scheduling');
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'a catalog period change revokes the earlier worker context');

$owner = new M5DispatchFixtureOwner(); $owner->available = false;
$f = new M5DispatchFixture($owner); $f->ready(); $one = $f->activate(); $two = $f->activate('sub-2');
$firstId = strcmp($one, $two) < 0 ? $one : $two;
$owner->symbols = [$f->status($firstId)['symbol']]; $f->tick(20000);
dispatchCheck(count($owner->readiness) === 1 && count($f->api->marketRequests()) === 1
    && $f->api->marketRequests()[0]['subscription'] !== $f->status($firstId)['subscription_id'],
    'busy execution does not starve another market sharing the scheduler');
dispatchCheck($f->status($firstId)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 20000,
    'serving another market does not consume the busy market slot');

foreach (['throwOwnership', 'throwReadiness'] as $failure) {
    $owner = new M5DispatchFixtureOwner(); $owner->{$failure} = true;
    $f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
    dispatchCheck($owner->dispatched === [] && $f->api->marketRequests() === []
        && $f->status($id)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 20000,
        $failure.' preserves the unclaimed slot without fallback signal polling');
    dispatchCheck(!str_contains(json_encode($f->events, JSON_THROW_ON_ERROR), 'Private fixture'), $failure.' reports no raw exception text');
    $owner->{$failure} = false; $f->tick(20500);
    dispatchCheck(count($owner->dispatched) === 1, $failure.' can recover within the original live window');
}

$owner = new M5DispatchFixtureOwner(); $owner->throwDispatch = true;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000); $f->tick(20500);
dispatchCheck(count($owner->dispatched) === 1 && $f->api->marketRequests() === []
    && $f->status($id)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 40000,
    'failure after dispatch consumes the slot and never blindly retries its handoff');
dispatchCheck(!str_contains(json_encode($f->events, JSON_THROW_ON_ERROR), 'Private fixture'), 'dispatch launch diagnostics redact raw exception text');

$owner = new M5DispatchFixtureOwner(); $owner->pending = true;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate();
$owner->onReady = fn() => $f->runtime->command('market-stop', ['market' => $id]); $f->tick(20000);
dispatchCheck($owner->dispatched === [] && $f->api->marketRequests() === [] && $f->status($id)['state'] === 'STOPPING',
    'selection changes during readiness invalidate dispatch before claiming');

$owner = new M5DispatchFixtureOwner(); $owner->owned = false;
$f = new M5DispatchFixture($owner); $f->ready(); $f->activate(); $f->tick(20000);
$f->api->respond($f->detail()); $f->tick(20001);
dispatchCheck(count($f->runtime->opportunities()) === 1, 'unowned signal is available before execution ownership changes');
$owner->owned = true;
dispatchCheck($f->runtime->opportunities() === [], 'existing cached M2 intelligence cannot become an owned execution opportunity');
$f->tick(40000);
dispatchCheck(count($owner->dispatched) === 1 && count($f->api->marketRequests()) === 1
    && !isset($owner->dispatched[0]['detail']) && !isset($owner->dispatched[0]['signal']),
    'execution handoff carries scheduling context without cached signal evidence');

$owner = new M5DispatchFixtureOwner(); $owner->pending = true;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
$f->runtime->command('market-stop', ['market' => $id]);
dispatchCheck($f->status($id)['state'] === 'STOPPING' && $f->status($id)['subscription_active'],
    'an active or uncertain execution keeps a market STOPPING without an M3 open-order row');
$owner->owned = false; $f->tick(40000);
dispatchCheck($f->status($id)['state'] === 'STOPPING' && $f->status($id)['schedule'] === null
    && count($owner->dispatched) === 1 && $f->api->marketRequests() === [],
    'disabled ownership cannot settle pending execution or request new STOPPING intelligence');
$settings = $f->settings; $settings['enabled'] = false; $f->runtime->reconfigure($settings); $f->tick(60000);
dispatchCheck($f->status($id)['state'] === 'STOPPING', 'pending execution remains guarded when Server polling is disabled');
$owner->pending = false; $f->tick(60001);
dispatchCheck($f->status($id)['state'] === 'STOPPED', 'authoritative absence of both orders and execution releases STOPPING');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $order = $f->order($id);
$f->runtime->command('market-stop', ['market' => $id]); $f->tick(20000);
dispatchCheck($f->status($id)['state'] === 'STOPPING' && $owner->dispatched === [], 'M3 open orders still prevent settlement when the dispatcher has no pending work');
$f->ledger->recordOrder(array_replace($order, ['status' => 'cancelled'])); $f->tick(20001);
dispatchCheck($f->status($id)['state'] === 'STOPPED', 'authoritative M3 terminal status releases a market when execution is also clear');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->runtime->command('market-stop', ['market' => $id]);
$owner->pending = true; $f->tick(20000);
dispatchCheck($f->status($id)['state'] === 'STOPPING', 'recovered unresolved execution restores STOPPING after a previously stopped state');

$owner = new M5DispatchFixtureOwner(); $owner->throwPending = true;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->runtime->command('market-stop', ['market' => $id]); $f->tick(20000);
dispatchCheck($f->status($id)['state'] === 'STOPPING' && $f->api->marketRequests() === [], 'unavailable settlement evidence fails closed without losing STOPPING');
$owner->throwPending = false; $f->tick(20001);
dispatchCheck($f->status($id)['state'] === 'STOPPED', 'settlement guard recovery permits an independently empty market to stop');

$owner = new M5DispatchFixtureOwner(); $owner->pending = true;
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate();
$f->runtime->command('server-refresh', []); $f->tick(1200);
$invalidations = count($owner->invalidated);
$catalog = $f->catalog; array_shift($catalog['markets']); $f->api->respond($catalog); $f->tick(1201);
dispatchCheck($f->status($id)['state'] === 'STOPPING' && $f->status($id)['schedule'] === null
    && $owner->dispatched === [] && $f->api->marketRequests() === [], 'subscription revocation stops intelligence while preserving pending execution evidence');
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'an inactive or missing subscription revokes its in-flight worker lease');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
$invalidations = count($owner->invalidated); $f->tick(700001);
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id
    && $f->status($id)['state'] === 'ACTIVE', 'expired catalog context revokes work even without a due market dispatch');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $settings = $f->settings; $settings['risk_interval_ms'] = 30000;
$f->runtime->reconfigure($settings); $f->ready(); $id = $f->activate(); $f->tick(20000);
$invalidations = count($owner->invalidated); $f->tick(40602);
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'expired risk context revokes work before another request completes');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate(); $f->tick(20000);
$invalidations = count($owner->invalidated); $f->tick(19000);
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'observed clock rollback revokes an in-flight execution context');
$invalidations = count($owner->invalidated); $f->runtime->reconfigure($f->settings);
dispatchCheck(count($owner->invalidated) > $invalidations && end($owner->invalidated) === $id,
    'Server reconfiguration revokes work before clearing the old catalog');

$minimal = new class {
    public function owns(array $market): bool { return true; }
    public function ready(array $context): bool { return true; }
    public function dispatch(array $context): void {}
    public function pending(array $market): bool { return false; }
};
$f = new M5DispatchFixture($minimal); $f->ready(); $id = $f->activate(); $f->tick(20000);
dispatchCheck($f->api->marketRequests() === [] && $f->status($id)['schedule']['next_check_at_ms'] === M5DispatchFixture::BASE + 40000,
    'legacy minimal dispatch fixtures do not require the optional invalidation callback');

$owner = new M5DispatchFixtureOwner();
$f = new M5DispatchFixture($owner); $f->ready(); $id = $f->activate();
$f->now=M5DispatchFixture::BASE+1200;$before=$f->status($id)['schedule'];$f->tick(1200);$f->api->respond($f->detail());$f->tick(1201);
dispatchCheck($owner->dispatched===[] && $f->runtime->opportunities()===[] && $f->status($id)['schedule']===$before,
    'Startup intelligence for an owned market cannot dispatch or expose an execution opportunity.');
$f->tick(3300);$f->runtime->command('intelligence-refresh',['market'=>$id]);$f->tick(3301);
$f->api->respond($f->detail());$f->tick(3302);
dispatchCheck($owner->dispatched===[] && $f->status($id)['schedule']===$before, 'Manual intelligence refresh cannot evaluate managed orders or alter the timetable.');
$f->tick(20000);
dispatchCheck(count($owner->dispatched)===1 && $owner->dispatched[0]['slot']['at_ms']===M5DispatchFixture::BASE+20000,
    'Owned execution still reaches its original scheduled slot after manual intelligence refresh.');

echo json_encode(['suite' => 'm5-dispatch', 'status' => 'passed', 'checks' => $checks,
    'network_requests' => 0, 'exchange_orders_submitted' => 0, 'exchange_orders_cancelled' => 0], JSON_THROW_ON_ERROR).PHP_EOL;
