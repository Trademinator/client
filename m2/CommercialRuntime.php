<?php
declare(strict_types=1);
namespace Trademinator\Client\M2;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Config, Paths};
use Trademinator\Client\M4\Server;

/** Nonblocking ownership/presence loop; no payment or live-authorization mutations. */
final class CommercialRuntime
{
    private object $transport;
    private int $ownerUntil=0;
    private string $credential;

    public function owner():bool
    {
        if ($this->closed || $this->ownerUntil<=hrtime(true)) { return false; }
        try {
            $settings=$this->config->serverSettings();
            if (!hash_equals($this->credential,hash('sha256',$settings['url']."\0".$settings['token']))) {
                $this->ownerUntil=0;
                return false;
            }
            return true;
        } catch (Throwable) { return false; }
    }

    private string $instance;
    private array $snapshot = [];
    private array $queue = [];
    private array $warnings = [];
    private array $retry = [];
    private ?array $pending = null;
    private int $due = 0;
    private int $heartbeatDue = 0;
    private int $sequence = 0;
    private ?string $error = null;
    private ?array $lastAction = null;
    private ?int $lastBalance = null;
    private bool $closed = false;
    private array $catalog = [];

    public function __construct(private readonly Config $config, private readonly \Closure $log, ?object $transport = null)
    {
        $settings = $config->serverSettings();
        $this->instance = CommercialState::instance($config->dataDir);
        $dir = CommercialState::directory($config->dataDir);
        $this->credential = $context = hash('sha256', $settings['url']."\0".$settings['token']);
        if ((CommercialState::read($dir.'/context.json')['context'] ?? null) !== $context) {
            Paths::atomicJson($dir.'/balance.json', []);
            Paths::atomicJson($dir.'/warnings.json', []);
            Paths::atomicJson($dir.'/context.json', ['context' => $context]);
        }
        $notice = CommercialState::read(CommercialState::directory($config->dataDir).'/warnings.json');
        $this->lastBalance = $notice['balance'] ?? null;
        $this->warnings = $notice['thresholds'] ?? [];
        $this->transport = $transport ?? new Transport($settings['url'], $settings['token'], $settings['timeout_ms'], instanceId: $this->instance);
        // Never reuse cached authority from an earlier process or account configuration.
        Paths::atomicJson(CommercialState::directory($config->dataDir).'/snapshot.json', []);
    }
    public function tick(array $targets, ?int $now = null): void
    {
        if ($this->closed) { return; }
        $now ??= time();
        $this->catalog = $targets['catalog'];
        foreach ($this->transport->poll() as $response) {
            $request = $this->pending;
            $data = [];
            $this->pending = null;
            try {
                $data = json_decode($response['body'] ?? '', true, 64, JSON_THROW_ON_ERROR);
                $balance = CommercialState::balance($data);
                if ($balance !== null) { CommercialState::recordBalance($this->config->dataDir, $balance); }
                if (($response['error'] ?? null) !== null || ($response['status'] ?? 0) !== 200) {
                    throw new RuntimeException(($response['status'] ?? 0) === 409 ? 'MARKET_ALREADY_IN_USE' : 'commercial_request_failed');
                }
                if (in_array($request['kind'] ?? '', ['snapshot','claim','heartbeat','stop'], true) && !isset($data['protocol_version'])) {
                    throw new RuntimeException('Invalid commercial response.');
                }
                if (in_array($request['kind'] ?? '', ['fallback','priority'], true)) {
                    if (($data['saved'] ?? null) !== true) { throw new RuntimeException('Commercial change was not confirmed.'); }
                    $this->lastAction = ['command' => $request['kind'], 'state' => 'saved'];
                }
                if (isset($data['protocol_version'])) {
                    $previous = $this->snapshot['fallback_required'] ?? false;
                    $this->snapshot = CommercialState::validate($data);
                    $checked=strtotime($data['checked_at']);
                    $left=$checked>time()+5?0:min(120,max(0,120+$checked-time()));
                    $this->ownerUntil=($data['owner']??false)===true ? hrtime(true)+$left*1000000000 : 0;
                    if (!$previous && ($this->snapshot['fallback_required'] ?? false) === true) {
                        ($this->log)('warning', 'commercial_fallback_required', [],
                            'Choose a fallback market to start or renew paid hours. Existing paid hours remain valid.');
                    }
                    Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/snapshot.json', $this->snapshot);
                }
                $this->error = null;
                $this->due = isset($data['protocol_version']) ? $now + 60 : 0;
                if (($request['kind'] ?? '') === 'heartbeat' || ($request['kind'] ?? '') === 'claim') {
                    $this->heartbeatDue = $now + max(30, min(900, (int)($data['heartbeat_seconds'] ?? 900)));
                }
            } catch (Throwable $error) {
                $this->ownerUntil=0;
                if (in_array($request['kind'] ?? '', ['fallback','priority'], true)) {
                    $message = $data['errors']['market_id'][0] ?? $data['errors']['market_ids'][0] ?? null;
                    $this->lastAction = ['command' => $request['kind'], 'state' => 'failed',
                        'message' => is_string($message) ? substr($message, 0, 300) : 'The Server did not confirm this change.'];
                }
                $this->error = $error->getMessage() === 'MARKET_ALREADY_IN_USE' ? $error->getMessage() : 'commercial_unavailable';
                $this->retry[$request['key'] ?? 'snapshot'] = $now + 60;
                $this->due = $now + 60;
                ($this->log)('warning', 'commercial_request_failed', ['reason' => $this->error], 'Commercial state could not be refreshed. Existing orders remain monitored.');
            }
        }
        $this->notify($now);
        if ($this->pending !== null) { return; }
        if ($this->queue) { $next = array_shift($this->queue); $this->send(...$next); return; }
        if ($now >= $this->due) {
            $this->send('snapshot', 'snapshot', '', 'GET', null); return;
        }
        $desired = [];
        if ($this->config->paperTrading['enabled']) {
            foreach ($this->catalog as $sub) {
                if (!$sub['is_active']) { continue; }
                if (isset($this->config->paperTrading['source_exchange']) && $this->config->paperTrading['source_exchange'] !== $sub['exchange']) { continue; }
                if (isset($this->config->paperTrading['markets']) && !isset($this->config->paperTrading['markets'][$sub['symbol']])) { continue; }
                $desired[$sub['exchange'].'|'.$sub['symbol']] = $sub;
            }
        }
        foreach ($targets['local'] as $local) {
            if (($local['subscription_id'] ?? null) === null) { continue; }
            $key = $local['exchange'].'|'.$local['symbol'];
            if ($local['state'] !== 'ACTIVE') { unset($desired[$key]); continue; }
            foreach ($this->catalog as $sub) {
                if ($sub['subscription_id'] === $local['subscription_id'] && $sub['is_active']) { $desired[$key] = $sub; }
            }
        }
        $rows = [];
        foreach ($this->snapshot['markets'] ?? [] as $row) { $rows[$row['exchange'].'|'.$row['symbol']] = $row; }
        foreach ($targets['local'] as $local) {
            if (($local['subscription_id'] ?? null) === null) { continue; }
            $key = $local['exchange'].'|'.$local['symbol']; $row = $rows[$key] ?? null;
            if ($local['state'] === 'ACTIVE' || !$row || !$row['owned_by_this_instance']) { continue; }
            $state = $local['state'] === 'STOPPED' ? 'stopped' : 'stopping';
            if ($row['state'] !== $state && ($this->retry['stop:'.$key] ?? 0) <= $now) {
                $this->send('stop', 'stop:'.$key, 'markets/'.$row['id'].'/state', 'PUT', ['state' => $state, 'outstanding_orders' => $state !== 'stopped']); return;
            }
        }
        foreach ($desired as $key => $sub) {
            $row = $rows[$key] ?? null;
            if ($row && $row['owned_by_this_instance'] && $row['state'] === 'active') { continue; }
            if (($this->retry[$key] ?? 0) > $now) { continue; }
            $this->send('claim', $key, 'markets/'.$sub['subscription_id'].'/claim', 'POST', []); return;
        }
        if ($now >= $this->heartbeatDue && array_filter($rows, static fn(array $row): bool => $row['owned_by_this_instance'])) {
            $this->send('heartbeat', 'heartbeat', 'heartbeat', 'POST', []);
        }
    }
    private function send(string $kind, string $key, string $resource, string $method, ?array $body): void
    {
        $path = '/api/v1/client/commercial'.($resource === '' ? '?instance_id='.$this->instance : '/'.$resource);
        $this->pending = compact('kind', 'key');
        try { $this->transport->start('commercial_'.++$this->sequence, $path, $method, $body === null ? null : $body + ['instance_id' => $this->instance]); }
        catch (Throwable $error) { $this->pending = null; throw $error; }
    }
    private function notify(int $now): void
    {
        $old = [$this->lastBalance, $this->warnings];
        $balance = CommercialState::read(CommercialState::directory($this->config->dataDir).'/balance.json')['balance'] ?? null;
        if ($balance !== null && $this->lastBalance !== null && $balance > $this->lastBalance) { $this->warnings = []; }
        $this->lastBalance = $balance;
        $estimate = CommercialState::estimate($balance, $this->snapshot, $now);
        $threshold = $estimate === null ? null : ($estimate <= 0 ? 0 : ($estimate <= 1 ? 1 : ($estimate <= 24 ? 24 : ($estimate <= 72 ? 72 : null))));
        if ($threshold !== null && !isset($this->warnings[$threshold])) {
            $this->warnings[$threshold] = true;
            ($this->log)('warning', $threshold === 0 ? 'credits_exhausted' : 'credits_low', ['balance' => $balance, 'estimated_hours' => $estimate],
                $threshold === 0 ? 'Paid market time has ended. Free fallback and order monitoring remain available.' : 'Estimated paid time remaining: '.$estimate.' hours.');
        }
        if ($old !== [$this->lastBalance, $this->warnings]) {
            Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/warnings.json', ['balance' => $this->lastBalance, 'thresholds' => $this->warnings]);
        }
    }
    public function status(): array
    {
        $balance = CommercialState::read(CommercialState::directory($this->config->dataDir).'/balance.json')['balance'] ?? null;
        return ['instance_id' => $this->instance, 'balance' => $balance, 'estimated_hours' => CommercialState::estimate($balance, $this->snapshot),
            'live_disclosures_current' => $this->snapshot['live_disclosures_current'] ?? false,
            'estimate_is_approximate' => true, 'checked_at' => $this->snapshot['checked_at'] ?? null, 'warning' => $this->error, 'pending' => $this->pending !== null || $this->queue !== [],
            'fallback_required' => $this->snapshot['fallback_required'] ?? false,
            'last_action' => $this->lastAction, 'fallback_market_id' => $this->snapshot['fallback_market_id'] ?? null, 'choices' => $this->catalog,
            'markets' => $this->snapshot['markets'] ?? [], 'recent_activity' => $this->snapshot['recent_activity'] ?? []];
    }
    public function command(string $command, array $args): array
    {
        if ($command === 'credits') { return $this->status(); }
        if (count($this->queue) >= 10) { throw new RuntimeException('Commercial command queue is full.'); }
        if ($command === 'fallback') {
            $id = $args['market'] ?? '';
            if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) { throw new RuntimeException('Select a fallback market ID from credits.'); }
            $this->queue[] = ['fallback', 'fallback', 'fallback', 'PUT', ['market_id' => $id]];
        } elseif ($command === 'priority') {
            $ids = ($args['markets'] ?? '') === '' ? [] : explode(',', $args['markets']);
            foreach ($ids as $id) { if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) { throw new RuntimeException('Supply comma-separated commercial market IDs.'); } }
            $this->queue[] = ['priority', 'priority', 'priority', 'PUT', ['market_ids' => $ids]];
        } else { throw new RuntimeException('Unknown commercial command.'); }
        $this->lastAction = ['command' => $command, 'state' => 'queued'];
        return ['status' => 'queued'];
    }
    public function close(array $outstanding): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->transport->cancelAll();
        try {
            // Refresh ownership after cancelling an in-flight claim, whose outcome may be uncertain.
            $server = new Server($this->config);
            $snapshot = $server->commercial();
            $ids = [];
            foreach ($snapshot['markets'] ?? [] as $row) {
                if ($row['owned_by_this_instance'] && (in_array('*', $outstanding, true) || in_array($row['exchange'].'|'.$row['symbol'], $outstanding, true))) { $ids[] = $row['id']; }
            }
            $server->commercial('shutdown', ['instance_id' => $this->instance, 'outstanding_market_ids' => $ids], 'POST');
        } catch (Throwable) {
            ($this->log)('warning', 'commercial_shutdown_unconfirmed', [], 'Server could not confirm billing shutdown; its offline grace remains in effect.');
        }
        Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/snapshot.json', []);
    }
}
