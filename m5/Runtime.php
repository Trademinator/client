<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M2\Emergency;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\Config;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M3\{FinancialLease, FinancialPreparationBusy};
use Trademinator\Client\M4\{Application, MarketChecks};

/** One execution child and at most one independent read-only observer. Network work stays off the daemon loop. */
final class Runtime
{
    private readonly SupervisedChild $execution;
    private readonly SupervisedChild $observer;
    /** @var array<string,MarketChecks> Timers are operational and never affect the execution journal. */
    private array $checks = [];
    private array $evaluations = [];
    private array $reviews = [];
    public function takeReviews():array
    {
        $pending=$this->reviews;
        $this->reviews=[];
        return $pending;
    }
    public function manualReview(string $exchange,string $symbol,string $account):bool
    {
        foreach ($this->markets as $id=>$m) {
            if ($m['state']==='ACTIVE' && $m['exchange']===$exchange && $m['symbol']===$symbol
                && $m['account_id']===$account && $this->owns($m) && $this->qualified($m)) {
                $this->reviews[$id]=['at'=>$this->now(),'manual'=>true];
                return true;
            }
        }
        return false;
    }
    public function drainEvaluations():array
    {
        $events=$this->evaluations;
        $this->evaluations=[];
        return $events;
    }
    private array $periods = [];
    private array $estimates = [];
    private bool $closed = false;
    private array $waitingForFinancial = [];
    private string $generation;
    private ?string $sourceConfigHash;
    private readonly Closure $clock;
    private readonly Qualification $qualification;
    private readonly bool $fixtureQualification;
    private array $consumed = [];
    private array $journal = [];
    private bool $journalUnavailable = false;
    private array $markets = [];
    private bool $marketsUnavailable = false;
    private array $recoveryAttempted = [];
    private int $retryRecoveryAt = 0;
    private array $snapshot = [];

    /** Extra dependencies are offline fixtures, never configurable qualification records. */
    public function __construct(private Config $config, private readonly Database $database,
        private readonly Closure $log, private readonly ?array $workerCommand = null,
        ?Closure $clock = null, ?Qualification $qualification = null,
        private ?array $resolvedExchangeSettings = null, private readonly ?Closure $onWalletReview = null)
    {
        $this->clock = $clock ?? static fn(): int => (int)floor(microtime(true) * 1000);
        $this->execution = new SupervisedChild($this->clock);
        $this->observer = new SupervisedChild($this->clock);
        $this->fixtureQualification = $qualification !== null;
        $this->qualification = $qualification ?? Qualification::durable($config->dataDir,
            fn():array => $this->resolvedExchangeSettings ?? $this->config->exchange);
        $this->generation = bin2hex(random_bytes(32));
        $this->sourceConfigHash = $config->sourceSha256;
        $this->revokeAbandonedLeases();
        $this->publish();
    }
    private function now(): int { return ($this->clock)(); }
    private static function key(array $market): string
    {
        return hash('sha256', ($market['account_id'] ?? '')."\0".($market['exchange'] ?? '')."\0".($market['symbol'] ?? ''));
    }
    private function configHash(Config $config): ?string
    {
        if ($config->sourceFile === null) { return null; }
        $hash = @hash_file('sha256', $config->sourceFile);
        return is_string($hash) ? $hash : null;
    }
    public function owns(array $market): bool
    {
        if (!$this->config->liveExecution['enabled']) { return false; }
        foreach ($this->config->liveExecution['scopes'] as $scope) {
            if (self::key($scope) === self::key($market)) { return true; }
        }
        return false;
    }
    private function qualified(array $market): bool
    {
        try {
            (new Authorization($this->config->liveExecution))->requireWrite($market);
            if ($this->config->sourceFile!==null&&$this->configHash($this->config)!==$this->sourceConfigHash) { return false; }
            $this->qualification->requireQualified($market); return true;
        } catch (Throwable) { return false; }
    }
    public function ready(array $context): bool
    {
        $market = $context['market'] ?? [];
        if ($this->closed || !$this->owns($market) || $this->execution->busy() || Emergency::blocked($this->config->dataDir,$market)) { return false; }
        if (!$this->qualified($market)) { return true; }
        $this->refreshLocal();
        if ($this->journalUnavailable || $this->conflictingRecovery($market)) { return false; }
        if (!$this->financialReady($market['account_id'])) { $this->result('deferred', 'financial_preparation_busy'); return false; }
        return true;
    }

    /** A claimed slot is consumed once; no evaluation backlog or automatic retry. */
    public function dispatch(array $context): void
    {
        $market = $context['market'] ?? [];
        $slot = $context['slot']['at_ms'] ?? null;
        $deadline = $context['slot']['deadline_ms'] ?? null;
        $next = $context['next_evaluation_ms'] ?? null;
        if ($this->closed || !$this->owns($market)) { return; }
        $key = self::key($market);
        if (!is_int($slot) || !is_int($deadline) || !is_int($next) || $slot < 0) { $this->result('blocked', 'invalid_dispatch'); return; }
        if ($slot <= ($this->consumed[$key] ?? -1)) { $this->result('blocked', 'duplicate_slot'); return; }
        $this->consumed[$key] = $slot;
        if (!$this->qualified($market)) { $this->result('unqualified', 'reviewed_qualification_required'); return; }
        $now = $this->now();
        if ($slot > $now || $deadline <= $now || $next <= $now) { $this->result('blocked', 'expired_slot'); return; }
        if ($this->execution->busy()) { $this->result('deferred', 'worker_busy'); return; }
        $this->refreshLocal();
        $current = $this->markets[$market['id'] ?? ''] ?? null;
        $subscription = $context['subscription'] ?? null;
        if ($current === null || !$this->sameMarket($market, $current) || $current['state'] !== 'ACTIVE'
            || !is_array($subscription) || ($subscription['subscription_id'] ?? null) !== $current['subscription_id']
            || ($subscription['is_active'] ?? null) !== true || ($subscription['exchange'] ?? null) !== $current['exchange']
            || ($subscription['symbol'] ?? null) !== $current['symbol'] || !$this->supportedPeriod($context['period'] ?? null)) {
            $this->result('blocked', 'market_scope_changed'); return;
        }
        if ($this->journalUnavailable || $this->conflictingRecovery($market)) { $this->result('recovery_required', 'journal_recovery_required'); return; }
        if ($slot <= (int)($this->journal[$key]['slot'] ?? -1)) { $this->result('blocked', 'duplicate_slot'); return; }
        $this->start('evaluate', $current, $subscription, $context['period'], $slot, $deadline, $next,
            isset($context['news'])?['news'=>$context['news']]:[]);
        $this->publish();
    }
    /** Probe only. The child must reacquire the same account lease before I/O. */
    private function financialReady(string $id): bool
    {
        try { $lease = FinancialLease::acquire($this->database,[$id]); $lease->close(); return true; }
        catch (FinancialPreparationBusy) { $this->waitingForFinancial[$id]=true; return false; }
        catch (Throwable) { return false; }
    }
    public function reservedAccounts():array
    {
        $reserved=$this->waitingForFinancial;
        $account=$this->execution->job()['market']['account_id']??null;
        if ($account!==null) { $reserved[$account]=true; }
        return $reserved;
    }
    public function deferFinancialStart(): bool { return $this->hasWorker() || $this->waitingForFinancial; }
    public function hasWorker(): bool { return $this->execution->busy(); }
    private function revokeAbandonedLeases(): void
    {
        // Application constructs this supervisor under the exclusive M1 daemon lock.
        // A previous daemon may have exited without cleaning up its private child.
        $base = $this->config->dataDir.'/runtime';
        if (is_link($base)) { throw new RuntimeException('Unsafe execution runtime directory.'); }
        foreach (glob($base.'/execution-*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (!preg_match('/^execution-[a-f0-9]{32}$/D', basename($directory)) || is_link($directory)) { continue; }
            $path = $directory.'/lease.json';
            if ((file_exists($path) || is_link($path)) && !@unlink($path)) { throw new RuntimeException('Cannot revoke abandoned execution lease.'); }
        }
    }
    private function result(string $state, string $reason): void { $this->execution->result($state, $reason); $this->publish(); }
    private function supportedPeriod(mixed $period): bool
    {
        if (!is_string($period) || !preg_match('/^([1-9][0-9]{0,6})([mhdw])$/D', $period, $match)) { return false; }
        return (int)$match[1] * ['m' => 60000, 'h' => 3600000, 'd' => 86400000, 'w' => 604800000][$match[2]] <= 2592000000;
    }
    private function sameMarket(array $left, array $right): bool
    {
        foreach (['id', 'account_id', 'exchange', 'symbol', 'subscription_id', 'checks_per_candle'] as $field) {
            if (($left[$field] ?? null) !== ($right[$field] ?? null)) { return false; }
        }
        return true;
    }
    private function recoveryPhase(array $row): bool
    {
        return in_array($row['phase'] ?? null, ['reconciling', 'reconciled', 'submitting_main', 'submitting_backup', 'uncertain'], true);
    }
    private function conflictingRecovery(array $market): bool
    {
        foreach ($this->journal as $row) {
            if (!$this->recoveryPhase($row) || $row['account_id'] !== ($market['account_id'] ?? null)
                || $row['exchange'] !== ($market['exchange'] ?? null)) { continue; }
            if (array_intersect(explode('/', $row['symbol']), explode('/', $market['symbol'])) !== []) { return true; }
        }
        return false;
    }
    /** Hold STOPPING independently of enablement until authoritative M3 terminal evidence exists. */
    public function pending(array $market): bool { return $this->pendingBatch([$market])[$market['id']]; }

    public function pendingBatch(array $markets):array
    {
        $out=array_fill_keys(array_column($markets,'id'),true);
        $path=$this->config->dataDir.'/live/live-orders.sqlite';clearstatcache(true,$path);
        if (is_link(dirname($path)) || is_link($path)) { return $out; }
        $exists=is_file($path);
        if ($exists) { $this->refreshLocal();if ($this->journalUnavailable) { return $out; } }
        $checks=[];$requests=[];
        foreach($markets as $market) {
            if ($this->execution->job()!==null && self::key($market)===self::key($this->execution->job()['market'])) { continue; }
            $row=$exists?($this->journal[self::key($market)]??null):null;
            if ($row===null || ($row['phase']??null)==='complete') { $out[$market['id']]=false;continue; }
            if ($this->recoveryPhase($row) || ($row['phase']??null)!=='awaiting_evaluation' || ($row['exchange_ids']??[])===[]) { continue; }
            $checks[$market['id']]=[$market,$row];
            foreach($row['exchange_ids'] as $id) { $requests[]=['account'=>$market['account_id'],'market'=>$market['id'],'id'=>$id]; }
        }
        if (!$checks) { return $out; }
        try {
            $proof=$this->readM3(function(PDO $db)use($checks,$requests):array {
                $own=!$db->inTransaction();if ($own) { $db->beginTransaction(); }
                try {
                    $q=$db->prepare('SELECT id,revision,reconciled_revision,reconciled_at FROM exchange_accounts WHERE id IN (SELECT value FROM json_each(?))');
                    $q->execute([json_encode(array_values(array_unique(array_map(fn($x)=>$x[0]['account_id'],$checks))),JSON_THROW_ON_ERROR)]);
                    $accounts=[];foreach($q->fetchAll() as $a) { $accounts[$a['id']]=$a; }$q->closeCursor();
                    $proof=[];
                    foreach($checks as $id=>[$market,$row]) {
                        $a=$accounts[$market['account_id']]??null;
                        $proof[$id]=$a!==null && $a['reconciled_revision']!==null && $a['revision']===$a['reconciled_revision']
                            && is_string($a['reconciled_at']) && $this->timestamp($a['reconciled_at'])>=(int)$row['updated_at_ms'];
                    }
                    $q=$db->prepare("SELECT json_extract(r.value,'$.market') AS requested_market,o.status FROM json_each(?) r
                        LEFT JOIN orders o ON o.account_id=json_extract(r.value,'$.account') AND o.exchange_order_id=json_extract(r.value,'$.id') AND o.market_id=json_extract(r.value,'$.market')");
                    $q->execute([json_encode($requests,JSON_THROW_ON_ERROR)]);
                    while($r=$q->fetch()) { if (!in_array($r['status'],['filled','cancelled','expired','rejected'],true)) { $proof[$r['requested_market']]=false; } }$q->closeCursor();
                    return $proof;
                } finally { if ($own) { $db->commit(); } }
            });
            foreach($proof as $id=>$ready) { $out[$id]=!$ready; }
        } catch(Throwable) { /* Missing or inconsistent evidence keeps STOPPING. */ }
        return $out;
    }
    public function commercialOutstanding(): array
    {
        $this->refreshLocal();
        if ($this->marketsUnavailable || $this->journalUnavailable) { return ['*']; }
        $result = [];
        foreach ($this->markets as $market) {
            $outstanding = $this->pending($market);
            try {
                $q = $this->database->pdo()->prepare("SELECT 1 FROM orders WHERE account_id=? AND market_id=? AND status IN ('open','partially_filled') LIMIT 1");
                $q->execute([$market['account_id'], $market['id']]);
                $outstanding = $outstanding || (bool)$q->fetchColumn();
            } catch (Throwable) { $outstanding = true; }
            if ($outstanding) { $result[] = $market['exchange'].'|'.$market['symbol']; }
        }
        return $result;
    }

    private function timestamp(string $value): int
    {
        $date = new \DateTimeImmutable($value);
        return (int)$date->format('U') * 1000 + intdiv((int)$date->format('u'), 1000);
    }
    private function readM3(callable $read): mixed
    {
        // Restore the shared process-local connection's normal write timeout before returning to M1/M3.
        $db = $this->database->pdo(); $timeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout=0');
        try { return $read($db); } finally { $db->exec('PRAGMA busy_timeout='.$timeout); }
    }
    /** No Journal constructor: no migrations, file creation or SQLite busy wait in the parent. */
    private function refreshLocal(): void
    {
        try {
            $rows = $this->readM3(static fn(PDO $db): array => $db->query('SELECT m.id,m.account_id,a.exchange,m.symbol,m.state,m.subscription_id,m.checks_per_candle FROM markets m JOIN exchange_accounts a ON a.id=m.account_id')->fetchAll());
            $this->markets = array_column($rows, null, 'id');
            $this->marketsUnavailable = false;
        } catch (Throwable) { $this->markets = []; $this->marketsUnavailable = true; }
        $this->journal = []; $this->journalUnavailable = false;
        $path = $this->config->dataDir.'/live/live-orders.sqlite';
        if (is_link(dirname($path))) { $this->journalUnavailable = true; return; }
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) { return; }
        try {
            if (is_link($path) || !is_file($path)) { throw new RuntimeException('Unsafe journal.'); }
            $reader = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $reader->exec('PRAGMA busy_timeout=0; PRAGMA query_only=ON');
            if ($reader->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='live_orders'")->fetchColumn()
                && (int)$reader->query('SELECT COUNT(*) FROM live_orders')->fetchColumn()>0) {
                throw new RuntimeException('Legacy execution journal requires review.');
            }
            $rows = $reader->query('SELECT account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms FROM market_cycles LIMIT 4097')->fetchAll();
            if (count($rows) > 4096) { throw new RuntimeException('Journal exceeds supervision bound.'); }
            foreach ($rows as $row) {
                Journal::market($row);
                if (!in_array($row['phase'], ['reconciling','reconciled','submitting_main','submitting_backup','awaiting_evaluation','uncertain','complete'], true)) { throw new RuntimeException('Invalid journal phase.'); }
                $row['exchange_ids'] = json_decode($row['exchange_ids'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($row['exchange_ids']) || !array_is_list($row['exchange_ids'])) { throw new RuntimeException('Invalid journal IDs.'); }
                foreach ($row['exchange_ids'] as $id) { if (!is_string($id) || $id === '' || strlen($id) > 200) { throw new RuntimeException('Invalid journal ID.'); } }
                $this->journal[self::key($row)] = $row;
            }
        } catch (Throwable) { $this->journalUnavailable = true; }
    }
    private array $emergencyRetry=[];

    private function emergencyWork():void
    {
        $dir=$this->config->dataDir;
        $state=Emergency::read($dir);
        foreach ($state['rules'] as $id=>$rule) {
            if (!in_array($rule['action'],Emergency::CANCEL,true) || ($state['progress'][$id]??null)==='COMPLETED') { continue; }
            $pending=$this->marketsUnavailable || $this->journalUnavailable;
            $covered=[];
            foreach ($this->markets as $market) {
                if (!Emergency::matches($rule,$market)) { continue; }
                $key=self::key($market);
                if (isset($state['done'][$id][$market['id']])) { $covered[$key]=true; continue; }
                if (!$this->owns($market)) { continue; }
                if (!$this->qualified($market) || !in_array($market['state'],['ACTIVE','STOPPING'],true)) {
                    if (($this->journal[$key]['phase']??'complete')!=='complete') { $pending=true; }
                    continue;
                }
                $pending=true;
                if (($this->emergencyRetry[$id][$key]??0)>$this->now()) { continue; }
                if (!$this->financialReady($market['account_id'])) { return; }
                $this->emergencyRetry[$id][$key]=$this->now()+30000;
                Emergency::progress($dir,$id,'EXECUTING');
                $this->start('recover',$market,null,null,0,0,0,['emergency_id'=>$id]);
                return;
            }
            foreach ($this->journal as $key=>$row) {
                if (Emergency::matches($rule,$row) && $row['phase']!=='complete' && !isset($covered[$key])) { $pending=true; }
            }
            $next=$pending?'PARTIAL':'COMPLETED';
            if (($state['progress'][$id]??'')!==$next) { Emergency::progress($dir,$id,$next); }
        }
    }

    public function tick(): void
    {
        $this->waitingForFinancial = [];
        if ($this->config->liveExecution['enabled'] || $this->execution->busy() || is_file($this->config->dataDir.'/live/live-orders.sqlite')) { $this->refreshLocal(); }
        $this->supervise($this->execution);
        $this->supervise($this->observer);
        if (!$this->closed && !$this->execution->busy()) { $this->emergencyWork(); }
        if (!$this->closed && !$this->execution->busy() && !$this->journalUnavailable && $this->now() >= $this->retryRecoveryAt) {
            foreach ($this->markets as $market) {
                $key = self::key($market); $row = $this->journal[$key] ?? null;
                if (Emergency::blocked($this->config->dataDir,$market) || $row === null || !$this->recoveryPhase($row) || !$this->owns($market) || !$this->qualified($market)
                    || !in_array($market['state'], ['ACTIVE', 'STOPPING'], true)) { continue; }
                $fingerprint = (int)$row['slot'];
                if (($this->recoveryAttempted[$key] ?? null) === $fingerprint) { continue; }
                if (!$this->financialReady($market['account_id'])) { $this->execution->result('deferred', 'financial_preparation_busy'); break; }
                $this->recoveryAttempted[$key] = $fingerprint;
                $this->start('recover', $market, null, null, 0, 0, 0); break;
            }
        }
        if (!$this->closed && $this->config->liveExecution['enabled'] && !$this->journalUnavailable) {
            $this->observeDue();
        }
        $this->publish();
    }

    /** M2 alone selects the next evaluation. These checks never claim a slot. */
    public function scheduleObservation(array $market, string $period, int $nextEvaluationMs): void
    {
        if ($this->closed || !$this->owns($market) || ($market['state'] ?? null) !== 'ACTIVE'
            || !$this->supportedPeriod($period) || $nextEvaluationMs <= 0) { return; }
        $id = $market['id'];
        $checks = $this->checksFor($market);
        if (($this->periods[$id] ?? null) !== $period) {
            $checks->reschedule(Application::periodMs($period), $this->now());
            $this->periods[$id] = $period;
        }
        $checks->plan($nextEvaluationMs);
    }

    public function requestCheck(string $reason, ?string $exchange = null, ?string $accountId = null): void
    {
        if ($this->closed || !$this->config->liveExecution['enabled'] || !in_array($reason, ['refresh','wallet'], true)) { return; }
        foreach ($this->markets as $market) {
            if (($exchange !== null && $market['exchange'] !== $exchange)
                || ($accountId !== null && $market['account_id'] !== $accountId)
                || !$this->owns($market) || !in_array($market['state'], ['ACTIVE','STOPPING'], true)) { continue; }
            $this->checksFor($market)->request($reason);
        }
    }

    private function checksFor(array $market): MarketChecks
    {
        $id = $market['id'];
        if (isset($this->checks[$id])) { return $this->checks[$id]; }
        // No candle-based reads until M2 supplies a valid schedule. Restore a known
        // partial on restart even for STOPPING, where there is no M2 timetable.
        $checks = new MarketChecks(60000, $this->now());
        $checks->unschedule();
        try {
            $partial = $this->readM3(static function (PDO $db) use ($market): bool {
                $query = $db->prepare("SELECT 1 FROM orders WHERE account_id=? AND market_id=? AND status='partially_filled' LIMIT 1");
                $query->execute([$market['account_id'], $market['id']]);
                return (bool)$query->fetchColumn();
            });
            $checks->orders($partial, $this->now());
        } catch (Throwable) { /* A busy ledger cannot establish a partial. The next wallet read will check it. */ }
        return $this->checks[$id] = $checks;
    }

    private function observeDue(): void
    {
        foreach ($this->markets as $id => $market) {
            if (!$this->owns($market) || $market['state'] === 'STOPPED') {
                unset($this->checks[$id], $this->periods[$id], $this->estimates[$id]);
                continue;
            }
            $checks = $this->checksFor($market);
            if ($market['state'] === 'STOPPING') {
                $checks->unschedule();
                unset($this->periods[$id]);
            }
        }
        if ($this->observer->busy()) { return; }
        $now = $this->now();
        $selected = null;
        foreach ($this->checks as $id => $checks) {
            $market = $this->markets[$id] ?? null;
            $due = $checks->due($now);
            if (!$due || $market === null || !in_array($market['state'], ['ACTIVE','STOPPING'], true)
                || !$this->owns($market) || !$this->qualified($market) || $this->conflictingRecovery($market)
                || ($this->execution->job()['market']['account_id'] ?? null) === $market['account_id']) { continue; }
            $selected ??= $id;
            if (array_intersect($due, ['pre_evaluation','post_evaluation','before_fill','after_fill'])) {
                $selected = $id;
                break;
            }
        }
        if ($selected === null) { return; }
        // Rotate equally urgent candidates. A slow private request cannot block an evaluation.
        $checks = $this->checks[$selected];
        unset($this->checks[$selected]);
        $this->checks[$selected] = $checks;
        $market = $this->markets[$selected];
        $row = $this->journal[self::key($market)] ?? null;
        $ids = ($row['phase'] ?? null) === 'awaiting_evaluation' ? $row['exchange_ids'] : [];
        $this->start('observe', $market, null, $this->periods[$selected] ?? null, $now, $now + 30000, 0,
            ['exchange_ids' => $ids, 'reasons' => $checks->consume($now)]);
    }

    private function start(string $operation, array $market, ?array $subscription, ?string $period, int $slot, int $deadline, int $next,
        array $extra = []): void
    {
        if ($operation==='evaluate' && Emergency::blocked($this->config->dataDir,$market)) { return; }
        if ($operation==='evaluate' && \Trademinator\Client\M3\WeeklyReview::blocked(
            $this->config->dataDir,$market['account_id'],$market['symbol'])) {
            $this->result('blocked','weekly_reconciliation_required');
            return;
        }
        $child = $operation === 'observe' ? $this->observer : $this->execution;
        if ($this->config->sourceFile !== null && ($this->sourceConfigHash === null || $this->configHash($this->config) !== $this->sourceConfigHash)) {
            $child->result('blocked', 'configuration_changed'); return;
        }
        if ($child === $this->execution && ($this->observer->job()['market']['account_id'] ?? null) === $market['account_id']) {
            $this->observer->revoke('execution_started');
        }
        if ($operation==='evaluate' && ($this->backupFailures[self::key($market)]['until']??0)>$this->now()) {
            $extra['backup_suspended']=true;
        }
        $values = $this->config->toArray();
        $values['exchange'] = $this->resolvedExchangeSettings ?? $values['exchange'];
        $job = ['version' => 'm5-worker-v1', 'job_id' => bin2hex(random_bytes(32)), 'generation' => $this->generation,
            'operation' => $operation, 'market' => $market, 'subscription' => $subscription, 'period' => $period,
            'slot_ms' => $slot, 'dispatch_deadline_ms' => $deadline, 'next_evaluation_ms' => $next] + $extra;
        if ($this->config->sourceFile !== null) {
            $job['source_config_file'] = $this->config->sourceFile;
            $job['source_config_sha256'] = $this->sourceConfigHash;
        }
        $started = $child->start($this->config->dataDir.'/runtime', $values, $job, $this->workerCommand);
        if ($started && $operation==='evaluate') { $this->evaluations[]=$market['account_id']; }
        if ($started && $child === $this->execution) {
            $this->emit('info', 'execution_worker_started', [
                'operation' => $operation, 'market_id' => $market['id'],
                'exchange' => $market['exchange'], 'symbol' => $market['symbol'],
            ], 'Execution work was delegated to the supervised child.');
        }
    }

    private array $backupFailures=[];

    private function supervise(SupervisedChild $child): void
    {
        $job = $child->job();
        if ($job === null) { return; }
        $market = $this->markets[$job['market']['id']] ?? null;
        $validState = $job['operation'] === 'evaluate' ? ['ACTIVE'] : ['ACTIVE', 'STOPPING'];
        if (!$child->revoked() && ($market === null || !$this->sameMarket($market, $job['market'])
            || !in_array($market['state'], $validState, true) || !$this->owns($market) || !$this->qualified($market))) {
            $child->revoke('market_scope_changed');
        }
        if (!$child->revoked() && $this->config->sourceFile !== null && $this->configHash($this->config) !== $this->sourceConfigHash) {
            $child->revoke('configuration_changed');
        }
        $result = $child->poll();
        if ($result === null) { return; }
        if (($child->status()['state'] ?? null) === 'deferred' && $job['operation'] === 'recover') {
            unset($this->recoveryAttempted[self::key($job['market'])]);
            $this->retryRecoveryAt = $this->now() + 1000;
        }
        if ($child === $this->execution) { $this->refreshLocal(); }
        if ($market === null || $this->closed || $job['generation'] !== $this->generation) { return; }
        if ($child === $this->observer) {
            $this->observed($market, $job, $result);
            return;
        }
        $key=self::key($market);
        if (($result['reason']??null)==='communication_warning') {
            $this->emit('warning','intelligence_unavailable',['symbol'=>$market['symbol'],'exchange'=>$market['exchange']],
                'Server communication failed. Order monitoring continues.');
        }
        if (isset($result['backup_result'])) {
            $now=$this->now();
            $failure=BackupPolicy::update($this->backupFailures[$key]??null,$result,$now);
            if (!$failure) { unset($this->backupFailures[$key]); }
            else {
                $this->backupFailures[$key]=$failure;
                if ($failure['until']>$now) {
                    $this->emit('warning','backup_suspended',['symbol'=>$market['symbol'],'exchange'=>$market['exchange'],
                        'reason'=>$failure['kind'],'retry_after_ms'=>$failure['kind']==='single_order'?null:$failure['until']-$now],
                        'Backup suspended for this market. Main remains eligible.');
                }
            }
        }
        if (($result['wallet_reviewed'] ?? null) === true) {
            $this->requestCheck('wallet', $market['exchange'], $market['account_id']);
            try { $this->onWalletReview?->__invoke($market['exchange'], $market['account_id']); }
            catch (Throwable) { /* An auxiliary paper refresh must not disrupt live supervision. */ }
        }
        if (($result['state'] ?? null) === 'failed' && ($result['partial'] ?? null) === true) {
            $this->checksFor($market)->orders(true, $result['updated_at_ms']);
        }
        if ($job['operation'] === 'evaluate' && ($result['state'] ?? null) === 'completed') {
            $checks = $this->checksFor($market);
            $checks->evaluated($result['updated_at_ms']);
            if (($result['has_detail']??false)===true) {
                $this->emit('info','live_market_evaluated',['market_id'=>$market['id'],'symbol'=>$market['symbol'],
                    'exchange'=>$market['exchange'],'account_id'=>$market['account_id'],'result'=>$result['reason']??'completed'],
                    'Live order evaluation completed.');
            }
            $review=$result['backup_due_ms']??null;
            if (is_int($review) && $review>$this->now() && $review<$job['next_evaluation_ms']) {
                $this->reviews[$market['id']]??=['at'=>$review,'manual'=>false];
            }
            if (is_bool($result['partial'] ?? null) && is_array($result['fill_estimates_ms'] ?? null)) {
                $estimates = array_intersect_key($result['fill_estimates_ms'], [0, 1]);
                $this->estimates[$market['id']] = $estimates;
                $checks->orders($result['partial'], $result['updated_at_ms'], $estimates);
            }
        }
    }

    private function observed(array $market, array $job, array $result): void
    {
        $id = $market['id'];
        $context = ['market_id' => $id, 'exchange' => $market['exchange'], 'symbol' => $market['symbol'],
            'reasons' => $job['reasons']];
        if (($result['state'] ?? null) !== 'observed' || !is_bool($result['partial'] ?? null)
            || !is_bool($result['open'] ?? null) || !is_array($result['open_indices'] ?? null)
            || !array_is_list($result['open_indices'])) {
            // One unresolved order must not hide a confirmed partial in another order.
            if (($result['partial'] ?? null) === true) { $this->checksFor($market)->orders(true, $result['updated_at_ms']); }
            if (($this->observer->status()['state'] ?? null) !== 'revoked') {
                $this->emit('warning', 'live_market_check_failed', $context, 'Read-only order status unavailable.');
            }
            return;
        }
        $open = array_filter($result['open_indices'], static fn(mixed $index): bool => is_int($index) && isset($job['exchange_ids'][$index]));
        $estimates = array_intersect_key($this->estimates[$id] ?? [], array_flip($open));
        $this->estimates[$id] = $estimates;
        $this->checksFor($market)->orders($result['partial'], $result['updated_at_ms'], $estimates);
        $this->emit('info', 'live_market_event', $context + ['partial' => $result['partial'], 'open' => $result['open']],
            'Read-only order status checked.');
    }

    private function emit(string $level, string $name, array $context, string $message): void
    {
        try { ($this->log)($level, $name, $context, $message); }
        catch (Throwable) { /* A telemetry failure cannot alter supervision or the dispatch window. */ }
    }

    /** M2 calls this immediately when the pinned subscription, period, schedule or freshness changes. */
    public function invalidate(string $marketId): void
    {
        if (isset($this->checks[$marketId])) {
            $this->checks[$marketId]->unschedule();
            unset($this->reviews[$marketId],$this->periods[$marketId]);
        }
        if (($this->observer->job()['market']['id'] ?? null) === $marketId) { $this->observer->revoke('market_context_invalidated'); }
        $job = $this->execution->job();
        if ($job !== null && $job['operation'] === 'evaluate' && $job['market']['id'] === $marketId) {
            $this->execution->revoke('market_context_invalidated'); $this->publish();
        }
    }
    public function reconfigure(Config $config, ?array $resolvedExchangeSettings = null): void
    {
        if ($this->closed) { throw new RuntimeException('Cannot reload a stopped execution supervisor.'); }
        $generation = bin2hex(random_bytes(32)); $hash = $config->sourceSha256;
        $this->execution->revoke('configuration_reloaded');
        $this->observer->revoke('configuration_reloaded');
        $this->checks = $this->periods = $this->estimates = [];
        $this->config = $config; $this->generation = $generation; $this->sourceConfigHash = $hash;
        $this->resolvedExchangeSettings = $resolvedExchangeSettings;
        $this->recoveryAttempted = []; $this->retryRecoveryAt = 0;
        $this->publish();
    }
    public function stop(): void
    {
        $this->closed = true; $this->execution->revoke('supervisor_stopped'); $this->observer->revoke('supervisor_stopped'); $this->publish();
    }
    public function close(): void
    {
        $this->stop();
        $deadline = microtime(true) + 1.25;
        while (($this->execution->busy() || $this->observer->busy()) && microtime(true) < $deadline) {
            $this->supervise($this->execution);
            $this->supervise($this->observer);
            if ($this->execution->busy() || $this->observer->busy()) { usleep(10000); }
        }
        $this->publish();
    }
    public function monitor(array $market):array
    {
        $phase=$this->journal[self::key($market)]['phase']??null;
        $ids=$this->journal[self::key($market)]['exchange_ids']??[];
        $failure=$this->backupFailures[self::key($market)]??null;
        $paused=($failure['until']??0)>$this->now();
        return ['weekly_blocked'=>\Trademinator\Client\M3\WeeklyReview::blocked($this->config->dataDir,$market['account_id'],$market['symbol']),
            'backup_warning'=>$paused?($failure['kind']==='single_order'?'backup_disabled':'backup_cooldown'):null,
            'backup_until_ms'=>$paused && $failure['kind']!=='single_order'?$failure['until']:null,'pending_ids'=>$ids,'phase'=>$phase,'managed'=>$this->owns($market),'qualified'=>$this->owns($market) && $this->qualified($market)];
    }

    private function publish(): void
    {
        $qualified = 0;
        foreach ($this->config->liveExecution['scopes'] as $scope) { if ($this->qualified($scope)) { $qualified++; } }
        $recovery = count(array_filter($this->journal, fn(array $row): bool => $this->recoveryPhase($row)));
        $state = $this->closed ? (!$this->execution->busy() && !$this->observer->busy() ? 'stopped' : 'stopping')
            : (!$this->config->liveExecution['enabled'] ? 'disabled'
                : ($qualified === 0 ? 'unqualified' : ($this->execution->busy()
                    ? ($this->execution->revoked() ? 'revoking' : ($this->execution->job()['operation'] === 'recover' ? 'recovering' : 'running'))
                    : ($this->journalUnavailable || $recovery > 0 ? 'recovery_required'
                        : (($this->execution->status()['state'] ?? null) === 'deferred' ? 'waiting_for_reconciliation' : 'waiting_for_schedule')))));
        $this->snapshot = ['enabled' => $this->config->liveExecution['enabled'], 'state' => $state,
            'live_order_execution' => !$this->fixtureQualification && !$this->closed && $qualified > 0,
            'writes_enabled' => !$this->fixtureQualification && !$this->closed && $qualified > 0,
            'qualification_source' => $this->fixtureQualification ? 'offline_fixture' : 'reviewed_records_required',
            'scope_count' => count($this->config->liveExecution['scopes']), 'qualified_scope_count' => $qualified,
            'worker_count' => (int)$this->execution->busy(), 'max_workers' => 1,
            'observer_count' => (int)$this->observer->busy(), 'last_observer' => $this->observer->status(),
            'recovery_required_count' => $recovery, 'journal_available' => !$this->journalUnavailable,
            'last_worker' => $this->execution->status()];
    }
    public function status(): array { return $this->snapshot; }
}
