<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Config, EventRecord};

/** One instance per daemon. No dependency on an exchange, worker or trading API. */
final class Foundation
{
    public const VERSION = '6.0.7';
    private ?Listener $listener = null;
    private ?Instances $instances = null;
    private ?Auth $auth = null;
    private ?Operators $operators = null;
    private ?Languages $languages = null;
    private Activity $activity;
    private array $subscriptions = [];
    private string $state = 'disabled';
    private array $budgets = [];

    private float $nextRefreshAt = 0.0;

    public function __construct(private Config $config, private readonly \Closure $status,
        private readonly ?\Closure $marketRefresh = null, private readonly ?\Closure $commercialCommand = null, private readonly ?\Closure $ownerCheck=null)
    {
        $this->configure($config);
    }

    private function owner():bool
    {
        return $this->ownerCheck!==null && ($this->ownerCheck)()===true;
    }

    public function configure(Config $config): void
    {
        $this->config = $config;
        $this->activity = new Activity($config->dataDir.'/m6', $config->logging + ['log_keep'=>$config->logKeep]);
    }

    public function start(): void
    {
        $web = $this->config->webUi;
        if (!$web['enabled']) { return; }
        $this->state = 'unavailable';
        $dir = Settings::directory($this->config->dataDir);
        $this->auth = new Auth($dir);
        $this->operators = new Operators($dir);
        $this->languages = new Languages($dir);
        $this->instances = new Instances($dir, $web);
        $this->listener = $this->instances->listen(fn(int $port) => new Listener(
            $web['bind'], $port, $this->request(...), $this->disconnect(...), $web['tls'], $web['socket_budget']
        ));
        $this->state = 'listening';
    }

    public function overview(): array
    {
        return ['state'=>$this->state, 'instance'=>$this->instances?->identity(), 'version'=>self::VERSION];
    }

    public function poll(): void
    {
        $this->listener?->poll();
        $this->instances?->poll();
    }

    public function close(): void
    {
        $this->subscriptions = $this->budgets = [];
        $this->listener?->close();
        $this->instances?->close();
        $this->listener = null;
        $this->state = 'closed';
    }

    public function disconnect(string $id): void
    {
        unset($this->subscriptions[$id], $this->budgets[$id]);
        $this->auth?->disconnect($id);
    }

    public function publish(array $record): void
    {
        $logging = $this->config->logging;
        if (!$this->subscriptions && $logging['native_log'] === '' && !$logging['remote_syslog']) { return; }
        $entry = $this->activity->record(Visibility::event($record), $this->config->logLevel);
        if (!$this->visible($entry)) { return; }
        foreach ($this->subscriptions as $id => $filters) {
            if (!Activity::matches($entry, $filters)) { continue; }
            try {
                // A terminal reset or another browser can revoke a session between frames.
                $this->auth->session((string)$id);
                $this->listener->send((string)$id, ['v'=>1,'event'=>'activity','data'=>$entry]);
            } catch (Throwable) {
                $this->disconnect((string)$id);
            }
        }
    }

    private function visible(array $event): bool
    {
        return EventRecord::LEVELS[$event['level']] >= EventRecord::LEVELS[$this->config->logging['web_level']];
    }

    public function read(string $command, array $args, string $interface = 'cli'): array
    {
        [$command,$args] = Registry::expand($command, $args, $this->config->commandAliases);
        Registry::validate($command, $args, $interface);
        return match ($command) {
            'credits', 'fallback', 'priority' => $this->commercialCommand === null ? throw new RuntimeException('unknown_command') : ($this->commercialCommand)($command, $args),
            'status' => array_intersect_key(($this->status)(), array_flip([
                'mode','state','trading_enabled','uptime_seconds','updated_at','ticks',
            ])) + ['version'=>self::VERSION],
            'commands' => ['commands'=>Registry::describe(), 'aliases'=>array_keys($this->config->commandAliases)],
            'instances.list' => Instances::discover([]),
            'activity.history' => ['events'=>array_map(Visibility::event(...),$this->activityHistory($args, $interface))],
            default => throw new RuntimeException('unknown_command'),
        };
    }

    private function activityHistory(array $args,string $interface):array
    {
        $events=$this->activity->history($args,$interface==='cli'?114688:196608);
        foreach ($this->operators?->activity()??[] as $event) {
            $event['severity']=$event['level'];$event['exchange']=null;$event['market']=null;
            if ($this->visible($event) && Activity::matches($event,Activity::filters($args))) { $events[]=$event; }
        }
        usort($events,static fn($a,$b)=>strcmp($a['at'],$b['at']));
        return array_slice($events,-($args['limit']??100));
    }

    public function request(string $id, #[\SensitiveParameter] array $request): array
    {
        $key = $request['id'] ?? null;
        $valid = (is_string($key) && preg_match('/^[a-zA-Z0-9_.:-]{1,80}$/D', $key)) || is_int($key);
        $reply = ['v'=>1,'id'=>$valid ? $key : null];
        try {
            if (!$valid || ($request['v'] ?? null) !== 1 || !is_string($request['command'] ?? null)
                || (array_key_exists('args', $request) && !is_array($request['args'])) || array_diff(array_keys($request), ['v','id','command','args'])) {
                throw new RuntimeException('invalid_request');
            }
            $now = (int)(hrtime(true) / 1e9);
            if (($this->budgets[$id][0] ?? null) !== $now) { $this->budgets[$id] = [$now,0]; }
            if (++$this->budgets[$id][1] > 20) { throw new RuntimeException('rate_limited'); }
            [$command, $args] = Registry::expand($request['command'], $request['args'] ?? [], $this->config->commandAliases);
            $level = Registry::validate($command, $args, 'web');
            if ($level !== 'public') { $this->auth->authorize($id, $level, $args); }
            $data = $this->execute($id, $command, $args);
            if (in_array($command,['operators.approve','operators.update','operators.revoke','operators.context.set'],true)) {
                foreach (array_keys($this->subscriptions) as $client) {
                    try { $this->auth->session((string)$client);$this->listener?->send((string)$client,['v'=>1,'event'=>'operators.changed']); }
                    catch (Throwable) { $this->disconnect((string)$client); }
                }
            }
            return $reply + ['ok'=>true,'data'=>$data];
        } catch (Throwable $error) {
            if (is_string($request['command']??null)&&str_starts_with($request['command'],'operators.')) {
                try { $this->operators?->record('admin','','request','denied'); } catch (Throwable) {}
            }
            $code = $error instanceof \InvalidArgumentException ? 'invalid_arguments' : $error->getMessage();
            if (!in_array($code, ['invalid_request','invalid_arguments','unknown_command','missing_argument',
                'wallet_unavailable','wallet_busy','authentication_failed','authentication_required','authentication_unavailable','forbidden',
                'operator_denied','operator_conflict','pairing_unavailable','report_unavailable','rate_limited','reauthentication_required','confirmation_required','review_busy','review_stale','review_unavailable','csv_invalid','csv_range','csv_conflict','visual_unavailable','visual_busy','chart_unavailable','history_unavailable'], true)) { $code = 'request_failed'; }
            return $reply + ['ok'=>false,'error'=>$code];
        }
    }

    private function operatorReports(string $id):OperatorReports
    {
        return new OperatorReports($this->operators,fn(string $command,array $args):array=>$this->execute($id,$command,$args),$this->instances->identity());
    }

    private function execute(string $id, string $command, #[\SensitiveParameter] array $args): array
    {
        switch ($command) {
            case 'operators.list':
                return $this->operators->listing();
            case 'operators.pair':
            case 'operators.approve':
            case 'operators.update':
            case 'operators.revoke':
            case 'operators.context.set':
                if (($args['confirm']??false)!==true) { throw new RuntimeException('confirmation_required'); }
                if ($command==='operators.pair') { return $this->operators->begin(); }
                if ($command==='operators.approve') {
                    return $this->operators->approve($args['pairing']??'',$args['identity']??'',$args['label']??'',$args['policy']??[]);
                }
                if ($command==='operators.update') {
                    return $this->operators->update($args['identity']??'',$args['revision']??0,$args['label']??'',$args['policy']??[]);
                }
                if ($command==='operators.revoke') { return $this->operators->revoke($args['identity']??'',$args['revision']??0); }
                return $this->operatorReports($id)->context($args['identity']??'',$args['revision']??0,$args['context']??[]);
            case 'operators.audit':
                return ['events'=>$this->operators->history($args['identity']??null,$args['warnings']??false)];
            case 'operators.targets':
                return $this->operatorReports($id)->targets($args['identity']??'',$args['revision']??0);
            case 'operators.report':
                return $this->operatorReports($id)->read($args['identity']??'',$args['revision']??0,$args['report']??'',$args['filters']??[]);
            case 'operators.context':
                return $this->operatorReports($id)->context($args['identity']??'',$args['revision']??0);
            case 'hello':
                $locale = Languages::locale($args['locale'] ?? $this->config->webUi['locale']);
                return [
                    'instance'=>$this->instances->identity(), 'configured'=>$this->auth->configured(),
                    'totp'=>$this->auth->totpEnabled(), 'locale'=>$locale,
                    'market_refresh'=>$this->marketRefresh !== null, 'operator_management'=>true,
                    'locales'=>$this->languages->available(), 'messages'=>$this->languages->catalog($locale),
                ];
            case 'auth.login':
                unset($this->subscriptions[$id]);
                return $this->auth->login($id, $args['password'] ?? '', $args['code'] ?? '', $args['remember'] ?? false);
            case 'auth.resume':
                unset($this->subscriptions[$id]);
                return $this->auth->resume($id, $args['token'] ?? '');
            case 'auth.reauthenticate':
                return $this->auth->reauthenticate($id, $args['password'] ?? '', $args['code'] ?? '');
            case 'auth.sessions':
                return ['sessions'=>$this->auth->sessions($id)];
            case 'auth.revoke':
                if (($args['confirm'] ?? false) !== true) { throw new RuntimeException('confirmation_required'); }
                if (!preg_match('/^[0-9a-f]{32}$/D', $args['id'] ?? '')) { throw new RuntimeException('invalid_arguments'); }
                $this->auth->revoke($id, $args['id']);
                return ['revoked'=>true];
            case 'auth.logout':
                unset($this->subscriptions[$id]);
                $this->auth->logout($id);
                return ['authenticated'=>false];
            case 'news.status':
            case 'news.configure':
                if (!$this->owner()) { throw new RuntimeException('forbidden'); }
                $queue=new \Trademinator\Client\M2\NewsQueue($this->config->dataDir);
                return $command==='news.configure'?$queue->configure($args):$queue->status((int)(microtime(true)*1000));
            case 'backup.cpu':
                return ['percent'=>\Trademinator\Client\M5\Competition::profile($this->config->dataDir)];
            case 'backup.configure':
                return ['percent'=>\Trademinator\Client\M5\Competition::profile($this->config->dataDir,$args['percent']??'')];
            case 'reviews.preview':
            case 'reviews.import':
            case 'reviews.account':
            case 'reviews.action':
                if (!$this->commercialCommand || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$args['account']??'')) {
                    throw new RuntimeException('invalid_arguments');
                }
                if ($command==='reviews.action') {
                    $action=$args['action']??'';
                    if (!in_array($action,['refresh','recheck_access','confirm','reject','acknowledge','confirm_cost'],true)
                        || (!isset($args['tickets']) && (in_array($action,['refresh','recheck_access'],true)?isset($args['ticket']):!preg_match('/^[a-f0-9]{64}$/D',$args['ticket']??'')))
                        || (in_array($action,['confirm','reject'],true)?trim($args['reason']??'')==='':isset($args['reason']))) {
                        throw new RuntimeException('invalid_arguments');
                    }
                }
                return ($this->commercialCommand)($command,$args);
            case 'wallets.options':
            case 'wallets.job':
            case 'wallets.deposit':
            case 'wallets.reset':
                if (!$this->commercialCommand) { throw new RuntimeException('wallet_unavailable'); }
                \Trademinator\Client\M4\WalletCommands::validate($command,$args);
                return ($this->commercialCommand)($command,$args);
            case 'chart.preferences':
                return ChartStore::preferences($this->config->dataDir,$args,$this->owner());
            case 'orders.scopes':
                if (!$this->commercialCommand) { throw new RuntimeException('unknown_command'); }
                return ($this->commercialCommand)($command,[]);
            case 'chart.read':
            case 'orders.estimate':
            case 'sales.read':
            case 'wallets.activity':
            case 'orders.history':
            case 'performance.read':
                if (!$this->commercialCommand || !in_array($args['mode']??null,['paper','live'],true)
                    || ($command!=='performance.read' && empty($args['account']))
                    || (in_array($command,['chart.read','orders.estimate','sales.read'],true) && empty($args['symbol']))
                    || ($command==='orders.estimate' && !isset($args['quantity']))) { throw new RuntimeException('invalid_arguments'); }
                return ($this->commercialCommand)($command,$args);
            case 'operations.snapshot':
                if (!$this->commercialCommand) { throw new RuntimeException('unknown_command'); }
                $snapshot=($this->commercialCommand)($command, []);
                $snapshot['owner']=$this->owner();
                $snapshot['resources']=Resources::status();
                $snapshot['timezone']=$this->config->webUi['reporting_timezone']??date_default_timezone_get();
                return $snapshot['owner']?$snapshot:Visibility::publicView($snapshot);
            case 'market.detail':
                $market=$args['market']??'';
                if (!preg_match('/^[a-f0-9-]{36}$/Di',$market)) { throw new RuntimeException('invalid_arguments'); }
                $path=$this->config->dataDir.'/runtime/detail-'.hash('sha256',$market).'.json';
                if (!is_file($path) || is_link($path) || filesize($path)>150000) { throw new RuntimeException('request_failed'); }
                $payload=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
                if ($payload['market']!==$market) { throw new RuntimeException('request_failed'); }
                return $this->owner()?$payload['detail']:Visibility::publicView($payload['detail']);
            case 'intelligence.refresh':
                if (!$this->commercialCommand || !preg_match('/^[a-f0-9-]{36}$/Di', $args['market'] ?? '')) {
                    throw new RuntimeException('invalid_arguments');
                }
                return ($this->commercialCommand)('intelligence-refresh', $args);
            case 'market.evaluate':
                if (!$this->marketRefresh || ($args['confirm']??null)!==true) { throw new RuntimeException('confirmation_required'); }
                if (!in_array($args['mode']??null,['paper','live'],true) || !isset($args['exchange'],$args['symbol'],$args['account'])) {
                    throw new RuntimeException('invalid_arguments');
                }
                if (!( $this->marketRefresh)($args)) { throw new RuntimeException('forbidden'); }
                return ['requested'=>true];
            case 'market.refresh':
                if ($this->marketRefresh === null) { throw new RuntimeException('unknown_command'); }
                // All authenticated tabs share the same workers. Collapse double clicks into one request.
                $now = hrtime(true) / 1e9;
                $coalesced = $now < $this->nextRefreshAt;
                if (!$coalesced) {
                    ($this->marketRefresh)();
                    $this->nextRefreshAt = $now + 2;
                }
                return ['requested'=>true, 'coalesced'=>$coalesced];
            case 'activity.subscribe':
                $filters = Activity::filters($args);
                $data = $this->read('activity.history', $filters, 'web');
                $this->subscriptions[$id] = $filters;
                return $data;
            case 'activity.unsubscribe':
                unset($this->subscriptions[$id]);
                return ['subscribed'=>false];
            case 'status':
                return $this->read('status', [], 'web') + ['admin_active'=>$this->auth->session($id)['admin_active'],
                    'owner'=>$this->owner(),'resources'=>Resources::status()];
            default:
                return $this->read($command, $args, 'web');
        }
    }
}
