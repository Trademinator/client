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
    private int $controlDue = 0;
    private int $ackDue = 0;
    private int $cooldown = 0;
    private bool $restricted = false;
    private int $sequence = 0;
    private ?string $error = null;
    private ?array $lastAction = null;
    private bool $closed = false;
    private array $catalog = [];

    public function __construct(private readonly Config $config, private readonly \Closure $log, ?object $transport = null)
    {
        $settings = $config->serverSettings();
        $this->instance = CommercialState::instance($config->dataDir);
        $dir = CommercialState::directory($config->dataDir);
        $this->credential = $context = hash('sha256', $settings['url']."\0".$settings['token']);
        if ((CommercialState::read($dir.'/context.json')['context'] ?? null) !== $context) {
            Emergency::resetContext($config->dataDir);
            Paths::atomicJson($dir.'/balance.json', []);
            Paths::atomicJson($dir.'/warnings.json', []);
            Paths::atomicJson($dir.'/context.json', ['context' => $context]);
        }
        $notice = CommercialState::read(CommercialState::directory($config->dataDir).'/warnings.json');
        $this->warnings = is_array($notice['events']??null)?$notice['events']:[];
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
                $http=(int)($response['status']??0);
                $kind=$request['kind']??'';
                if ($http===429 || $http===503) {
                    $delay=(int)ceil(\Trademinator\Client\M4\ServerRequestFailed::retryDelayMs($response['headers']['retry-after']??null,$now*1000)/1000);
                    if ($kind==='ack') { $this->ackDue=$now+$delay; }
                    elseif ($kind==='control') { $this->controlDue=$now+$delay; }
                    else { $this->cooldown=$now+$delay; }
                }
                if ($http===401 || $http===403 || in_array($http,[303,409,410,419,503],true)) {
                    $this->restricted=true;
                    $this->snapshot=[];
                    Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/snapshot.json',[]);
                }
                $data = json_decode($response['body'] ?? '', true, 64, JSON_THROW_ON_ERROR);
                if (($response['error']??null)!==null) { throw new RuntimeException('Commercial transport failed.'); }
                Emergency::receive($this->config->dataDir,$http,$data);
                if ($http===303 && $kind==='snapshot' && ($data['code']??null)==='REFRESH_ENTITLEMENTS'
                    && ($response['headers']['location']??null)==='/api/v1/client/entitlements') {
                    $this->send('refresh','refresh','','GET',null);
                    continue;
                }
                if ($http===200 && $kind==='refresh' && ($data['api_version']??null)===1) {
                    $this->controlDue=$now+300;
                    $this->due=0;
                    continue;
                }
                if ($http===200 && $kind==='ack' && ($data['acknowledged']??null)===$request['key'] && ($data['state']??null)===$request['state']) {
                    Emergency::confirm($this->config->dataDir,$request['key'],$request['state']);
                    continue;
                }
                if ($http===200 && $kind==='control' && ($data['emergency']??false)===true) {
                    $this->controlDue=$now+300;
                    $this->due=0;
                    continue;
                }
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
                    $this->restricted=false;
                    $this->controlDue=$now+300;
                    $previous = $this->snapshot['fallback_required'] ?? false;
                    $this->snapshot = CommercialState::validate($data);
                    $news=$data['meta']['news']??$data['news']??null;
                    unset($this->snapshot['meta']['news'],$this->snapshot['news']);
                    $this->notify($now);
                    $checked=strtotime($data['checked_at']);
                    $left=$checked>time()+5?0:min(120,max(0,120+$checked-time()));
                    $this->ownerUntil=($data['owner']??false)===true ? hrtime(true)+$left*1000000000 : 0;
                    if (!$previous && ($this->snapshot['fallback_required'] ?? false) === true) {
                        ($this->log)('warning', 'commercial_fallback_required', [],
                            'Choose a fallback market to start or renew paid hours. Existing paid hours remain valid.');
                    }
                    Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/snapshot.json', $this->snapshot);
                    // Accept optional timers only after a fresh, valid commercial heartbeat is durable.
                    if ($kind==='heartbeat' && $left>0 && is_array($news)) {
                        try {
                            $count=(new NewsQueue($this->config->dataDir))->receive($news,$request['acks']??[],(int)(microtime(true)*1000));
                            if ($count) { ($this->log)('info','news_schedule_updated',['count'=>$count],'News check schedule updated.'); }
                        } catch (Throwable) { ($this->log)('warning','news_queue_unavailable',[],'News schedule unavailable.'); }
                    }
                }
                $this->error = null;
                $this->due = isset($data['protocol_version']) ? $now + 60 : 0;
                if (($request['kind'] ?? '') === 'heartbeat' || ($request['kind'] ?? '') === 'claim') {
                    $this->heartbeatDue = $now + max(30, min(300, (int)($data['heartbeat_seconds'] ?? 300)));
                }
            } catch (Throwable $error) {
                $this->ownerUntil=0;
                if (($request['kind']??'')==='ack') { $this->ackDue=max($this->ackDue,$now+30); }
                if (($request['kind']??'')==='control') { $this->controlDue=max($this->controlDue,$now+60); }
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
        if ($this->pending !== null) { return; }
        $policy=Emergency::read($this->config->dataDir);
        if ($now >= $this->ackDue) {
            foreach ($policy['progress'] as $id=>$state) {
                if (($policy['sent'][$id]??null)===$state) { continue; }
                $this->send('ack',$id,'ack','POST',['id'=>$id,'state'=>$state]);
                $this->pending['state']=$state;
                $this->ackDue=$now+1;
                return;
            }
        }
        if (($this->restricted || $policy['rules']) && $now >= $this->controlDue) {
            $this->controlDue=$now+300;
            $this->send('control','control','emergency?instance_id='.$this->instance,'GET',null);
            return;
        }
        if ($now<$this->cooldown) { return; }
        if ($this->restricted && $now<$this->due) { return; }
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
            if (Emergency::blocked($this->config->dataDir,$sub)) { continue; }
            $row = $rows[$key] ?? null;
            if ($row && $row['owned_by_this_instance'] && $row['state'] === 'active') { continue; }
            if (($this->retry[$key] ?? 0) > $now) { continue; }
            $this->send('claim', $key, 'markets/'.$sub['subscription_id'].'/claim', 'POST', []); return;
        }
        if ($now >= $this->heartbeatDue && array_filter($rows, static fn(array $row): bool => $row['owned_by_this_instance'])) {
            $body=[];
            try { $body=(new NewsQueue($this->config->dataDir))->heartbeat($now*1000); }
            catch (Throwable) { /* Keep ordinary ownership refresh independent. */ }
            $this->send('heartbeat', 'heartbeat', 'heartbeat', 'POST', $body);
            if (isset($body['news'])) { $this->pending['acks']=$body['news']['acks']; }
        }
    }
    private function send(string $kind, string $key, string $resource, string $method, ?array $body): void
    {
        $path = '/api/v1/client/commercial'.($resource === '' ? '?instance_id='.$this->instance : '/'.$resource);
        if ($kind==='snapshot' && ($revision=Emergency::read($this->config->dataDir)['revision'])>0) { $path.='&revision='.$revision; }
        if ($kind==='refresh') { $path='/api/v1/client/entitlements'; }
        $this->pending = compact('kind', 'key');
        try { $this->transport->start('commercial_'.++$this->sequence, $path, $method, $body === null ? null : $body + ['instance_id' => $this->instance]); }
        catch (Throwable $error) { $this->pending = null; throw $error; }
    }
    private function notify(int $now): void
    {
        $coverage=$this->snapshot['coverage']??null;
        $event=$coverage['notice']??null;
        if (!$event || isset($this->warnings[$event['id']]) || abs($now-strtotime($this->snapshot['checked_at']))>120
            || $coverage['balance']!==CommercialState::balance($this->snapshot)) { return; }
        $events=array_slice($this->warnings+[$event['id']=>true],-128,null,true);
        Paths::atomicJson(CommercialState::directory($this->config->dataDir).'/warnings.json',['events'=>$events]);
        $this->warnings=$events;
        ($this->log)($event['severity'],strtolower($event['code']),
            ['balance'=>$coverage['balance'],'affected'=>$coverage['affected']],$event['title'].'. '.$event['message']);
    }

    public function status(): array
    {
        $balance = CommercialState::read(CommercialState::directory($this->config->dataDir).'/balance.json')['balance'] ?? null;
        $coverage=$this->snapshot['coverage']??null;
        if ($coverage && ($balance!==$coverage['balance'] || abs(time()-strtotime($this->snapshot['checked_at']))>120)) { $coverage=null; }
        $estimate=isset($this->snapshot['coverage']) && !$coverage ? null : CommercialState::estimate($balance,$this->snapshot);
        return ['coverage'=>$coverage,'emergency'=>Emergency::read($this->config->dataDir), 'instance_id' => $this->instance, 'balance' => $balance, 'estimated_hours' => $estimate,
            'profile_url' => rtrim($this->config->serverUrl, '/').'/settings/profile#disclosures',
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
