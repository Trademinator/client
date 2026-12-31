<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use Trademinator\Client\M1\Config;
use Trademinator\Client\M1\EventRecord;
use Trademinator\Client\M1\Paths;

/** Public network calls run outside the daemon's local control loop. */
final class Worker
{
    public static function run(string $snapshot, ?callable $feedFactory = null, ?\Closure $transport = null): int
    {
        $directory = dirname($snapshot);
        $lease = $directory.'/lease';
        $statusFile = $directory.'/status.json';
        $leaseGuard = new WorkerLease($lease);
        $keepRunning = static fn(): bool => $leaseGuard->active();
        $status = ['state' => 'starting', 'updated_at_ms' => (int) floor(microtime(true) * 1000), 'events' => []];
        $fatal = new WorkerFailure($statusFile, $status);
        $publish = static function () use (&$status, $statusFile): void {
            \Trademinator\Client\M1\Diagnostics::sample();
            $status['updated_at_ms'] = (int) floor(microtime(true) * 1000);
            $started = Timing::start();
            try { Paths::atomicStatusJson($statusFile, $status); }
            finally { Timing::record('worker.status_publish_ms', Timing::elapsed($started)); }
        };
        $stop = static function () use (&$status, $publish, $leaseGuard): int {
            $state = $leaseGuard->state();
            $status['state'] = 'stopped';
            $status['stop_reason'] = $state['valid'] ? 'work_completed' : $state['reason'];
            if (isset($state['age_seconds'])) { $status['lease_age_seconds'] = $state['age_seconds']; }
            $publish();
            return 0;
        };
        try {
            $config = Config::load($snapshot);
            \Trademinator\Client\M1\Diagnostics::start($config->dataDir,
                isset($config->paperTrading['markets']) ? 'paper_worker' : 'paper_discovery');
            $status['run_id'] = $config->paperTrading['run_id'] ?? 'automatic';
            $publish();
            if (!$keepRunning()) { return $stop(); }
            $server = new Server($config, $transport);
            if (!isset($config->paperTrading['markets'])) {
                $status['state'] = 'discovering'; $publish();
                $result = AutomaticSetup::discover($config, $server, $feedFactory, $keepRunning, $transport === null ? $server->commercial() : null);
                if (!$keepRunning()) { return $stop(); }
                $status = [...$status, ...$result, 'state' => 'prepared']; $publish(); return 0;
            }
            $store = new Store($config->dataDir.'/paper');
            $sequence = 0;
            $emit = static function (array $record) use (&$status, &$sequence, $publish): void {
                // A startup book can precede the first evaluation by several seconds.
                if ($record['event'] !== 'paper_market_event') { $status['state'] = 'running'; }
                $symbol = $record['context']['symbol'] ?? null;
                if (is_string($symbol)) {
                    if ($record['event']==='paper_intelligence_unavailable') {
                        $status['inference_errors'][$symbol]=array_intersect_key($record['context'],
                            array_flip(['http_status','reason','message','model_id','retry_after_ms']))+['at'=>$record['at']];
                    } elseif ($record['event']==='paper_evaluated') {
                        unset($status['inference_errors'][$symbol]);
                    }
                    $status['markets'][$symbol] = ['state' => $record['event'] === 'paper_paused' ? 'paused' : 'running',
                        'event' => $record['event'], 'at' => $record['at'], ...$record['context']];
                }
                $status['events'][] = ['sequence' => ++$sequence, 'record' => $record];
                $status['events'] = array_slice($status['events'], -64);
                $publish();
            };
            $sample=null;$simulation=null;
            $requests = static function (array $next,array $checks,object $feed) use ($directory,$config,$store,$keepRunning,&$status,&$sample,&$simulation): array {
                $wallet=WalletCommands::process($directory,$config,$store,$feed,$keepRunning);
                if ($wallet==='wallet_reset') { $sample=$simulation=null;return [$wallet]; }
                if ($wallet==='wallet_wait') { return [$wallet]; }
                try {
                    $origins=[];
                    foreach ($checks as $check) { $origins+=$check->takeQueueOrigins(); }
                    if ($origins) {
                        $simulation??=$store->activeRun($status['run_id'])['simulation_uuid'];
                        if ($simulation) {
                            \Trademinator\Client\M6\OrderHistory::recordOrigins($config->dataDir,$simulation,$origins);
                        }
                    }
                } catch (\Throwable) { /* Keep exchange observation independent of queue telemetry. */ }
                // UI sampling never requests an evaluation or a new exchange observation.
                $flag=$directory.'/sample';
                if (is_file($flag) && @unlink($flag)) {
                    try {
                        $id=$status['run_id'];
                        $sequence=$store->latestSequence($id);
                        if (($sample['sequence']??null)!==$sequence) {
                            $sample=\Trademinator\Client\M6\Operations::paper($store->run($id),$id,$next,$checks);
                        }
                        foreach ($sample['markets'] as &$market) {
                            $symbol=$market['symbol'];
                            $market['next']=$next[$symbol]??null;
                            $market['observation_due']=$checks[$symbol]->schedule->nextObservation();
                            $market['sampled_at_ms']=(int)floor(microtime(true)*1000);
                            $market['inference_error']=$status['inference_errors'][$symbol]??null;
                        }
                        unset($market);
                        $sample['sampled']=(int)floor(microtime(true)*1000);
                        Paths::atomicStatusJson($directory.'/operations.json',$sample);
                    } catch (\Throwable) { /* UI failures cannot stop trading. */ }
                }
                $due = [];
                foreach (array_keys($config->paperTrading['markets']??[]) as $symbol) {
                    $path=$directory.'/evaluate-'.hash('sha256',$symbol);
                    if (is_file($path) && @unlink($path)) { $due[]='evaluate:'.$symbol; }
                }
                foreach (['refresh','wallet'] as $reason) {
                    $path = $directory.'/check-'.$reason;
                    clearstatcache(true, $path);
                    if (is_file($path) && @unlink($path)) { $due[] = $reason; }
                }
                return $due;
            };
            Live::run($store, $status['run_id'], $server, 0, $emit, $feedFactory, $keepRunning, $requests);
            return $stop();
        } catch (\Throwable $error) {
            \Trademinator\Client\M1\Diagnostics::failure($error);
            $status['state'] = 'failed'; $status['error'] = EventRecord::safeText($error->getMessage());
            $publish(); return 1;
        } finally {
            $fatal->finish();
        }
    }
}
