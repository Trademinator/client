<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M2\Emergency;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Config, Database, Paths};
use Trademinator\Client\M2\{Markets, ServerApi};
use Trademinator\Client\M3\{CoinGeckoMappings, FinancialPreparationBusy};
use React\EventLoop\Loop;
use Trademinator\Client\M4\{Application, Server};

/** One supervised job. The daemon owns scheduling; this child owns all blocking venue I/O. */
final class Worker
{
    public const JOB_VERSION = 'm5-worker-v1';
    public const STATUS_VERSION = 'm5-worker-status-v1';

    /** Factories and qualification resolvers are offline test seams, never CLI options. */
    public static function run(string $jobFile, ?callable $factory = null,
        ?callable $qualificationResolver = null, ?Closure $clock = null): int
    {
        $clock ??= static fn(): int => (int) floor(microtime(true) * 1000);
        $directory = dirname($jobFile);
        $statusFile = $directory.'/status.json';
        $status = ['version' => self::STATUS_VERSION, 'state' => 'starting'];
        $lease = null;
        $ports = null;
        $stoppedReason = null;
        $observation = new OrderObservation();
        $publish = static function (string $state, string $reason) use (&$status, $statusFile, $clock, $observation): void {
            if ($state === 'failed' && $observation->sawPartial()) { $status['partial'] = true; }
            if ($observation->walletReviewed()) { $status['wallet_reviewed'] = true; }
            $status['state'] = $state;
            $status['reason'] = $reason;
            $status['updated_at_ms'] = $clock();
            Paths::atomicStatusJson($statusFile, $status);
        };
        try {
            $jobBytes = self::readFile($jobFile, 131072);
            $job = self::job(json_decode($jobBytes, true, 32, JSON_THROW_ON_ERROR));
            $jobHash = hash('sha256', $jobBytes);
            $status += ['job_id' => $job['job_id'], 'generation' => $job['generation'], 'operation' => $job['operation']];
            $lease = new WorkerLease($directory.'/lease.json', $job, $jobHash, $clock);
            $configFile = $directory.'/config.json';
            $checkFiles = static function () use ($jobFile, $jobHash, $configFile, $job, &$stoppedReason): void {
                try {
                    if (!hash_equals($jobHash, hash('sha256', self::readFile($jobFile, 131072)))
                        || !hash_equals($job['config_sha256'], hash('sha256', self::readFile($configFile, 1048576)))) {
                        throw new RuntimeException('Worker snapshot changed.');
                    }
                    if (isset($job['source_config_file'])
                        && !hash_equals($job['source_config_sha256'], hash('sha256', self::readFile($job['source_config_file'], 1048576)))) {
                        throw new RuntimeException('Source configuration changed.');
                    }
                } catch (Throwable) {
                    $stoppedReason = 'configuration_changed';
                    throw new RuntimeException('M5 worker configuration changed or became unavailable.');
                }
            };
            $publish('starting', 'validating_job');
            $lease->assertActive();
            $checkFiles();
            $config = Config::load($configFile);
            $market = Journal::market($job['market']);
            $authorization = new Authorization($config->liveExecution);
            try { $authorization->requireWrite($market); }
            catch (Throwable) { $publish('blocked', 'authorization_required'); return 0; }
            $qualification = $qualificationResolver === null ? Qualification::durable($config->dataDir,static fn():array=>$config->exchange,true) : $qualificationResolver($market, $config);
            if (!$qualification instanceof Qualification) { throw new RuntimeException('Invalid worker qualification provider.'); }
            try { $qualification->requireQualified($market); }
            catch (Throwable) { $publish('blocked', 'qualification_required'); return 0; }
            // No exchange client or financial database is opened before both gates pass.
            if ($job['operation'] !== 'recover' && !self::dispatchCurrent($job, $clock())) {
                $publish('deferred', 'dispatch_window_expired'); return 0;
            }
            if (!is_file($config->dataDir.'/client.sqlite') || is_link($config->dataDir.'/client.sqlite')) {
                throw new RuntimeException('Worker requires an existing registered financial ledger.');
            }
            $db = new Database($config->dataDir.'/client.sqlite', readOnly: $job['operation'] === 'observe');
            $guard = static function (array $intent) use ($lease, $checkFiles, $job, $db, $clock, $market, $config, &$stoppedReason): void {
                if ($stoppedReason !== null) { throw new RuntimeException('M5 worker scope was revoked.'); }
                $lease->assertActive();
                $checkFiles();
                try {
                    if (Journal::market($intent) !== $market) { throw new RuntimeException('Intent scope changed.'); }
                    $current = (new Markets($db))->get($job['market']['id']);
                    foreach (['id', 'account_id', 'exchange', 'symbol', 'state', 'subscription_id', 'checks_per_candle'] as $field) {
                        if ($current[$field] !== $job['market'][$field]) { throw new RuntimeException('Registered market changed.'); }
                    }
                } catch (Throwable) {
                    $stoppedReason = 'market_scope_changed';
                    throw new RuntimeException('M5 registered market scope changed.');
                }
                if (isset($job['emergency_id'])) {
                    $state=Emergency::read($config->dataDir);
                    $rule=$state['rules'][$job['emergency_id']]??null;
                    if ($job['operation']!=='recover' || !$rule || !in_array($rule['action'],Emergency::CANCEL,true)
                        || !Emergency::matches($rule,$market) || isset($state['done'][$rule['id']][$job['market']['id']])) {
                        throw new RuntimeException('Emergency scope changed.');
                    }
                } elseif ($job['operation']!=='observe' && Emergency::blocked($config->dataDir,$market)) {
                    throw new RuntimeException('Server suspended this market.');
                }
                if ($job['operation']==='evaluate' && \Trademinator\Client\M3\WeeklyReview::blocked(
                    $config->dataDir,$market['account_id'],$market['symbol'])) {
                    $stoppedReason='weekly_reconciliation_required';
                    throw new RuntimeException('Weekly financial discrepancy requires reconciliation.');
                }
                if ($job['operation'] === 'observe' && !self::dispatchCurrent($job, $clock())) {
                    $stoppedReason = 'dispatch_window_expired';
                    throw new RuntimeException('Observation deadline expired.');
                }
                if ($job['operation'] === 'evaluate' && $clock() >= $job['next_evaluation_ms']) {
                    $stoppedReason = 'evaluation_expired';
                    throw new RuntimeException('M5 evaluation is no longer current.');
                }
            };
            $guard($market);
            $ports = $factory === null
                ? self::production($config, $db, $job, $authorization, $qualification, $guard)
                : $factory($config, $db, $job, $authorization, $qualification);
            $guard($market);
            if (!is_array($ports) || !($ports['exchange'] ?? null) instanceof ExchangePort) {
                throw new RuntimeException('Invalid worker exchange.');
            }
            if ($job['operation'] === 'observe') {
                // Never construct a writable journal or run recovery, accounting, strategy or evaluation.
                $status += $observation->read($ports['exchange'], $market, $job['exchange_ids'], $guard);
                $publish('observed', 'market_observed');
                return 0;
            }
            if (!($ports['accounting'] ?? null) instanceof AccountingPort
                || ($job['operation'] === 'evaluate'
                    && (!is_callable($ports['consult'] ?? null) || !is_callable($ports['strategy'] ?? null)))) {
                throw new RuntimeException('Invalid worker dependencies.');
            }
            $journal = new Journal($config->dataDir.'/live');
            $execution = new Execution($journal, $ports['exchange'], $ports['accounting'], $authorization, $qualification, $clock, $guard, $observation, $ports['commercial'] ?? null);
            if ($job['operation'] === 'recover') {
                $publish('recovering', 'recovering_journal');
                if (isset($job['emergency_id'])) {
                    $execution->cancelManaged($market);
                    Emergency::progress($config->dataDir,$job['emergency_id'],'EXECUTING',$job['market']['id']);
                    $publish('recovered','recovered');
                    return 0;
                }
                $result = $execution->recover($market);
                $publish('recovered', $result['status'] === 'recovered' ? 'recovered' : 'nothing_to_recover');
                return 0;
            }
            // Recheck the journal even if the parent inspected an older view before dispatch.
            $previous = $journal->state($market);
            if ($previous !== null && !in_array($previous['phase'], ['complete', 'awaiting_evaluation'], true)) {
                $publish('recovering', 'recovering_journal');
                $execution->recover($market);
            }
            $guard($market);
            if (!self::dispatchCurrent($job, $clock())) { $publish('deferred', 'dispatch_window_expired'); return 0; }
            if (isset($job['news'])) {
                // Verify the checkpoint before Execution can touch any managed order.
                try {
                    $checked=($ports['news']??throw new RuntimeException('Missing news transport.'))();
                    $ports['consult']=static fn(array $market):array=>$checked;
                } catch (Throwable $error) {
                    if (($job['news']['trigger']??null)!=='combined') {
                        $publish('deferred','dispatch_window_expired');
                        return 0;
                    }
                    // A coincident regular slot still has its ordinary consultation.
                }
                $guard($market);
                if (!self::dispatchCurrent($job, $clock())) { $publish('deferred','dispatch_window_expired'); return 0; }
            }
            $publish('evaluating', 'evaluating_slot');
            $result = $execution->evaluate($market, $job['slot_ms'], $job['next_evaluation_ms'], $ports['consult'], $ports['strategy']);
            if (isset($result['retry_after_ms'])) { $status['retry_after_ms']=$result['retry_after_ms']; }
            if (isset($result['backup_result'])) { $status['backup_result']=$result['backup_result']; }
            if (($result['backup_result']??null)==='accepted' && isset($result['backup']['review_ms'])) {
                $status['backup_due_ms']=$result['backup']['review_ms'];
            }
            $reason = $result['status'] ?? 'evaluation_complete';
            if (!in_array($reason, ['duplicate_or_expired_slot', 'expired_slot', 'blocked_shared_currency',
                'blocked_commercial', 'blocked_exchange_information', 'blocked_fee_policy', 'hold', 'expired_signal', 'no_order', 'submitted', 'retained', 'communication_warning'], true)) {
                $reason = 'evaluation_complete';
            }
            $state = str_starts_with($reason, 'blocked_') ? 'blocked'
                : (in_array($reason, ['duplicate_or_expired_slot', 'expired_slot', 'expired_signal'], true) ? 'deferred' : 'completed');
            if ($observation->walletReviewed() && $reason !== 'duplicate_or_expired_slot') {
                $status += $observation->afterEvaluation();
            }
            if ($ports['strategy'] instanceof StrategyProvider && $ports['strategy']->midpoint()!==null) {
                try {
                    \Trademinator\Client\M6\OrderHistory::observeLive($db->pdo(),$config->dataDir,
                        $job['market'],$observation->visible(),$ports['strategy']);
                } catch (Throwable) { /* Queue telemetry is independent of order execution. */ }
                try {
                    \Trademinator\Client\M6\Performance::recordDepth($config->dataDir,$ports['strategy']->valuation());
                } catch (Throwable) { /* A missing estimate never changes execution or triggers a retry. */ }
                try {
                    $detail=\Trademinator\Client\M6\MarketDetail::live($db,$job['market'],$observation->visible(),
                        $ports['strategy']->midpoint(),$status['backup_due_ms']??$job['next_evaluation_ms']);
                    $detail['decision']=\Trademinator\Client\M6\Operations::decision([],['reason'=>$reason,
                        'time_ms'=>$clock(),'backup'=>$result['backup']??[]]);
                    $detailPath=$config->dataDir.'/runtime/detail-'.hash('sha256',$job['market']['id']).'.json';
                    Paths::atomicStatusJson($detailPath,['market'=>$job['market']['id'],'detail'=>$detail]);
                    $status['has_detail']=true;
                } catch (Throwable) { $status['has_detail']=false; }
            }
            $publish($state, $reason);
            return 0;
        } catch (Throwable $error) {
            if ($stoppedReason !== null) {
                $publish(in_array($stoppedReason, ['evaluation_expired', 'dispatch_window_expired'], true) ? 'deferred' : 'revoked', $stoppedReason); return 0;
            }
            if ($lease !== null && !$lease->active()) {
                $publish('revoked', $lease->state()['reason']); return 0;
            }
            if ($error instanceof FinancialPreparationBusy) { $publish('deferred', 'financial_preparation_busy'); return 0; }
            // Raw CCXT/HTTP messages, credentials, balances and order identities never enter status.
            $publish('failed', 'worker_failed');
            return 1;
        } finally {
            // The snapshot reader owns asynchronous resources even when the job stops midway.
            if (is_array($ports) && ($ports['accounting'] ?? null) instanceof Comptability) {
                $ports['accounting']->close();
            }
            if (is_array($ports) && isset($ports['mappingTimer'])) { Loop::cancelTimer($ports['mappingTimer']); }
            if (is_array($ports) && isset($ports['mappings'])) { $ports['mappings']->close(); }
        }
    }

    private static function dispatchCurrent(array $job, int $now): bool
    {
        return $job['slot_ms'] <= $now && $now < $job['dispatch_deadline_ms']
            && ($job['operation'] === 'observe' || $now < $job['next_evaluation_ms']);
    }

    private static function readFile(string $path, int $maximum): string
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || ($size = filesize($path)) === false || $size < 1 || $size > $maximum) {
            throw new RuntimeException('Invalid private worker input.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false || strlen($bytes) !== $size) { throw new RuntimeException('Cannot read private worker input.'); }
        return $bytes;
    }

    private static function job(mixed $job): array
    {
        if (!is_array($job) || ($job['version'] ?? null) !== self::JOB_VERSION
            || !in_array($job['operation'] ?? null, ['evaluate', 'recover', 'observe'], true) || !is_array($job['market'] ?? null)) {
            throw new RuntimeException('Invalid M5 worker job.');
        }
        foreach (['job_id', 'generation', 'config_sha256'] as $field) {
            if (!is_string($job[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $job[$field])) {
                throw new RuntimeException('Invalid M5 worker identity.');
            }
        }
        Journal::market($job['market']);
        if (!ServerApi::identifier($job['market']['id'] ?? null)
            || !array_key_exists('subscription_id', $job['market'])
            || !array_key_exists('checks_per_candle', $job['market'])
            || !in_array($job['market']['state'] ?? null, $job['operation'] === 'evaluate' ? ['ACTIVE'] : ['ACTIVE', 'STOPPING'], true)) {
            throw new RuntimeException('Invalid M5 registered market scope.');
        }
        foreach (['slot_ms', 'dispatch_deadline_ms', 'next_evaluation_ms'] as $field) {
            if (!is_int($job[$field] ?? null) || $job[$field] < 0) { throw new RuntimeException('Invalid M5 job timing.'); }
        }
        if ($job['operation'] === 'observe') {
            $ids = $job['exchange_ids'] ?? null;
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 2
                || $job['dispatch_deadline_ms'] <= $job['slot_ms'] || $job['next_evaluation_ms'] !== 0
                || isset($job['subscription'])) {
                throw new RuntimeException('Invalid observation scope.');
            }
            foreach ($ids as $id) {
                if (!is_string($id) || $id === '' || strlen($id) > 200) { throw new RuntimeException('Invalid observation identity.'); }
            }
            if ($ids !== array_unique($ids, SORT_STRING)) { throw new RuntimeException('Duplicate observation identity.'); }
        }
        if ($job['operation'] === 'evaluate') {
            $subscription = $job['subscription'] ?? null;
            if (!is_array($subscription) || !ServerApi::identifier($subscription['subscription_id'] ?? null)
                || $subscription['subscription_id'] !== $job['market']['subscription_id']
                || ($subscription['exchange'] ?? null) !== $job['market']['exchange']
                || ($subscription['symbol'] ?? null) !== $job['market']['symbol']
                || ($subscription['is_active'] ?? null) !== true
                || !is_string($job['period'] ?? null) || ($subscription['period'] ?? null) !== $job['period']
                || !preg_match('/^[1-9][0-9]{0,5}[mhdw]$/D', $job['period'])
                || Application::periodMs($job['period']) > 2592000000
                || $job['dispatch_deadline_ms'] <= $job['slot_ms']
                || $job['next_evaluation_ms'] <= $job['slot_ms']) {
                throw new RuntimeException('Invalid M5 evaluation subscription or timing.');
            }
        }
        if (isset($job['source_config_file']) || isset($job['source_config_sha256'])) {
            if (!is_string($job['source_config_file'] ?? null) || $job['source_config_file'] === ''
                || !is_string($job['source_config_sha256'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $job['source_config_sha256'])) {
                throw new RuntimeException('Invalid M5 source configuration binding.');
            }
        }
        return $job;
    }

    private static function production(Config $config, Database $db, array $job,
        Authorization $authorization, Qualification $qualification, Closure $lifecycle): array
    {
        $matches = [];
        foreach ($config->exchange['accounts'] as $account) {
            if (!is_string($account['account_id'] ?? null)) {
                throw new RuntimeException('Worker account bindings must be resolved by the supervisor.');
            }
            if ($account['account_id'] === $job['market']['account_id']) { $matches[] = $account; }
        }
        if (count($matches) !== 1 || (isset($matches[0]['exchange']) && $matches[0]['exchange'] !== $job['market']['exchange'])) {
            throw new RuntimeException('Worker account settings do not match the approved scope.');
        }
        $account = $matches[0] + ['exchange' => $job['market']['exchange']];
        if ($job['operation'] === 'observe') {
            return ['exchange' => CcxtExchange::observer($account, $config->exchange['timeout_ms'])];
        }
        $server = new Server($config);
        $mappings = new CoinGeckoMappings($config->serverSettings() + ['data_dir' => $config->dataDir,
            'instance_id' => \Trademinator\Client\M2\CommercialState::instance($config->dataDir)]);
        $accounting = Comptability::create($db, $config->exchange, $account, $config->dataDir, $mappings,
            recoveryOnly: $job['operation'] === 'recover');
        $exchange = CcxtExchange::create($account, $config->exchange['timeout_ms'], $authorization, $qualification, $server,
            lifecycle: $lifecycle);
        if ($job['operation'] === 'recover') {
            $mappingTimer = Loop::addPeriodicTimer(0.1, static fn() => $mappings->tick());
            return compact('accounting', 'exchange', 'mappings', 'mappingTimer');
        }
        $subscription = $job['subscription']['subscription_id'];
        $consult = ServerSignal::fromServer($server, $subscription, $job['period']);
        $strategy = StrategyProvider::create($db, $job['market'], $subscription, $job['period'], $server, $config->exchange['timeout_ms'],($job['backup_suspended']??false)?['policy'=>'main_only']:[]);
        $mappingTimer = Loop::addPeriodicTimer(0.1, static fn() => $mappings->tick());
        $authority = [];
        $commercial = static function (array $market, bool $refresh) use ($server, &$authority): bool {
            if ($refresh) { $authority = \Trademinator\Client\M2\CommercialState::validate($server->commercial()); }
            return \Trademinator\Client\M2\CommercialState::permits($authority, $market['exchange'], $market['symbol'], 'live_trading');
        };
        $news=static function () use ($job,$server,$subscription):array {
            $q=$server->newsQueue()??throw new RuntimeException('News schedule unavailable.');
            $clock=static fn():int=>(int)floor(microtime(true)*1000);
            $exchange=$job['market']['exchange'];
            $symbol=$job['market']['symbol'];
            $q->current($job['news'],'live',$subscription,$exchange,$symbol,$job['period'],$clock());
            $feed=new \Trademinator\Client\M4\LiveFeed($exchange);
            try { $rows=$feed->candles($symbol,$job['period'],2); }
            finally { $feed->close(); }
            $answer=\Trademinator\Client\M4\NewsCheck::request($server,$q,$job['news'],'live',$subscription,
                $exchange,$symbol,$job['period'],$rows,$clock(),$clock,$job['dispatch_deadline_ms']);
            $evidence=$answer['evidence'];
            return ['eligible'=>$evidence['eligible'],'action'=>$evidence['action'],'expires_at_ms'=>$answer['signal']['expires_at_ms'],
                'evidence'=>$evidence,'trigger'=>$answer['trigger'],'news_check_id'=>$answer['news_check_id']];
        };
        return compact('accounting', 'exchange', 'consult', 'strategy', 'mappings', 'mappingTimer', 'commercial','news');
    }
}
