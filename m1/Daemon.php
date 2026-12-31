<?php

declare(strict_types=1);

namespace Trademinator\Client\M1;

use RuntimeException;
use Throwable;
use Trademinator\Client\M6\{Foundation, LogArchive, Resources, Visibility, VisualJobs};

/** Local core loop with nonblocking M2 reads. It never submits exchange orders. */
final class Daemon
{
    private ?\Closure $ownerCheck=null;
    public function setOwnerCheck(\Closure $check):void { $this->ownerCheck=$check; }
    private function owner():bool { return $this->ownerCheck!==null && ($this->ownerCheck)()===true; }
    private readonly Paths $paths;
    private readonly string $runId;
    private ?\Closure $onTick;
    private ?\Closure $statusProvider;
    private ?\Closure $onReload;
    private ?\Closure $eventSink;
    private ?\Closure $commandHandler = null;
    private ?\Closure $shutdownHandler = null;
    private ?\Closure $stopHandler = null;
    private ?Foundation $foundation = null;
    private ?LogArchive $archive = null;
    private ?Control $control = null;
    private bool $stopping = false;
    private string $state = 'created';
    private float $started = 0;
    private int $configGeneration = 1;
    private int $ticks = 0;
    private ?\Trademinator\Client\M5\CalibrationWorker $competition=null;
    private bool $recovered = false;
    private ?string $lastError = null;
    private array $componentStatus = [];
    private ?LogWriter $logWriter=null;
    private float $componentAt=0;
    private float $statusAt=0;
    private ?string $statusDigest=null;

    public function __construct(private Config $config, ?callable $onTick = null, ?callable $statusProvider = null, ?callable $onReload = null, ?callable $eventSink = null, private readonly ?\Closure $marketRefresh = null)
    {
        $this->paths = new Paths($config);
        $this->runId = bin2hex(random_bytes(12));
        $this->onTick = $onTick === null ? null : \Closure::fromCallable($onTick);
        $this->statusProvider = $statusProvider === null ? null : \Closure::fromCallable($statusProvider);
        $this->onReload = $onReload === null ? null : \Closure::fromCallable($onReload);
        $this->eventSink = $eventSink === null ? null : \Closure::fromCallable($eventSink);
    }

    public function setHandler(callable $handler): void { $this->commandHandler = \Closure::fromCallable($handler); }
    public function setShutdownHandler(callable $handler): void { $this->shutdownHandler = \Closure::fromCallable($handler); }
    /** Revoke worker permission immediately; final shutdown performs bounded cleanup. */
    public function setStopHandler(callable $handler): void { $this->stopHandler = \Closure::fromCallable($handler); }
    public function config(): Config { return $this->config; }

    public function run(int $seconds = 0): int
    {
        if ($seconds < 0) { throw new RuntimeException('Run duration cannot be negative.'); }
        if ($this->state !== 'created') { throw new RuntimeException('A daemon instance can run only once.'); }
        $lock = $this->paths->acquireLock();
        Diagnostics::start($this->config->dataDir, 'daemon');
        $exitCode = 0;
        $this->started = hrtime(true) / 1e9;
        $this->state = 'starting';
        $signals = [];
        try {
            $this->foundation = new Foundation($this->config, $this->status(...), $this->marketRefresh, fn(string $command, array $args): array => $this->dispatch($command, $args, true),$this->owner(...));
            if (!$this->config->legacyRotation) {
                $this->archive = new LogArchive($this->paths->logDir, $this->config->logging);
            }
            $this->log('info', 'daemon_starting', ['pid' => getmypid(), 'mode' => $this->config->serverUrl === '' ? 'local_core' : 'server_intelligence'], 'Starting Trademinator Client.');
            if (is_file($this->paths->statusFile)) {
                $previous = json_decode((string) file_get_contents($this->paths->statusFile), true);
                $this->recovered = is_array($previous) && in_array($previous['state'] ?? '', ['running', 'starting', 'stopping', 'failed'], true);
            }
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                foreach ([SIGTERM, SIGINT] as $signal) {
                    $signals[$signal] = pcntl_signal_get_handler($signal);
                    pcntl_signal($signal, function (int $signal): void { $this->stop(); });
                }
            }
            $this->writeStatus();
            // Initialize and verify storage while the exclusive data-directory lock is held.
            $this->tick();
            $this->control = new Control($this->paths, fn(string $command, array $args): array => $this->dispatch($command, $args));
            try {
                $this->foundation->start();
                $web = $this->foundation->overview();
                if ($web['state'] === 'listening') {
                    $this->log('info', 'web_ui_ready', $web['instance'], 'Web UI listening at '.$web['instance']['url']);
                }
            } catch (Throwable $failure) {
                $this->log('warning', 'web_ui_unavailable', ['reason'=>$failure->getMessage()], 'Web UI unavailable. Local control remains active.');
            }
            $this->state = 'running';
            $this->log('info', 'daemon_started', ['recovered_after_unclean_shutdown' => $this->recovered,
                'trading_enabled' => ($this->componentStatus['live_order_execution'] ?? false) === true], 'Client is running; local control is ready.');
            $this->writeStatus();
            $nextTick = hrtime(true) / 1e9 + $this->config->tickMs / 1000;
            $nextStatus = hrtime(true) / 1e9 + 1;
            while (!$this->stopping) {
                try { VisualJobs::poll(); } catch (Throwable) { VisualJobs::close(); }
                $this->control->poll();
                try { $this->foundation?->poll(); }
                catch (Throwable) {
                    try { $this->foundation?->close(); } catch (Throwable) {}
                    $this->foundation = null;
                    $this->log('warning', 'web_ui_stopped', [], 'Web UI stopped. Local control remains active.');
                }
                try { $this->archive?->poll(); }
                catch (Throwable) { /* A maintenance failure cannot stop the trading loop. */ }
                $now = hrtime(true) / 1e9;
                if ($seconds > 0 && $now - $this->started >= $seconds) { $this->stop(); }
                if ($this->stopping) { break; }
                if ($now >= $nextTick) {
                    \Trademinator\Client\M4\Timing::record('daemon.scheduler_lag_ms', max(0.0, ($now - $nextTick) * 1000));
                    Resources::lag(max(0.0,($now-$nextTick)*1000));
                    $this->tick();
                    $nextTick = hrtime(true) / 1e9 + $this->config->tickMs / 1000;
                }
                if ($now >= $nextStatus) { $this->writeStatus(); $nextStatus = $now + 1; }
                usleep(10000);
            }
        } catch (Throwable $error) {
            $exitCode = 1;
            Diagnostics::failure($error);
            $this->lastError = EventRecord::safeText($error->getMessage());
            $this->state = 'failed';
            if ($this->eventSink === null) { fwrite(STDERR, json_encode(['ok' => false, 'milestone' => 'M3', 'error' => $this->lastError], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL); }
            try { $this->log('error', 'daemon_failed', ['error_type' => get_class($error), 'message' => $error->getMessage()], 'Client stopped because an operation failed.'); } catch (Throwable) { /* Preserve the original storage failure. */ }
        } finally {
            $this->stop();
            if ($this->state !== 'failed') { $this->state = 'stopped'; } else { $exitCode = 1; }
            try {
                if ($this->shutdownHandler !== null) { ($this->shutdownHandler)(); }
                if ($this->statusProvider !== null) { $this->componentStatus = ($this->statusProvider)(); }
            } catch (Throwable $error) { $exitCode = 1; $this->state = 'failed'; $this->lastError ??= EventRecord::safeText($error->getMessage()); }
            try { $this->log('info', 'daemon_stopped', ['exit_code' => $exitCode], 'Client process stopped.'); $this->writeStatus(); }
            catch (Throwable $error) { $exitCode = 1; $this->state = 'failed'; $this->lastError ??= EventRecord::safeText($error->getMessage()); }
            $this->logWriter?->close();
            VisualJobs::close();
            $this->competition?->close();
            try { $this->foundation?->close(); } catch (Throwable) {}
            $this->control?->close();
            foreach ($signals as $signal => $handler) { pcntl_signal($signal, $handler); }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $exitCode;
    }

    private function tick(): void
    {
        Diagnostics::sample();
        if(($warning=Diagnostics::takeMemoryWarning())!==null){$this->log('warning','memory_pressure',$warning,'Process memory is high or rising; diagnostics contain the trend.');}
        $started = \Trademinator\Client\M4\Timing::start();
        try {
            if ($this->onTick !== null) { ($this->onTick)($this, $this->config); }
            if ($this->statusProvider !== null && hrtime(true)/1e9>=$this->componentAt) {
                $this->componentStatus = ($this->statusProvider)();$this->componentAt=hrtime(true)/1e9+1;
            }
            $this->ticks++;
            try {
                Resources::tick($this->config->dataDir,$this->log(...));
                $this->competition??=new \Trademinator\Client\M5\CalibrationWorker($this->config->dataDir);
                $this->competition->tick();
            } catch (\Throwable $failure) {
                $this->log('warning','backup_competition_failed',['error'=>$failure::class],'Backup calibration failed. Keeping the previous estimate.');
            }
        } finally {
            \Trademinator\Client\M4\Timing::record('daemon.tick_ms', \Trademinator\Client\M4\Timing::elapsed($started));
            \Trademinator\Client\M4\Timing::flush(fn($level, $name, $context) => $this->log($level, $name, $context));
        }
    }

    public function stop(): void
    {
        $firstRequest = !$this->stopping;
        $this->stopping = true;
        if ($this->state === 'running') { $this->state = 'stopping'; }
        if ($firstRequest) {
            try { if ($this->stopHandler !== null) { ($this->stopHandler)(); } }
            catch (Throwable $error) { $this->lastError ??= EventRecord::safeText($error->getMessage()); $this->state = 'failed'; }
            try { $this->log('info', 'daemon_stopping', [], 'Shutdown requested; stopping the client.'); } catch (Throwable) { /* Shutdown remains available if file logging fails. */ }
        }
    }

    private function dispatch(string $command, array $arguments,bool $web=false): array
    {
        if (in_array($command,['wallets.options','wallets.deposit','wallets.reset','wallets.job','reviews.account','reviews.action','reviews.import','reviews.preview','chart.read','orders.scopes','orders.estimate','orders.history','sales.read','performance.read','operations.snapshot'],true)) {
            if (!$web || !$this->commandHandler || $this->stopping) { throw new RuntimeException('review_unavailable'); }
            // Never relay private review payloads or exception details to activity logs.
            return ($this->commandHandler)($command,$arguments);
        }
        if ($command === 'status') { return $this->owner()?$this->status():Visibility::publicView($this->status()); }
        if ($command === 'ui' && $this->foundation !== null) {
            return $this->foundation->read($arguments['name'] ?? '', $arguments['args'] ?? []);
        }
        if ($command === 'stop') { $this->stop(); return ['state' => 'stopping', 'run_id' => $this->runId]; }
        if ($command === 'reload') {
            try { $this->log('info', 'configuration_reloading', [], 'Checking the updated configuration.'); } catch (Throwable) { /* Continue validation if file logging fails. */ }
            try {
                $candidate = $this->config->reload();
                if ($this->onReload !== null) { ($this->onReload)($candidate); }
            } catch (Throwable $error) {
                try { $this->log('warning', 'configuration_rejected', ['message' => $error->getMessage()], 'Configuration rejected; keeping the current settings.'); } catch (Throwable) { /* Keep the original validation error. */ }
                throw $error;
            }
            // The runtime has committed its new settings. A reporting failure must
            // never make the displayed Config silently disagree with that runtime.
            $this->config = $candidate;
            $this->foundation?->configure($candidate);
            $this->archive = $candidate->legacyRotation ? null : new LogArchive($this->paths->logDir, $candidate->logging);
            $this->configGeneration++;
            $result = ['state' => $this->state, 'config_generation' => $this->configGeneration, 'config' => $this->config->toArray()];
            try {
                $this->log('info', 'configuration_reloaded', ['generation' => $this->configGeneration], 'Updated configuration applied.');
                $this->writeStatus();
            } catch (Throwable) { $result['warning'] = 'configuration_applied_reporting_failed'; }
            return $result;
        }
        try {
            if ($this->commandHandler !== null) {
                $result=($this->commandHandler)($command, $arguments);
                return $this->owner()?$result:Visibility::publicView($result);
            }
            throw new RuntimeException('Unsupported local control command.');
        } catch (Throwable $error) {
            if (!in_array($command, ['accounts', 'markets', 'subscriptions'], true)) {
                try { $this->log('warning', 'control_command_failed', ['command' => $command, 'error_type' => get_class($error), 'message' => $error->getMessage()], 'Local command was rejected.'); }
                catch (Throwable) { /* Preserve the command failure even if file logging fails. */ }
            }
            throw $error;
        }
    }

    public function status(bool $fresh=true): array
    {
        if ($fresh && $this->statusProvider!==null) { $this->componentStatus=($this->statusProvider)(); }
        $writes = ($this->componentStatus['live_order_execution'] ?? false) === true;
        return ['milestone' => 'M6', 'web_ui' => $this->foundation?->overview(), 'mode' => $writes ? 'live_execution' : ($this->config->paperTrading['enabled'] ? 'paper_trading' : ($this->config->serverUrl === '' ? 'local_core' : 'server_intelligence')),
            'trading_enabled' => $writes, 'state' => $this->state,
            'pid' => getmypid(), 'run_id' => $this->runId, 'uptime_seconds' => $this->started > 0 ? round(hrtime(true) / 1e9 - $this->started, 3) : 0,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'data_dir' => $this->paths->dataDir,
            'ipc_transport' => PHP_OS_FAMILY === 'Windows' ? 'windows_named_pipe' : 'unix_socket',
            'recovered_after_unclean_shutdown' => $this->recovered, 'ticks' => $this->ticks,
            'config_generation' => $this->configGeneration, 'config' => $this->config->toArray(),
            'last_error' => $this->lastError, 'memory_bytes' => memory_get_usage(true), 'ledger' => $this->componentStatus];
    }

    private function writeStatus(): void
    {
        $snapshot = Visibility::publicView($this->status(false));
        // Server catalog, timers, warnings and intelligence are process-local.
        // Live IPC status can show them; restart never reloads them from disk.
        unset($snapshot['ledger']['server'], $snapshot['ledger']['exchange']);
        $semantic=self::stableStatus($snapshot);$digest=hash('sha256',json_encode($semantic,JSON_THROW_ON_ERROR));
        $now=hrtime(true)/1e9;
        if ($digest===$this->statusDigest && $now<$this->statusAt) { return; }
        $started = \Trademinator\Client\M4\Timing::start();
        try { Paths::atomicStatusJson($this->paths->statusFile, $snapshot,false);$this->statusDigest=$digest;$this->statusAt=$now+30; }
        finally { \Trademinator\Client\M4\Timing::record('daemon.status_publish_ms', \Trademinator\Client\M4\Timing::elapsed($started)); }
    }

    private static function stableStatus(array $data):array
    {
        foreach($data as $key=>$value) {
            if (in_array($key,['updated_at','updated_at_ms','uptime_seconds','ticks','memory_bytes','heartbeat','elapsed_ms'],true)) { unset($data[$key]); }
            elseif(is_array($value)) { $data[$key]=self::stableStatus($value); }
        }
        return $data;
    }

    public function log(string $level, string $event, array $context = [], string $message = ''): void
    {
        $levels = EventRecord::LEVELS;
        if (!isset($levels[$level])) { throw new RuntimeException('Unknown log level.'); }
        $record = Visibility::event(EventRecord::create($level, $event, $context, $this->runId, $message));
        try { $this->foundation?->publish($record); } catch (Throwable) { /* Isolate optional sinks. */ }
        if ($this->eventSink !== null && $levels[$level] >= $levels[$this->config->logging['console_level']]) {
            try { ($this->eventSink)($record); } catch (Throwable) { /* Console failures cannot interrupt the daemon or disk logging. */ }
        }
        if ($levels[$level] < $levels[$this->config->logLevel]) { return; }
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $path = $this->paths->logDir.'/client.jsonl';
        $this->logWriter??=new LogWriter($path);
        $limit=$this->archive!==null?min($this->config->logMaxBytes,$this->config->logging['max_bytes']):$this->config->logMaxBytes;
        $this->logWriter->append($line,$limit,$this->archive!==null,function()use($path):void {
            if ($this->archive!==null) { $this->archive->rotate($path);return; }
            foreach (glob($path.'.*') ?: [] as $older) {
                $suffix = substr($older, strlen($path) + 1);
                if (preg_match('/^[0-9]+$/D', $suffix) && (int) $suffix > $this->config->logKeep) {
                    if (is_link($older)) { throw new RuntimeException('Unsafe rotated log path.'); }
                    if (is_file($older) && !unlink($older)) { throw new RuntimeException('Cannot remove log beyond configured retention.'); }
                }
            }
            for ($i = $this->config->logKeep; $i >= 1; $i--) {
                $target = $path.'.'.$i;
                if (is_link($target)) { throw new RuntimeException('Unsafe rotated log path.'); }
                if ($i === $this->config->logKeep && is_file($target) && !unlink($target)) { throw new RuntimeException('Cannot remove old log.'); }
                $source = $i === 1 ? $path : $path.'.'.($i - 1);
                if (is_file($source) && !rename($source, $target)) { throw new RuntimeException('Cannot rotate log.'); }
            }
        });
    }
}
