<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\Config;
use Trademinator\Client\M1\Paths;

/** Supervises discovery and paper workers without waiting on network I/O. */
final class Runtime
{
    private mixed $process = null;
    private ?string $directory = null;
    private int $lastEvent = 0;
    private int $heartbeat = 0;
    private array $status;
    private ?array $sessions = null;
    private float $nextDiscovery = 0;
    private ?string $commercialFingerprint = null;
    private array $setupWaiting = [];
    private const SETUP_WARNING_REMINDER_SECONDS = 3600;

    public function __construct(private readonly Config $config, private readonly \Closure $log, private readonly ?array $workerCommand = null)
    {
        $this->status = ['enabled' => $config->paperTrading['enabled'], 'state' => 'disabled', 'live_order_execution' => false];
        if ($config->paperTrading['enabled']) {
            // Validate credentials before creating any run or starting a subprocess.
            new Server($config);
            $this->status['run_id'] = $config->paperTrading['run_id'] ?? 'automatic';
            $this->status['state'] = 'pending';
        }
    }

    /** Each worker has a private directory. A flag coalesces concurrent refreshes while it is busy. */
    public function requestCheck(string $reason, ?string $exchange = null): void
    {
        if (!in_array($reason, ['wallet','refresh'], true) || !$this->status['enabled']) { return; }
        foreach ($this->sessions ?? [] as $session) { $session->requestCheck($reason, $exchange); }
        if ($this->directory === null || !isset($this->config->paperTrading['markets'])
            || ($exchange !== null && $exchange !== $this->config->paperTrading['execution_exchange'])) { return; }
        $flag = $this->directory.'/check-'.$reason;
        if (!@touch($flag)) {
            ($this->log)('warning', 'paper_check_unavailable', ['reason'=>$reason], 'Could not queue paper market check.');
        }
    }

    public function walletCommand(string $command,array $args,?callable $refresh=null):array
    {
        WalletCommands::validate($command,$args);
        foreach ($this->sessions??[] as $session) {
            if (($session->config->paperTrading['run_id']??null)===$args['account']) { return $session->walletCommand($command,$args,$refresh); }
        }
        if (($this->config->paperTrading['run_id']??null)!==$args['account']) { throw new RuntimeException('wallet_unavailable'); }
        if ($command==='wallets.job' && ($receipt=WalletCommands::receipt($this->config->dataDir,$args))!==null) {
            return array_diff_key($receipt,['_scope'=>true,'_intent'=>true]);
        }
        if ((!is_resource($this->process) || !proc_get_status($this->process)['running']) && $command==='wallets.options') {
            foreach (array_keys($this->config->paperTrading['markets']) as $symbol) {
                if (\Trademinator\Client\M2\Emergency::blocked($this->config->dataDir,['exchange'=>$this->config->paperTrading['execution_exchange'],'symbol'=>$symbol])) {
                    throw new RuntimeException('wallet_unavailable');
                }
            }
            $this->cleanup();$this->status['state']='pending';$this->start();
        }
        if (!$this->directory || !is_resource($this->process) || !proc_get_status($this->process)['running']) { throw new RuntimeException('wallet_unavailable'); }
        if ($command==='wallets.reset') {
            $sources=array_filter(WalletCommands::sources($this->config,$this->config->paperTrading['execution_exchange']),
                fn($account)=>$account['id']===$args['source']);
            if (!$sources || $refresh===null) { throw new RuntimeException('wallet_unavailable'); }
        }
        return WalletCommands::enqueue($this->directory,$command,$args,$refresh,$this->config->dataDir);
    }

    public function operations(?string $onlyRun=null):array
    {
        $runs=[];
        foreach ($this->sessions??[] as $session) { array_push($runs,...$session->operations($onlyRun)); }
        if ($onlyRun!==null && ($this->status['run_id']??null)!==$onlyRun) { return $runs; }
        $config=$this->config->paperTrading;
        if (!isset($config['markets'])) { return $runs; }
        if ($this->status['state']==='failed') {
            // Cleanup removes the sample directory. Keep the failure visible until
            // discovery replaces this session, without reusing stale prices or orders.
            $reason=($this->status['failure']['kind']??null)==='memory_exhausted'
                ? 'paper_worker_memory' : 'paper_worker_failed';
            $markets=[];
            foreach ($config['markets'] as $symbol=>$spec) {
                $markets[]=['symbol'=>$symbol,'state'=>'failed','worker_failure'=>$reason,
                    'period'=>$spec['period']??$spec['intelligence']['period']??null,
                    'current'=>null,'at'=>null,'next'=>null,'orders'=>[],'decision'=>[]];
            }
            $runs[]=['mode'=>'paper','id'=>$this->status['run_id'],'state'=>'failed',
                'exchange'=>$config['execution_exchange'],'source_exchange'=>$config['source_exchange'],
                'wallet'=>[],'markets'=>$markets,'warning'=>$reason];
            return $runs;
        }
        if (!$this->directory) { return $runs; }
        $file=$this->directory.'/operations.json';
        $flag=$this->directory.'/sample';
        clearstatcache(true,$file);
        if (!is_file($flag) && !is_link($flag) && (!is_file($file) || filemtime($file)<=time()-2)) {
            @touch($flag);
        }
        $view=null;
        if (is_file($file) && !is_link($file) && filesize($file)<=4194304) {
            $view=json_decode((string)@file_get_contents($file),true,64);
        }
        if (($view['id']??null)!==$this->status['run_id']) {
            $view=['mode'=>'paper','id'=>$this->status['run_id'],'exchange'=>$config['execution_exchange'],
                'wallet'=>[],'markets'=>[],'warning'=>'waiting_for_sample'];
        }
        $runs[]=$view+['state'=>$this->status['state']];
        return $runs;
    }

    public function manualReview(string $exchange,string $symbol,string $account):bool
    {
        foreach ($this->sessions??[] as $session) {
            if ($session->manualReview($exchange,$symbol,$account)) { return true; }
        }
        $config=$this->config->paperTrading;
        if (!$this->directory || $this->status['run_id']!==$account ||
            ($config['execution_exchange']??null)!==$exchange || !isset($config['markets'][$symbol])) { return false; }
        return touch($this->directory.'/evaluate-'.hash('sha256',$symbol));
    }

    public function commercialChanged(array $markets): void
    {
        if (!$this->status['enabled'] || isset($this->config->paperTrading['markets'])) { return; }
        $modes = [];
        foreach ($markets as $row) {
            if ($row['owned_by_this_instance'] && $row['state'] === 'active' && $row['permissions']['paper_trading']) {
                $modes[$row['exchange'].'|'.$row['symbol']] = $row['paid'] ? 'paid' : 'free';
            }
        }
        ksort($modes); $fingerprint = json_encode($modes);
        if ($fingerprint === $this->commercialFingerprint) { return; }
        $this->commercialFingerprint = $fingerprint;
        $this->close();
        $this->status['state'] = 'pending';
        $this->nextDiscovery = 0;
    }

    public function tick(): void
    {
        if ($this->status['enabled'] && isset($this->config->paperTrading['markets'])) {
            foreach (array_keys($this->config->paperTrading['markets']) as $symbol) {
                $market=['exchange'=>$this->config->paperTrading['execution_exchange']??'','symbol'=>$symbol];
                if (\Trademinator\Client\M2\Emergency::blocked($this->config->dataDir,$market)) {
                    if (is_resource($this->process)) { $this->close(); }
                    $this->status['state']='suspended';
                    return;
                }
            }
            if ($this->status['state']==='suspended') { $this->status['state']='pending'; }
        }
        if ($this->sessions !== null) {
            foreach ($this->sessions as $id => $session) { $session->tick(); $this->status['runs'][$id] = $session->status(); }
        }
        if ($this->process === null && microtime(true) < $this->nextDiscovery) { return; }
        if (!$this->status['enabled'] || ($this->process === null && in_array($this->status['state'], ['failed', 'stopped'], true))) { return; }
        if ($this->process === null) { $this->start(); }
        $now = time();
        if ($now !== $this->heartbeat) {
            if ($this->heartbeat > 0 && $now - $this->heartbeat >= 10) {
                ($this->log)('warning', 'paper_supervisor_delayed', ['paper_run_id' => $this->status['run_id'],
                    'heartbeat_delay_seconds' => $now - $this->heartbeat], 'Paper supervisor heartbeat was delayed.');
            }
            if (!is_file($this->directory.'/lease') || !touch($this->directory.'/lease')) {
                throw new RuntimeException('Cannot renew paper worker lease.');
            }
            $this->heartbeat = $now;
        }
        $file = $this->directory.'/status.json';
        if (is_file($file)) {
            $snapshot = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            $this->status = [...$this->status, ...array_diff_key($snapshot, ['events' => true, 'plans' => true])];
            foreach ($snapshot['events'] ?? [] as $event) {
                if ($event['sequence'] <= $this->lastEvent) { continue; }
                $this->lastEvent = $event['sequence']; $record = $event['record'];
                ($this->log)($record['level'], $record['event'], [
                    'paper_run_id' => $this->status['run_id'],
                    'source_exchange' => $this->config->paperTrading['source_exchange'] ?? null,
                    'execution_exchange' => $this->config->paperTrading['execution_exchange'] ?? null,
                    ...$record['context'],
                ], $record['message'] ?? '');
            }
        }
        $process = proc_get_status($this->process);
        if (!$process['running']) {
            // The worker can publish its final result between the read above and process exit.
            if (is_file($file)) {
                $snapshot = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
                $this->status = [...$this->status, ...array_diff_key($snapshot, ['events' => true, 'plans' => true])];
            }
            if (($snapshot['state'] ?? null) === 'prepared' && $process['exitcode'] === 0) {
                $this->cleanup(); $this->sessions ??= []; $this->status['runs'] = [];
                $ids = array_column($snapshot['plans'], 'run_id');
                foreach ($this->sessions as $id => $session) {
                    if (!in_array($id, $ids, true)) {
                        ($this->log)('warning', 'paper_worker_retired', [
                            'paper_run_id' => $id,
                            'reason' => 'absent_from_discovery_plan',
                            'previous_state' => $session->status()['state'] ?? null,
                        ], 'Paper worker removed by latest authorized discovery plan.');
                        $session->close(); unset($this->sessions[$id]);
                    }
                }
                $this->reportSetupWarnings($snapshot['warnings'] ?? []);
                foreach ($snapshot['plans'] as $section) {
                    if (isset($this->sessions[$section['run_id']])) {
                        if (!in_array($this->sessions[$section['run_id']]->status()['state'], ['failed', 'stopped'], true)) { continue; }
                        $this->sessions[$section['run_id']]->close();
                    }
                    $values = $this->config->toArray(); $values['paper_trading'] = $section;
                    $this->sessions[$section['run_id']] = new self(new Config($values), $this->log, $this->workerCommand);
                    ($this->log)('info', 'paper_worker_planned', [
                        'paper_run_id' => $section['run_id'],
                        'source_exchange' => $section['source_exchange'] ?? null,
                        'market_count' => count($section['markets'] ?? []),
                    ], 'Paper worker added to the discovery plan.');
                }
                foreach ($snapshot['created'] ?? [] as $id) { ($this->log)('info', 'paper_created', ['paper_run_id' => $id], 'New paper account created from Server subscriptions and exchange rules.'); }
                $this->status['state'] = $this->sessions === [] ? 'waiting_for_markets' : 'running';
                $this->nextDiscovery = microtime(true) + 60;
                $this->tick(); return;
            }
            if (($snapshot['state'] ?? null) === 'stopped'
                && ($snapshot['stop_reason'] ?? null) === 'supervisor_heartbeat_expired'
                && $process['exitcode'] === 0) {
                // This is a safety stop, not a worker crash. Restart the same immutable
                // paper run after a short pause; its unproven book history remains gapped.
                ($this->log)('warning', 'paper_worker_lease_expired', [
                    'paper_run_id' => $this->status['run_id'],
                    'lease_age_seconds' => $snapshot['lease_age_seconds'] ?? null,
                    'exit_code' => 0,
                ], 'Paper worker stopped after missing supervisor heartbeats; recovery is scheduled.');
                $this->cleanup();
                $this->nextDiscovery = microtime(true) + 5;
                if ($this->sessions !== null || !isset($this->config->paperTrading['markets'])) {
                    $this->sessions ??= [];
                    $this->status['state'] = $this->sessions === [] ? 'waiting_for_markets' : 'running';
                } else {
                    $this->status['state'] = 'pending';
                }
                return;
            }
            if (!isset($this->config->paperTrading['markets'])) {
                // The short-lived discovery subprocess failed, not the existing
                // market workers. Preserve their state and retry independently.
                $this->status['error'] ??= 'Paper discovery exited (code '.$process['exitcode'].').';
                $this->sessions ??= [];
                $severity = $this->sessions === [] ? 'error' : 'warning';
                $this->nextDiscovery = microtime(true) + 60;
                $this->status['state'] = $this->sessions === [] ? 'waiting_for_markets' : 'running';
                ($this->log)($severity, 'paper_discovery_failed', [
                    'paper_run_id' => $this->status['run_id'],
                    'error' => $this->status['error'],
                    'exit_code' => $process['exitcode'],
                    'retained_worker_count' => count($this->sessions),
                    'retry_after_seconds' => 60,
                ], 'Paper discovery failed; existing workers were not stopped and a retry is scheduled.');
                $this->cleanup();
                return;
            }
            $this->status['state'] = 'failed';
            $this->status['error'] ??= 'Paper worker exited (code '.$process['exitcode'].'). Inspect the worker diagnostics for the cause.';
            ($this->log)('error', 'paper_worker_failed', $this->status, 'Paper trading stopped; local control remains available.');
            $this->cleanup();
        }
    }

    /**
     * Only emit new/changed setup warnings and hourly reminders. This is
     * operational log state, never part of the paper ledger or run identity.
     * Do not clear it after a failed discovery: that is not a fresh catalog.
     */
    private function reportSetupWarnings(array $warnings): void
    {
        $now = microtime(true);
        $current = [];
        foreach ($warnings as $warning) {
            // An exact warning signature avoids mixing different pairs, causes,
            // retained runs or diagnostic phases. No exception text is discarded.
            $key = hash('sha256', json_encode($warning, JSON_THROW_ON_ERROR));
            if (isset($current[$key])) { continue; }
            $entry = $this->setupWaiting[$key] ?? [
                'warning' => $warning,
                'first_seen_at' => $now,
                'last_logged_at' => 0.0,
                'suppressed' => 0,
            ];
            if ($entry['last_logged_at'] === 0.0
                || $now - $entry['last_logged_at'] >= self::SETUP_WARNING_REMINDER_SECONDS) {
                $context = $warning;
                if ($entry['last_logged_at'] !== 0.0) {
                    $context['suppressed_repeats'] = $entry['suppressed'];
                    $context['waiting_seconds'] = (int) ($now - $entry['first_seen_at']);
                }
                ($this->log)('warning', 'paper_setup_waiting', $context, $warning['reason']);
                $entry['last_logged_at'] = $now;
                $entry['suppressed'] = 0;
            } else {
                $entry['suppressed']++;
            }
            $current[$key] = $entry;
        }
        foreach ($this->setupWaiting as $key => $entry) {
            if (isset($current[$key])) { continue; }
            ($this->log)('info', 'paper_setup_resolved', [
                ...$entry['warning'],
                'suppressed_repeats' => $entry['suppressed'],
                'waiting_seconds' => (int) ($now - $entry['first_seen_at']),
            ], 'This automatic setup warning is absent from the latest discovery.');
        }
        $this->setupWaiting = $current;
    }

    private function start(): void
    {
        $outcome = 'discovery_started';
        if (isset($this->config->paperTrading['markets'])) {
            $store = new Store($this->config->dataDir.'/paper');
            $outcome = $store->ensure($this->status['run_id'], PaperConfig::settings($this->config->paperTrading));
        }
        $base = $this->config->dataDir.'/runtime';
        if (!is_dir($base) && !mkdir($base, 0700, true)) { throw new RuntimeException('Cannot create paper runtime directory.'); }
        $this->directory = $base.'/paper-'.bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) { throw new RuntimeException('Cannot create private paper worker directory.'); }
        try {
            $snapshot = $this->directory.'/config.json';
            Paths::atomicJson($snapshot, $this->config->toArray());
            Paths::atomicWrite($this->directory.'/lease', '');
            $command = $this->workerCommand ?? [PHP_BINARY, '-d', 'memory_limit='.\Trademinator\Client\M1\WorkerBudget::limit('paper'), dirname(__DIR__).'/bin/paper-worker.php'];
            $command[] = $snapshot;
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $this->process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($this->process)) { $this->process = null; throw new RuntimeException('Cannot start paper worker.'); }
            $this->lastEvent = 0;
            $this->heartbeat = 0; // A fresh worker must not inherit the previous worker's idle time.
            unset($this->status['error'], $this->status['failure'], $this->status['stop_reason'], $this->status['lease_age_seconds']);
            $this->status['state'] = 'starting';
            ($this->log)('info', 'paper_'.$outcome, [
                'paper_run_id' => $this->status['run_id'],
                'worker_pid' => proc_get_status($this->process)['pid'] ?? null,
                'phase' => isset($this->config->paperTrading['markets']) ? 'live' : 'discovery',
            ], 'Paper run '.$outcome.'.');
        } catch (\Throwable $error) { $this->close(); throw $error; }
    }

    public function status(): array { return $this->status; }

    public function close(): void
    {
        if ($this->sessions !== null) {
            foreach ($this->sessions as $id => $session) { $session->close(); $this->status['runs'][$id] = $session->status(); }
            $this->sessions = null;
        }
        if ($this->directory !== null) { @unlink($this->directory.'/lease'); }
        if (is_resource($this->process)) {
            $deadline = microtime(true) + 0.5;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) { usleep(10000); }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
                $deadline = microtime(true) + 0.5;
                while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) { usleep(10000); }
                if (proc_get_status($this->process)['running']) { proc_terminate($this->process, 9); }
            }
        }
        $this->cleanup();
        if ($this->status['enabled']) { $this->status['state'] = 'stopped'; }
    }

    private function cleanup(): void
    {
        if (is_resource($this->process)) { proc_close($this->process); }
        $this->process = null;
        if ($this->directory !== null) {
            foreach (glob($this->directory.'/*') ?: [] as $file) { @unlink($file); }
            @rmdir($this->directory); $this->directory = null;
        }
    }
}
