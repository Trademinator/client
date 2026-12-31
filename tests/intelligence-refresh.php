<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M2\Runtime;

final class RefreshFixtureApi
{
    public array $sent = [];
    private ?array $request = null;
    private array $responses = [];
    public function __construct(private readonly \Closure $clock) {}
    private function start(string $id, string $kind, ?string $subscription = null): void
    {
        if ($this->request !== null) { throw new RuntimeException('Runtime queued overlapping requests.'); }
        $this->request = ['request_id' => $id, 'kind' => $kind, 'subscription' => $subscription, 'at' => ($this->clock)()];
        $this->sent[] = $this->request;
    }
    public function markets(string $id): void { $this->start($id, 'catalog'); }
    public function risk(string $id): void { $this->start($id, 'risk'); }
    public function market(string $id, string $subscription): void { $this->start($id, 'market', $subscription); }
    public function pending(): int { return $this->request === null ? 0 : 1; }
    public function cancelAll(): void { $this->request = null; $this->responses = []; }
    public function current(): ?array { return $this->request; }
    public function respond(?array $data, int $status = 200, ?string $code = null, int $retryMs = 0): void
    {
        if ($this->request === null) { throw new RuntimeException('No fixture request is pending.'); }
        $this->responses[] = ['request_id' => $this->request['request_id'], 'status' => $status,
            'data' => $data, 'error' => $status === 200 ? null : 'http_'.$status,
            'error_code' => $code, 'retry_after_ms' => $retryMs];
    }
    public function poll(?int $nowMs = null): array
    {
        $result = $this->responses;
        if ($result !== []) { $this->request = null; $this->responses = []; }
        return $result;
    }
}

final class RefreshFixture
{
    public const BASE = 1800000000000;
    public int $now = self::BASE;
    public Database $db;
    public Ledger $ledger;
    public RefreshFixtureApi $api;
    public Runtime $runtime;
    public string $account;
    public array $catalog;
    public array $settings;
    public function __construct()
    {
        $this->db = new Database(':memory:');
        $this->ledger = new Ledger($this->db);
        $this->account = $this->ledger->createAccount('bitso', 'M2 fixture', null, ['USD' => '1000']);
        $this->settings = ['enabled' => true, 'url' => 'https://fixture.invalid', 'token' => 'fixture-secret',
            'timeout_ms' => 10000, 'catalog_interval_ms' => 60000, 'risk_interval_ms' => 60000,
            'checks_per_candle' => 3, 'min_request_interval_ms' => 600, 'retry_base_ms' => 1000, 'retry_max_ms' => 60000];
        $this->catalog = ['api_version' => 1, 'markets' => [
            $this->subscription('sub-1', 'ATOM/USD'), $this->subscription('sub-2', 'XRP/USD'),
            $this->subscription('sub-inactive', 'BTC/USD', false),
        ]];
        $this->api = new RefreshFixtureApi(fn(): int => $this->now);
        $this->runtime = new Runtime($this->db, $this->settings, $this->api, fn(): int => $this->now);
    }
    public function subscription(string $id, string $symbol, bool $active = true, ?string $period = '1m'): array
    {
        return ['subscription_id' => $id, 'active' => $active, 'exchange' => ['class' => 'bitso', 'name' => 'Bitso'],
            'symbol' => $symbol, 'period' => $period, 'latest_signal_id' => null];
    }
    public function tick(int $offset): void { $this->now = self::BASE + $offset; $this->runtime->tick(); }
    public function ready(): void
    {
        $this->tick(0);
        $this->api->respond($this->catalog); $this->tick(1);
        $this->tick(600);
        $this->api->respond(['api_version' => 1, 'risk_factor' => '0.25', 'algorithm_version' => 'questionnaire-risk-v1', 'source' => 'default']);
        $this->tick(601);
    }
    public function activate(string $subscription = 'sub-1', ?int $checks = null, ?string $account = null): string
    {
        $args = ['account' => $account ?? $this->account, 'subscription' => $subscription];
        if ($checks !== null) { $args['checks'] = $checks; }
        return $this->runtime->command('market-activate', $args)['market']['id'];
    }
    public function detail(string $subscription = 'sub-1', string $symbol = 'ATOM/USD', string $period = '1m'): array
    {
        return ['api_version' => 1, 'market' => [
            'subscription_id' => $subscription, 'active' => true, 'exchange' => ['class' => 'bitso', 'name' => 'Bitso'],
            'symbol' => $symbol, 'period' => $period, 'tick_size' => '0.01',
            'settings' => ['max_order_quote' => '1000000'],
            'signal' => [
                    'id' => 'signal-1', 'period' => $period, 'model_id' => 'model-1', 'action' => 'buy', 'reason' => 'supported',
                    'evidence_status' => 'supported', 'decision_at_ms' => $this->now - 60000, 'recorded_at_ms' => $this->now - 1000,
                    'is_current_model' => true, 'is_fresh' => true, 'expires_at_ms' => $this->now + 30000, 'confidence' => 0.8,
                    'action_meaning' => 'supported_buy_by_outcome_action_matrix', 'reference_price' => '10.00',
                    'reference_price_source' => 'closed_candle_close', 'prediction_input_basis' => 'completed_candle',
                    'scoring' => ['large_fixture_detail' => str_repeat('x', 5000)],
                ],
        ]];
    }
    public function status(string $id): array
    {
        foreach ($this->runtime->command('markets', [])['markets'] as $market) { if ($market['id'] === $id) { return $market; } }
        throw new RuntimeException('Fixture market missing.');
    }
    public function order(string $market, string $status = 'open'): array
    {
        $input = ['account_id' => $this->account, 'market_id' => $market, 'exchange_order_id' => 'fixture-order',
            'side' => 'BUY', 'quantity' => '1', 'filled_quantity' => '0', 'remaining_quantity' => '1',
            'price' => '10', 'status' => $status, 'occurred_at' => '2026-10-15T00:00:00Z'];
        $this->ledger->recordOrder($input);
        return $input;
    }
}

function refreshAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException('FAIL '.$message); }
    echo 'PASS '.$message.PHP_EOL;
}
function refreshReject(callable $call, string $message): void
{
    try { $call(); } catch (Throwable) { refreshAssert(true, $message); return; }
    refreshAssert(false, $message);
}
function dailyFixture(): array
{
    $f = new RefreshFixture();
    $f->catalog['markets'][0]['period'] = '1d';
    $f->ready(); $id = $f->activate(checks:1);
    return [$f, $id];
}

[$f, $id] = dailyFixture();
$before = $f->status($id)['schedule'];
$f->tick(1200);
refreshAssert($f->api->current()['subscription'] === 'sub-1', 'Startup pulls daily intelligence immediately after authenticated context and throttling permit it.');
$f->api->respond($f->detail(period: '1d')); $f->tick(1201);
refreshAssert($f->status($id)['schedule'] === $before && $f->status($id)['signal']['id'] === 'signal-1', 'Startup fills the cache without claiming or moving the daily schedule.');
refreshAssert(!$f->status($id)['trade_authorized'] && (int)$f->db->pdo()->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 0, 'Startup evidence does not authorize or place orders.');
$f->tick(3300);
$reply = $f->runtime->command('intelligence-refresh', ['market'=>$id]);
refreshAssert($reply === ['requested'=>true,'coalesced'=>false], 'Manual intelligence refresh is accepted for an active market.');
refreshAssert($f->runtime->command('intelligence-refresh', ['market'=>$id])['coalesced'], 'Repeated clicks coalesce while queued.');
$f->tick(3301);
refreshAssert($f->runtime->command('intelligence-refresh', ['market'=>$id])['coalesced'], 'Repeated clicks coalesce while in flight.');
$detail=$f->detail(period:'1d');$detail['market']['signal']['id']='manual-signal';
$f->api->respond($detail);$f->tick(3302);
refreshAssert($f->status($id)['signal']['id']==='manual-signal' && $f->status($id)['schedule']===$before, 'Manual response replaces displayed evidence without changing any schedule fields.');
refreshAssert($f->runtime->command('intelligence-refresh',['market'=>$id])['coalesced'], 'Completed refreshes retain a short per-market click cooldown.');
$f->runtime->command('market-stop',['market'=>$id]);
refreshReject(fn()=>$f->runtime->command('intelligence-refresh',['market'=>$id]), 'Stopped markets cannot be refreshed.');
refreshReject(fn()=>$f->runtime->command('intelligence-refresh',['market'=>'unknown']), 'Unknown markets cannot be refreshed.');

// A manual request close to a scheduled check waits; the scheduled request remains scheduled.
$f=new RefreshFixture();$f->ready();$id=$f->activate();$f->tick(1200);
$f->api->respond($f->detail());$f->tick(1201);$f->tick(19500);
$f->runtime->command('intelligence-refresh',['market'=>$id]);$count=count($f->api->sent);$f->tick(19501);
refreshAssert(count($f->api->sent)===$count && $f->status($id)['schedule']['next_check_at_ms']===RefreshFixture::BASE+20000, 'Manual refresh reserves the imminent scheduled check.');
$f->tick(20000);$f->api->respond($f->detail());$f->tick(20001);
refreshAssert($f->status($id)['schedule']['next_check_at_ms']===RefreshFixture::BASE+40000 && !$f->status($id)['intelligence_refresh_pending'], 'Scheduled fetch satisfies pending intelligence without consuming a second schedule slot.');

// Rate limits and transient errors apply to extra requests too.
[$f,$id]=dailyFixture();$f->tick(1200);$f->api->respond(null,429,'rate_limited',42000);$f->tick(1201);
$count=count($f->api->sent);$f->tick(43200);
refreshAssert(count($f->api->sent)===$count, 'Startup refresh obeys Retry-After.');
$f->tick(43201);$f->api->respond($f->catalog);$f->tick(43202);$f->tick(43801);
$f->api->respond(['api_version'=>1,'risk_factor'=>'0.25','algorithm_version'=>'questionnaire-risk-v1','source'=>'default']);$f->tick(43802);$f->tick(44401);
refreshAssert($f->api->current()['kind']==='market', 'A failed startup pull retries automatically after authenticated recovery.');
$f->api->respond($f->detail(period:'1d'));$f->tick(44402);

// A response for a stopped or reconfigured generation cannot populate the cache.
[$f,$id]=dailyFixture();$f->tick(1200);$detail=$f->detail(period:'1d');
$f->runtime->command('market-stop',['market'=>$id]);$f->api->respond($detail);$f->tick(1201);
refreshAssert($f->status($id)['signal']===null && !$f->status($id)['intelligence_refresh_available'], 'In-flight startup response is discarded after stop.');
[$f,$id]=dailyFixture();$f->tick(1200);$detail=$f->detail(period:'1d');
$f->runtime->command('market-checks',['market'=>$id,'checks'=>4]);$f->api->respond($detail);$f->tick(1201);
refreshAssert($f->status($id)['signal']===null, 'In-flight response is discarded after generation changes.');

// Model-less diagnostic responses never become eligible, even if other fields claim freshness.
foreach (['no_model','model_unavailable','holdout_failed'] as $reason) {
 [$f,$id]=dailyFixture();$f->tick(1200);$detail=$f->detail(period:'1d');
 $detail['market']['signal']=array_replace($detail['market']['signal'],['model_id'=>null,'is_current_model'=>false,'is_fresh'=>false,'expires_at_ms'=>null,'decision_at_ms'=>null,'action'=>'hold','reason'=>$reason,'evidence_status'=>'abstaining','confidence'=>null]);
 $f->api->respond($detail);$f->tick(1201);$status=$f->status($id);
 refreshAssert($status['warning']===$reason && !$status['intelligence_eligible'] && !$status['trade_authorized'] && $f->runtime->opportunities()===[], 'Preserve the real model-less abstention reason: '.$reason.'.');
}

// Freshness and provenance remain mandatory for actionable responses.
foreach (['is_current_model'=>'signal_superseded','is_fresh'=>'signal_stale'] as $field=>$warning) {
 [$f,$id]=dailyFixture();$f->tick(1200);$detail=$f->detail(period:'1d');$detail['market']['signal'][$field]=false;
 $f->api->respond($detail);$f->tick(1201);
 refreshAssert($f->status($id)['warning']===$warning && $f->runtime->opportunities()===[], 'Refresh preserves '.$field.' validation.');
}

$root=sys_get_temp_dir().'/intelligence-permissions-'.bin2hex(random_bytes(8));
mkdir($root,0700);
try {
 $f=new RefreshFixture();$f->settings['data_dir']=$root;$f->runtime->reconfigure($f->settings);
 $f->catalog['markets'][0]['period']='1d';$f->ready();$id=$f->activate(checks:1);
 $file=\Trademinator\Client\M2\CommercialState::directory($root).'/snapshot.json';
 $authority=['protocol_version'=>1,'checked_at'=>gmdate('c',intdiv($f->now,1000)), 'markets'=>[[
   'id'=>'scope','exchange'=>'bitso','symbol'=>'ATOM/USD','owned_by_this_instance'=>true,'paid'=>true,
   'renewal_enabled'=>true,'state'=>'active','paid_until'=>gmdate('c',intdiv($f->now,1000)+3600),
   'permissions'=>['intelligence'=>true,'paper_trading'=>false,'live_trading'=>false],
 ]]];
 refreshReject(fn()=>$f->runtime->command('intelligence-refresh',['market'=>$id]), 'Missing commercial authority denies manual refresh.');
 $f->tick(1200);refreshAssert($f->api->pending()===0, 'Missing permission also blocks startup fetch.');
 \Trademinator\Client\M1\Paths::atomicJson($file,$authority);
 $f->tick(1201);refreshAssert($f->api->current()['kind']==='market', 'Startup resumes when fresh intelligence permission becomes available.');
 $detail=$f->detail(period:'1d');$revoked=$authority;$revoked['markets'][0]['permissions']['intelligence']=false;
 \Trademinator\Client\M1\Paths::atomicJson($file,$revoked);
 $f->api->respond($detail);$f->tick(1202);
 refreshAssert($f->status($id)['signal']===null && !$f->status($id)['intelligence_refresh_available'], 'Revocation while in flight prevents publishing cached intelligence.');
 $before=$f->status($id)['schedule'];$count=count($f->api->sent);
 $f->tick(2400);$f->tick(3000);
 refreshAssert(count($f->api->sent)===$count && $f->status($id)['warning']==='commercial_permission_required',
    'Revoked permission keeps the warning and sends no recovery requests.');
 \Trademinator\Client\M1\Paths::atomicJson($file,$authority);
 refreshAssert($f->status($id)['warning']==='awaiting_intelligence', 'Restored permission removes the obsolete warning before the next tick.');
 $f->tick(3500);
 refreshAssert($f->api->current()['subscription']==='sub-1' && $f->status($id)['intelligence_refresh_pending']
    && $f->status($id)['signal']===null, 'A discarded response recovers automatically without reusing the old signal.');
 refreshAssert($f->runtime->command('intelligence-refresh',['market'=>$id])['coalesced'], 'Manual refresh coalesces with automatic recovery.');
 $detail['market']['signal']['id']='recovered';
 $f->api->respond($detail);$f->tick(3501);$f->tick(6000);
 $status=$f->status($id);
 refreshAssert($status['signal']['id']==='recovered' && $status['warning']===null && !$status['intelligence_refresh_pending']
    && count($f->api->sent)===$count+1 && $status['schedule']===$before && !$status['trade_authorized']
    && (int)$f->db->pdo()->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0,
    'One successful recovery clears the warning without moving the schedule, authorizing trades or placing orders.');
 $f->runtime->command('intelligence-refresh',['market'=>$id]);
 \Trademinator\Client\M1\Paths::atomicJson($file,$revoked);$count=count($f->api->sent);$f->tick(6001);
 refreshAssert(count($f->api->sent)===$count, 'Permission is checked again at dispatch, not just at click time.');
 foreach (['ownership','expired_payment','stale_snapshot','wrong_symbol','emergency','malformed'] as $case) {
  $blocked=$authority;
  if($case==='ownership')$blocked['markets'][0]['owned_by_this_instance']=false;
  if($case==='expired_payment')$blocked['markets'][0]['paid_until']=gmdate('c',intdiv($f->now,1000));
  if($case==='stale_snapshot')$blocked['checked_at']=gmdate('c',intdiv($f->now,1000)-120);
  if($case==='wrong_symbol')$blocked['markets'][0]['symbol']='ETH/USD';
  \Trademinator\Client\M1\Paths::atomicJson($file,$blocked);
  $emergency=dirname($file).'/emergency.json';
  if($case==='emergency')\Trademinator\Client\M1\Paths::atomicJson($emergency,['revision'=>1,'rules'=>[['action'=>'SUSPEND_ACCOUNT']]]);
  if($case==='malformed'){\Trademinator\Client\M2\CommercialState::invalidate($file);file_put_contents($file,'{invalid');}
  refreshReject(fn()=>$f->runtime->command('intelligence-refresh',['market'=>$id]), 'Manual refresh fails closed for '.$case.'.');
  refreshAssert(!$f->status($id)['intelligence_refresh_available'], 'Unavailable refresh is hidden for '.$case.'.');
  if(is_file($emergency)){\Trademinator\Client\M2\CommercialState::invalidate($emergency);unlink($emergency);}
 }

 // A denied scheduled pull has no startup or manual request left to retry.
 $f=new RefreshFixture();$f->settings['data_dir']=$root;$f->runtime->reconfigure($f->settings);
 $account=$f->ledger->createAccount('kraken','Recovery fixture',null,['USD'=>'1000']);
 $exchange=['class'=>'kraken','name'=>'Kraken'];
 $f->catalog['markets'][0]['exchange']=$exchange;
 $authority['markets'][0]['exchange']='kraken';
 \Trademinator\Client\M1\Paths::atomicJson($file,$authority);
 $f->ready();$id=$f->activate(account:$account);$f->tick(1200);
 $detail=$f->detail();$detail['market']['exchange']=$exchange;
 $f->api->respond($detail);$f->tick(1201);
 $revoked=$authority;$revoked['markets'][0]['permissions']['intelligence']=false;
 \Trademinator\Client\M1\Paths::atomicJson($file,$revoked);
 $count=count($f->api->sent);$f->tick(20000);$f->tick(21000);
 $status=$f->status($id);
 refreshAssert($status['signal']===null && $status['warning']==='commercial_permission_required' && count($f->api->sent)===$count,
    'Denied scheduled check drops old evidence and waits without sending a request.');
 \Trademinator\Client\M1\Paths::atomicJson($file,$authority);$f->tick(22000);
 refreshAssert($f->api->current()['subscription']==='sub-1', 'A scheduled denial recovers on another exchange without a manual refresh.');
 $detail['market']['signal']['is_current_model']=false;
 $f->api->respond($detail);$f->tick(22001);$f->tick(24000);
 $status=$f->status($id);
 refreshAssert($status['warning']==='signal_superseded' && !$status['intelligence_eligible'] && !$status['trade_authorized']
    && $status['schedule']['next_check_at_ms']===RefreshFixture::BASE+40000 && count($f->api->sent)===$count+1,
    'Recovery rejects superseded evidence, preserves the next scheduled slot and does not loop.');
} finally {
 foreach (glob($root.'/commercial/*') as $file) { \Trademinator\Client\M2\CommercialState::invalidate($file); }
 \Trademinator\Client\M1\Backup::removeTree($root);
}
