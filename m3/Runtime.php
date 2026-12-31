<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use Throwable;
use RuntimeException;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;

use function React\Async\async;
use function React\Async\await;

/** Account-level nonblocking reads, independent of Server subscription scheduling. */
final class Runtime
{
    private array $clients = [];
    private array $published = [];
    private const STARTUP_WAIT_MS = 2000;
    private ?int $startupAt = null;
    private bool $startupComplete = false;
    private array $lastInvalidation = [];

    private StartupSchedule $schedule;

    /** An exchange read depends on its own account. Only advance peers across
     * an exact locally witnessed transition. A gap preserves the conflict.
     * Financial planning still reads current rows and validates its own evidence. */
    private function advancePeer(string $id,array $before,array $after,string $kind):void
    {
        foreach ($this->syncs as $other=>&$sync) {
            if ($other===$id || $sync['stage']!=='rest_snapshot' || ($sync['capture'][$id]??null)!==$before) { continue; }
            $sync['capture'][$id]=$after;
            $sync['isolated'][$kind]=($sync['isolated'][$kind]??0)+1;
            if ($kind==='local') { $sync['noticed'][$id]=true; }
            if ($kind==='unchanged') {
                $sync['unchanged_peers']=($sync['unchanged_peers']??0)+1;
                if (isset($sync['noticed'][$id])) {
                    $sync['verified_startup_peers']=($sync['verified_startup_peers']??0)+1;
                    unset($sync['noticed'][$id]);
                }
            }
        }
    }

    private array $localInvalidations=[], $annotations=[];

    private function annotationOnly(string $id,array $before,array $after):bool
    {
        $range=$this->annotations[$id]??null;
        return $range && $before['revision']>=$range[0] && $before['revision']<$range[1]
            && $after['revision']===$range[1] && ($before['generation']===$after['generation']
                || ($this->localInvalidations[$id]??null)===$after['generation']);
    }

    // A failed capture or private notification revokes this account's readiness.
    // Remember the exact nonce we wrote, never adopt another writer's generation.
    private function invalidateLocal(string $id,string $reason,?string $channel=null):void
    {
        $previous=null;
        $next=$this->localInvalidations[$id]=$this->reconciler->invalidate($id,null,$previous);
        $this->lastInvalidation[$id]=['reason'=>$reason,'channel'=>$channel];
        if ($this->syncs) {
            $revision=$this->db->revision($id);
            $this->advancePeer($id,['revision'=>$revision,'generation'=>$previous],
                ['revision'=>$revision,'generation'=>$next],'local');
        }
        // Initial readiness is reported with the first sync, before any capture.
        if ($reason==='startup') { return; }
        $this->emit('info','exchange_readiness_invalidated',['account_id'=>$id,'reason'=>$reason,
            'channel'=>$channel,'sequence'=>$this->states[$id]['event_sequence']], 'Exchange readiness revoked.');
    }

    // Cross-wallet matching runs against current rows inside the write transaction.
    // Unpublished revisions, unknown nonces and our own changes still force retry.
    private function compatible(string $id,array $before,array $after):bool
    {
        foreach (array_keys($before+$after) as $other) {
            if (!isset($before[$other],$after[$other])) { return false; }
            if ($before[$other]===$after[$other]) { continue; }
            if ($other===$id) { return false; }
            if (($this->published[$other]??null)===$after[$other]
                || $this->annotationOnly($other,$before[$other],$after[$other])) { continue; }
            if ($before[$other]['revision']!==$after[$other]['revision']
                || ($this->localInvalidations[$other]??null)!==$after[$other]['generation']) { return false; }
        }
        return true;
    }
    private array $walletRefresh = [];
    private array $pendingCsv = [], $csvStatus = [];
    private array $accountExchanges = [];
    private array $states = [];
    private array $tasks = [];
    private array $syncs = [];
    private array $financialLeases = [];
    private ?string $lastFinancialAccount = null;
    private const PROGRESS_INTERVAL_MS = 30000;
    private array $watchers = [];
    private array $wsGeneration = [], $wsRetryAt = [];
    private array $balanceBaseline = [], $polls=[], $nextPoll=[];
    private BalanceMonitor $monitor;
    private array $generation = [];
    private array $accessRecheckAt = [];
    private Reconciler $reconciler;
    private ReviewDesk $reviews;
    private array $weekly=[];
    private array $audits=[];
    private FinancialPreparation $preparation;
    private Accounting $accounting;
    private TransferReviews $transferReviews;
    private MovementReviews $movementReviews;
    private ?\Closure $sink;
    private \Closure $factory;
    private bool $closed = false;
    private array $transferCandidates = [];
    private array $transferBlocks = [];
    public function __construct(private Database $db, private array $settings, ?callable $factory = null, ?callable $sink = null, private ?HardPoints $hard = null, private ?string $dataDir = null, private ?CoinGeckoMappings $mappings = null, private ?\Closure $onWalletReview = null, array $liveExecution = [])
    {
        $settings = AccountSetup::resolve($db, $settings, $dataDir);
        $this->settings = $settings;
        $this->sink = $sink === null ? null : \Closure::fromCallable($sink);
        $this->monitor=new BalanceMonitor($dataDir);
        $this->reconciler = new Reconciler($db,$this->monitor);
        $this->preparation = new FinancialPreparation($db, $settings, $dataDir, $mappings, $this->reconciler);
        $this->accounting = new Accounting($db);
        $this->transferReviews = new TransferReviews($db);
        $this->movementReviews = new MovementReviews($db);
        $this->reviews=new ReviewDesk($db);
        $this->factory = $factory === null ? static fn ($exchange, $settings, $account) => new CcxtAccount($exchange, $settings, $account) : \Closure::fromCallable($factory);
        foreach ($settings['accounts'] as $account) {
            $id = $account['account_id'];
            $row = $this->accounting->rows('SELECT exchange FROM exchange_accounts WHERE id=?', [$id])[0] ?? throw new RuntimeException('Configured exchange account does not exist.');
            $this->accountExchanges[$id] = $row['exchange'];
            $this->states[$id] = ['state' => 'RECONCILING','rest_ok' => false,'ws' => [],'due' => 0,'failures' => 0,'at_ms' => null,'warning' => 'startup_reconciliation','balances' => [],'quotes' => [],'discrepancies' => [],'last_event_ms' => null,'event_sequence' => 0,'cursor_ms' => null];
            if ($dataDir!==null && ($liveExecution['enabled']??false)
                && in_array($id,array_column($liveExecution['scopes']??[],'account_id'),true)) {
                $this->weekly[$id]=new WeeklyReview(WeeklyReview::path($dataDir,$id),(int)floor(microtime(true)*1000));
            }
            $this->generation[$id] = 0;
            try {
                $this->clients[$id] = ($this->factory)($row['exchange'], $settings, $account);
                if($this->dataDir!==null && $this->clients[$id] instanceof CcxtAccount){$this->clients[$id]->historyDirectory($this->dataDir.'/reconciliation');}
            } catch (Throwable $error) {
                if (!self::auth($error)) {
                    throw $error;
                } $this->blockAuth($id, $error, 'initialization');
            }
        }
        $this->schedule=new StartupSchedule(array_keys($this->states),$dataDir,StartupSchedule::gap());
        foreach (array_keys($this->states) as $id) {
            $this->invalidateLocal($id,'startup');
        }
    }
    public function tick(?int $now = null, bool $deferFinancialStart = false,array $reservedAccounts=[]): void
    {
        if ($this->closed) {
            return;
        }$now ??= (int)floor(microtime(true) * 1000);
        if ($this->settings['accounts'] !== []) { $this->mappings?->tick(); }
        $this->startupAt??=$now;
        $privatePending=false;
        // Run one bounded React turn; M1's IPC and M2 curl polling retain control.
        if (class_exists(Loop::class)) {
            Loop::futureTick(static function (): void {Loop::stop();});
            Loop::run();
        }
        foreach ($this->settings['accounts'] as $account) {
            $id = $account['account_id'];
            if (isset($this->weekly[$id])) {
                $this->weekly[$id]->observe($now,[]);
                if (!isset($this->audits[$id]) && $this->weekly[$id]->due($now) && !$this->states[$id]['failures'] && empty($this->states[$id]['snapshot_retries'])) {
                    $this->states[$id]['due']=min($this->states[$id]['due'],$now);
                }
            }
            $s = &$this->states[$id];
            if (!isset($this->tasks[$id]) && $this->reviews->resume($id,$s['state']==='AUTH_BLOCKED')) {
                $s['due']=0;
            }
            if ($s['state'] === 'AUTH_BLOCKED') {
                unset($s);
                continue;
            }
            if ($this->dataDir!==null && $this->clients[$id] instanceof CcxtAccount
                && !isset($this->polls[$id]) && $now>=($this->nextPoll[$id]??0)) {
                $this->poll($id,$now);
                if ($s['state']==='AUTH_BLOCKED') { unset($s); continue; }
            }
            // Watchers need only the account's symbols. Refresh once per tick,
            // leaving the complete order and hard-point checks in each capture.
            $watchSymbols=null;
            foreach ($this->clients[$id]->wsCapabilities() as $channel) {
                $symbols = in_array($channel, ['orders','trades','ticker'], true)
                    ? ($watchSymbols ??= $this->reconciler->symbols($id)) : [null];
                if ($this->clients[$id] instanceof CcxtAccount) {
                    $symbols=$this->clients[$id]->watchScope($channel,$symbols);
                }
                foreach ($symbols as $symbol) {
                    $this->watch($id, $channel, $symbol, $now);
                    if (!$this->startupComplete && $channel!=='ticker'
                        && ($s['ws'][$channel.':'.($symbol??'account')]['state']??'pending')==='pending'
                        && isset($this->watchers[$id][$channel.':'.($symbol??'account')])) {
                        $privatePending=true;
                    }
                }
            }
            if (isset($this->tasks[$id]) && $now >= $this->syncs[$id]['next_log_at_ms']) {
                $progress = $this->progressFor($id, $now);
                $request = $progress['request'] ?? [];
                $operation = $request['operation'] ?? $progress['stage'];
                $label = $operation.(empty($request['symbol']) ? '' : ' '.$request['symbol']);
                $this->emit('info', 'exchange_sync_progress', ['account_id' => $id] + $progress,
                    'Exchange synchronization is still running: '.$label.'; elapsed '.intdiv($progress['elapsed_ms'], 1000).' seconds.');
                $this->syncs[$id]['next_log_at_ms'] = $now + self::PROGRESS_INTERVAL_MS;
            }
            unset($s);
        }
        // Rotate the first due
        // account so a noisy/retrying account cannot monopolize that lease.
        // Watchers and status retain configured account order.
        if (!$this->startupComplete) {
            // Subscribe and service the loop before taking the shared generation
            // snapshot. Quiet private streams must never block REST indefinitely.
            $elapsed=$now-$this->startupAt;
            if ($privatePending && count($this->states)>1 && in_array('ndax',$this->accountExchanges,true)
                && $elapsed>=0 && $elapsed<self::STARTUP_WAIT_MS) { return; }
            $this->startupComplete=true;
        }
        if ($deferFinancialStart) { return; }
        $this->schedule->begin($now);
        // Give a confirmed request the first available lease between account syncs.
        foreach ($this->pendingCsv as $id=>$intent) {
            if (isset($reservedAccounts[$id])) { continue; }
            if ($this->states[$id]['state']==='AUTH_BLOCKED') {
                unset($this->pendingCsv[$id]);
                $this->csvStatus[$id]='csv_failed';
                continue;
            }
            if (isset($this->tasks[$id]) || isset($this->audits[$id])) { continue; }
            try {
                $this->commitCsv($id,$intent);
            } catch (FinancialPreparationBusy) {
                continue;
            } catch (Throwable $error) {
                $this->csvStatus[$id]=$error->getMessage()==='csv_conflict'?'csv_overlap':'csv_failed';
            }
            unset($this->pendingCsv[$id]);
        }
        $accounts = $this->settings['accounts'];
        $count = count($accounts);
        if ($count === 0) { return; }
        $last = array_search($this->lastFinancialAccount, array_column($accounts, 'account_id'), true);
        $first = $last === false ? 0 : ($last + 1) % $count;
        for ($offset = 0; $offset < $count; ++$offset) {
            $account = $accounts[($first + $offset) % $count];
            $id = $account['account_id'];
            if (isset($reservedAccounts[$id]) || isset($this->pendingCsv[$id])) { continue; }
            if ($this->schedule->waiting($id,$now)) { continue; }
            $state = $this->states[$id];
            if ($state['state'] !== 'AUTH_BLOCKED' && !isset($this->tasks[$id]) && $now >= $state['due']) {
                $this->start($id, $account, $now);
            }
        }
    }
    private function poll(string $id,int $now):void
    {
        $generation=$this->generation[$id];
        $this->nextPoll[$id]=$now+60000;
        $this->polls[$id]=$this->clients[$id]->wallet();
        $this->polls[$id]->then(function(array $balances)use($id,$generation):void {
            if ($this->closed || $generation!==$this->generation[$id] || $this->states[$id]['state']==='AUTH_BLOCKED') { return; }
            $at=(int)floor(microtime(true)*1000);
            if ($this->monitor->sample($id,$at,$balances)) {
                $s=&$this->states[$id];
                if ($s['rest_ok'] && $balances!==$s['balances']) {
                    $s['rest_ok']=false;
                    $s['state']='RECONCILING';
                    $this->invalidateLocal($id,'wallet_change','balance');
                    ++$s['event_sequence'];
                }
                if (!$s['failures']) { $s['due']=0; }
            }
        })->then(null,function(Throwable $e)use($id,$generation):void {
            if ($this->closed || $generation!==$this->generation[$id]) { return; }
            $this->monitor->gap($id);
            if (self::auth($e)) { $this->blockAuth($id,$e,'balance_monitor'); }
            else {
                $this->emit('warning','exchange_balance_gap',['account_id'=>$id],'Balance observation interrupted. Conversion inference suspended.');
            }
        })->finally(function()use($id,$generation):void {
            if ($generation===$this->generation[$id]) { unset($this->polls[$id]); }
        });
    }

    /** A duplicate may refresh transport liveness, never financial readiness or REST freshness. */
    private function repeatedBalance(string $id, mixed $payload): bool
    {
        $current = CryptocomBalance::units($payload) ?? CryptocomBalance::emptyFingerprint($payload);
        $previous = $this->balanceBaseline[$id] ?? null;
        $this->balanceBaseline[$id] = $current;
        $kind = match (true) {
            $current === null => 'unverified',
            is_string($current) => $current === $previous ? 'empty_repeated' : 'empty_notice',
            $previous === null => 'initial',
            $previous === $current => 'repeated',
            default => 'changed',
        };
        $counts = $this->states[$id]['balance_events'] ?? [
            'initial'=>0, 'repeated'=>0, 'changed'=>0, 'unverified'=>0, 'empty_notice'=>0, 'empty_repeated'=>0,
        ];
        ++$counts[$kind];
        $this->states[$id]['balance_events'] = $counts;
        return $kind === 'repeated' || $kind === 'empty_repeated';
    }

    private function watch(string $id, string $channel, ?string $symbol, int $now): void
    {
        $key = $channel.':'.($symbol ?? 'account');
        $state = $this->states[$id]['ws'][$key] ?? ['state' => 'pending','due' => 0];
        if ($this->states[$id]['state']==='AUTH_BLOCKED' || isset($this->watchers[$id][$key])
            || $now < max($state['due'],$this->wsRetryAt[$id]??0)) {
            return;
        }
        $generation = $this->generation[$id];
        $wsGeneration = $this->wsGeneration[$id]??0;
        $this->watchers[$id][$key] = true;
        try {
            $promise = $this->clients[$id]->watch($channel, $symbol);
            $this->watchers[$id][$key] = $promise;
            $promise->then(function ($payload) use ($id, $key, $channel, $generation, $wsGeneration, $symbol): void {
                if ($this->closed || $generation !== $this->generation[$id]
                    || $wsGeneration !== ($this->wsGeneration[$id]??0) || $this->states[$id]['state']==='AUTH_BLOCKED') {
                    return;
                }unset($this->watchers[$id][$key]);
                $now = (int)floor(microtime(true) * 1000);
                $this->states[$id]['ws'][$key] = ['state' => 'connected','due' => $now + 50];
                $this->states[$id]['last_event_ms'] = $now;
                if (isset($this->weekly[$id])) {
                    $last=$this->states[$id]['quotes'][$payload['symbol']??'']['last']??0;
                    $change=$last>0 && is_numeric($payload['last']??null)?abs((float)$payload['last']/$last-1):0;
                    $volume=$channel==='trades' && is_array($payload)?array_sum(array_column($payload,'amount')):0;
                    if ($channel==='ticker' && $symbol!==null) {
                        $volume=$this->weekly[$id]->tickerVolume($symbol,$payload['baseVolume']??$payload['quoteVolume']??null);
                    }
                    $count=is_array($payload)?count($payload):1;
                    $this->weekly[$id]->observe($now,[$change,$volume,$channel==='orders'?$count:0,
                        $channel==='trades'?$count:0,0,1],$symbol);
                }
                if ($channel === 'balance' && $this->accountExchanges[$id] === 'cryptocom'
                    && $this->repeatedBalance($id, $payload)) { return; }
                if ($channel !== 'ticker') {
                    if ($channel !== 'balance') { unset($this->balanceBaseline[$id]); }
                    $this->states[$id]['event_sequence']++;
                } elseif (is_array($payload)) {
                    try {
                        $quote = Normalize::quote($payload);
                        $this->states[$id]['quotes'][$quote['symbol']] = $quote;
                    } catch (Throwable) {/* An incomplete quote is not tradable data. */
                    }
                }
                if ($channel !== 'ticker') {
                    $this->states[$id]['due'] = min($this->states[$id]['due'], $now + 250);
                    $this->states[$id]['rest_ok'] = false;
                    $this->states[$id]['state'] = 'RECONCILING';
                    $this->invalidateLocal($id,'private_event',$channel);
                }
            }, function (Throwable $error) use ($id, $key, $generation, $wsGeneration): void {
                if ($this->closed || $generation !== $this->generation[$id]) { return; }
                if ($wsGeneration !== ($this->wsGeneration[$id]??0)) {
                    // Permission failures remain authoritative even when a sibling
                    // transport failure has already retired this connection.
                    if (self::auth($error)) { $this->blockAuth($id,$error,'websocket:'.$key); }
                    return;
                }
                if ($this->states[$id]['state']==='AUTH_BLOCKED') { return; }
                $this->webSocketFailed($id,$key,$error,(int)floor(microtime(true)*1000));
            });
        } catch (Throwable $error) {
            if($wsGeneration===($this->wsGeneration[$id]??0)) {
                $this->webSocketFailed($id,$key,$error,$now);
            }
        }
    }

    private function webSocketFailed(string $id,string $key,Throwable $error,int $now):void
    {
        // A connection serves every channel. Retire its callbacks BEFORE close()
        // rejects siblings, so they cannot reset a replacement or erase its watchers.
        $this->wsGeneration[$id]=($this->wsGeneration[$id]??0)+1;
        $due=$now+$this->settings['ws_retry_ms'];$this->wsRetryAt[$id]=$due;
        $keys=array_unique([...array_keys($this->states[$id]['ws']),...array_keys($this->watchers[$id]??[]),$key]);
        unset($this->watchers[$id],$this->balanceBaseline[$id]);
        foreach($keys as $channel){$this->states[$id]['ws'][$channel]=['state'=>'unavailable','due'=>$due];}
        if(self::auth($error)) {
            $this->blockAuth($id,$error,'websocket:'.$key);
            return;
        }
        $this->states[$id]['due']=$now;
        $this->states[$id]['rest_ok']=false;
        $this->invalidateLocal($id,'websocket_failure',explode(':',$key,2)[0]);
        try{$this->clients[$id]->resetWebSocket();}
        catch(Throwable $resetError) {
            if(self::auth($resetError)){$this->blockAuth($id,$resetError,'websocket:'.$key);return;}
            // The existing backoff applies even if transport recreation fails.
        }
        $this->emit('warning','exchange_websocket_unavailable',['account_id'=>$id,'channel'=>$key],
            'WebSocket unavailable; REST reconciliation requested.');
    }
    /** Freeze under the existing M3 lease. Network I/O and reconstruction begin on a later turn. */
    private function queueAudit(string $id,array $account,int $cutoff,array $balances):void
    {
        $start=(int)floor(microtime(true)*1000);
        if (isset($this->audits[$id]) || !$this->weekly[$id]->due($start)) { return; }
        $guard=null;
        try {
            $path=$this->dataDir.'/weekly-review.lock';
            if (is_link($path) || !($guard=fopen($path,'c+b')) || !flock($guard,LOCK_SH|LOCK_NB)) {
                throw new RuntimeException('Weekly review unavailable.');
            }
            $context=$this->reconciler->context($id,$account);
            $context['cutoff_balances']=$balances;
            if($this->clients[$id] instanceof CcxtAccount && is_file($this->db->path())){
                $this->audits[$id]=compact('start','cutoff','guard')+['cpu'=>self::cpuMs(),'wait_ms'=>0,'interruptions'=>0];
                $this->audits[$id]['reader']=new WeeklyWorker($this->dataDir,[
                    'database'=>$this->db->path(),'directory'=>$this->dataDir,'id'=>$id,'cutoff'=>$cutoff,
                    'expected'=>WeeklyWorker::stamp($this->db,$id),
                    'exchange'=>$this->accountExchanges[$id],'settings'=>$this->settings,'account'=>$account,'context'=>$context
                ],function(array $result)use($id):void{
                    if(isset($result['history_requests'])){$this->weekly[$id]->observe((int)floor(microtime(true)*1000),[5=>$result['history_requests']]);}
                    $this->finishAudit($id,$result);
                });
                $this->emit('info','weekly_review_started',['account_id'=>$id,'cutoff_ms'=>$cutoff],'Verifying frozen account history in a background worker.');
                return;
            }
            $snapshot=(new Ledger($this->db))->accountSnapshot($id,true);
            $this->audits[$id]=compact('start','cutoff','guard')+['cpu'=>self::cpuMs(),'wait_ms'=>0,'interruptions'=>0];
            Loop::futureTick(function()use($id,$account,$snapshot,$context,$start,$cutoff):void {
                if ($this->closed) { return; }
                $promise=async(function()use($id,$account,$snapshot,$context,$start,$cutoff):array {
                    $since=$this->hard?->reviewFloor($id,$snapshot,$context['since_ms'],$cutoff)??$context['since_ms'];
                    $audit=new WeeklyAudit($snapshot,$since,$cutoff);
                    // Movement decisions can link postings across a candidate boundary.
                    // Fetch their full evidence even if comparison begins at H1.
                    $context['cutoff_ms']=$cutoff;
                    // For a verified prefix, use the shorter history where the venue
                    // does not need earlier postings for cross-boundary classification.
                    if (!in_array($this->accountExchanges[$id],['kraken','cryptocom'],true)
                        && empty($snapshot['movement_reviews'])) {
                        $context['since_ms']=$since;
                    }
                    $this->emit('info','weekly_review_started',['account_id'=>$id,'since_ms'=>$since,
                        'cutoff_ms'=>$cutoff],'Verifying frozen account history.');
                    $reader=($this->factory)($this->accountExchanges[$id],$this->settings,$account);
                    $this->audits[$id]['reader']=$reader;
                    if($reader instanceof CcxtAccount){$reader->historyDirectory($this->dataDir.'/reconciliation');}
                    $batch=await($reader->weeklyHistory($context));
                    if ($this->closed) { throw new RuntimeException('Review stopped.'); }
                    if (method_exists($reader,'snapshotProgress')) {
                        $this->weekly[$id]->observe((int)floor(microtime(true)*1000),[5=>$reader->snapshotProgress()['requests_started']??0]);
                    }
                    $result=$audit->compare($batch,function():void {
                        $deferred=new \React\Promise\Deferred();
                        Loop::futureTick(static fn()=>$deferred->resolve(null));
                        await($deferred->promise());
                        if ($this->closed) { throw new RuntimeException('Review stopped.'); }
                    });
                    if($result['reconciled'] && $reader instanceof CcxtAccount){$reader->acceptCapture(['complete'=>true]+$batch);}
                    return $result;
                })();
                $promise->then(fn(array $result)=>$this->finishAudit($id,$result),
                    fn(Throwable $error)=>$this->finishAudit($id,['reconciled'=>false,'reason'=>'incomplete_review',
                        'error_type'=>$error::class,'cutoff_ms'=>$cutoff]));
            });
        } catch (Throwable $error) {
            $this->audits[$id]=compact('start','cutoff','guard');
            $this->finishAudit($id,['reconciled'=>false,'reason'=>'capture_failed','cutoff_ms'=>$cutoff]);
        }
    }

    private static function cpuMs():int
    {
        $usage=function_exists('getrusage')?getrusage():[];
        return 1000*(($usage['ru_utime.tv_sec']??0)+($usage['ru_stime.tv_sec']??0))
            +intdiv(($usage['ru_utime.tv_usec']??0)+($usage['ru_stime.tv_usec']??0),1000);
    }

    private function finishAudit(string $id,array $result):void
    {
        if ($this->closed || !isset($this->audits[$id])) { return; }
        $end=(int)floor(microtime(true)*1000);
        $start=$this->audits[$id]['start'];
        try {
            $duration=max(1,$end-$start);
            $run=$this->audits[$id];
            $result['cpu_fraction']??=min(1,max(0,self::cpuMs()-($run['cpu']??self::cpuMs()))/$duration);
            $result['interruptions']=$run['interruptions']??0;
            $result['lease_wait_ms']=$run['wait_ms']??0;
            $this->weekly[$id]->finish($start,$end,$result);
            $this->emit($result['reconciled']?'info':'warning','weekly_review_completed',
                ['account_id'=>$id,'duration_ms'=>max(1,$end-$start)]+$result,'Weekly financial review completed.');
        } catch (Throwable) {
            $this->emit('error','weekly_review_storage_failed',['account_id'=>$id],'Unable to persist weekly review.');
        } finally { $this->releaseAudit($id); }
    }

    private function releaseAudit(string $id):void
    {
        $audit=$this->audits[$id];
        unset($this->audits[$id]);
        if (is_resource($audit['guard'])) { fclose($audit['guard']); }
        if (isset($audit['reader']) && $audit['reader']!==$this->clients[$id]) {
            try { $audit['reader']->close(); } catch (Throwable) {}
        }
    }

    private function start(string $id, array $account, int $now): void
    {
        try {
            $lease = FinancialLease::acquire($this->db,[$id]);
        } catch (FinancialPreparationBusy) {
            if (isset($this->audits[$id])) { $this->audits[$id]['wait_ms']+=250; }
            // Another account's transfer preparation or an M5 evaluation owns
            // the financial state. Defer without invalidating that owner.
            $this->states[$id]['due'] = $now + 250;
            return;
        }
        $this->financialLeases[$id] = $lease;
        $this->lastFinancialAccount = $id;
        try {
            $initial = FinancialGeneration::snapshot($this->db);
            $origin = $initial[$id];
            $invalidation = $origin['generation'];
            $generation = $this->generation[$id];
            $eventSequence = $this->states[$id]['event_sequence'];
            $this->tasks[$id] = true;
            $this->syncs[$id] = ['started_at_ms' => $now, 'stage' => 'prepare_reconciliation',
                'next_log_at_ms' => $now + self::PROGRESS_INTERVAL_MS, 'capture'=>$initial];
            $this->states[$id]['due'] = $now + $this->settings['sync_interval_ms'];
            $this->emit('info', 'exchange_sync_started', $this->schedule->start($id,$now)+['account_id' => $id,
                'initial_capture'=>$this->states[$id]['cursor_ms']===null,
                'last_local_invalidation'=>$this->lastInvalidation[$id]??null], 'Synchronizing exchange account; collecting authoritative REST history.');
            $historyContext=null;
            $promise = async(function () use ($id, $account, &$historyContext): array {
                $captureState = &$this->syncs[$id]['capture'];
                $context = $this->reconciler->context($id, $account);
                $context['transfer_since_ms'] = $context['since_ms'];
                if($this->clients[$id] instanceof CcxtAccount){
                    $context['reader_identity']=$this->clients[$id]->historyIdentity();
                    $context=HistoryWatermark::context($this->db,$id,$context,$this->settings,
                        $this->states[$id]['cursor_ms']===null || $this->reviews->waiting($id) || ($this->hard?->verificationPending($id)??false)
                            || !$this->clients[$id]->supports('fetchOrderTrades'),$this->settings['overlap_ms']);
                    $historyContext=$context;
                } elseif (!$this->reviews->waiting($id) && $this->states[$id]['cursor_ms'] !== null && !($this->hard?->verificationPending($id) ?? false)) {
                    $context['since_ms'] = max($context['since_ms'], $this->states[$id]['cursor_ms'] - $this->settings['overlap_ms']);
                }
                if (!$this->reviews->waiting($id) && $this->states[$id]['cursor_ms'] === null && $this->accountExchanges[$id] === 'ndax'
                    && !($this->hard?->verificationPending($id) ?? false) && $this->clients[$id] instanceof CcxtAccount) {
                    $context['startup_match'] = fn(string $order, string $symbol, array $fills) =>
                        $this->reconciler->matchingFill($id, $order, $symbol, $fills);
                }
                if(!$this->reviews->waiting($id) && !($this->hard?->verificationPending($id)??false)){
                    $context['cancelled_match']=fn(array $order,array $fills)=>$this->reconciler->cancelledFillsMatch($id,$order,$fills);
                    $context['terminal_match']=fn(string $order,string $symbol,array $fills)=>$this->reconciler->matchingFill($id,$order,$symbol,$fills);
                }
                // A private startup event makes this account's existing capture
                // unusable. Stop between successful reads, never mask a failed call.
                if ($this->clients[$id] instanceof CcxtAccount && $this->states[$id]['cursor_ms']===null
                    && empty($this->states[$id]['snapshot_retries']) && in_array('ndax',$this->accountExchanges,true)
                    && in_array($this->accountExchanges[$id],['kraken','cryptocom'],true)) {
                    $sequence=$this->states[$id]['event_sequence'];
                    $context['startup_guard']=function()use($id,$sequence,&$captureState):void {
                        if ($this->states[$id]['event_sequence']===$sequence) { return; }
                        $this->financialLeases[$id]->assertHeld($this->db);
                        throw new SnapshotSuperseded($captureState,FinancialGeneration::snapshot($this->db));
                    };
                }
                $this->syncs[$id]['stage'] = 'rest_snapshot';
                if ($this->accountExchanges[$id] === 'ndax' && $this->clients[$id] instanceof CcxtAccount) {
                    // Unattributed changes still require the full NDAX guard.
                    // No transfer evidence, pricing or ledger writes cross this boundary.
                    $checkpoint = function () use ($id, &$captureState): bool {
                        if ($this->closed) { throw new RuntimeException('NDAX capture stopped.'); }
                        $this->financialLeases[$id]->assertHeld($this->db);
                        $current = FinancialGeneration::snapshot($this->db);
                        if ($current === $captureState) { return false; }
                        $conflict = new SnapshotSuperseded($captureState, $current);
                        if (!$conflict->changes) { throw $conflict; }
                        foreach ($conflict->changes as $peer=>$kind) {
                            if ($peer===$id || $kind==='account_set') { throw $conflict; }
                            if ($kind==='invalidation') { continue; }
                            if ($kind!=='revision' || !$this->compatible($id,
                                [$peer=>$captureState[$peer]],[$peer=>$current[$peer]])) {
                                throw $conflict;
                            }
                        }
                        $peers=[];
                        foreach ($conflict->changes as $peer=>$kind) {
                            $local=($this->localInvalidations[$peer]??null)===$current[$peer]['generation'];
                            $peers[]=['invalidation'=>$local?($this->lastInvalidation[$peer]??null):null,'exchange'=>$this->accountExchanges[$peer]??'unknown','change'=>$kind,
                                'origin'=>($this->published[$peer]??null)===$current[$peer]?'reconciliation':
                                    ((($this->localInvalidations[$peer]??null)===$current[$peer]['generation'])?'local_invalidation':'unattributed')];
                        }
                        $this->emit('info','exchange_history_peer_change',['account_id'=>$id,'peers'=>$peers],
                            'Peer financial evidence changed during NDAX capture.');
                        $captureState = $current;
                        return true;
                    };
                    $batch = await($this->clients[$id]->snapshot($context, $checkpoint));
                } else {
                    $batch=await($this->clients[$id]->snapshot($context));
                }
                $current = FinancialGeneration::snapshot($this->db);
                if (!$this->compatible($id,$captureState,$current)) {
                    throw new SnapshotSuperseded($captureState, $current);
                }
                if ($this->reviews->waiting($id) || !empty($batch['unclassified_movements'])
                    || $context['since_ms']===$context['transfer_since_ms']) {
                    $prior=$this->reviews->capture($id,$this->accountExchanges[$id],$account,$batch);
                    if ($prior!==null && $this->db->revision($id)===$prior+1) {
                        // Only adjacent review-only revisions can span an unrelated
                        // capture. A posting, CSV or external write breaks this range.
                        $start=($this->annotations[$id][1]??null)===$prior?$this->annotations[$id][0]:$prior;
                        $this->annotations[$id]=[$start,$prior+1];
                    }
                }
                $batch = (new MovementDecisions($this->db))->prepare($id,$batch);
                foreach ($this->movementReviews->observeLedgerMovements($id, $batch) as $review) {
                    $changed = $review['changed'];
                    unset($review['changed']);
                    if (!$changed) { continue; }
                    $rejected = $review['decision'] === 'reject';
                    $this->emit($rejected ? 'error' : 'warning',
                        $rejected ? 'exchange_movement_rejected' : 'exchange_user_deposit_review_pending',
                        ['account_id' => $id] + $review,
                        $rejected
                            ? (($review['reason']??null)==='kraken_ledger_origin_requires_review'
                                ? 'Kraken ledger movement requires origin or funding evidence; reconciliation blocked.'
                                : 'Unclassified ledger movement was rejected and red-flagged: inter-user transfer support is not established for this exchange.')
                            : 'Unclassified ledger movement was soft-labeled user_deposit; confirmation or an explanation is pending.');
                }
                $previousReviews = $this->transferReviews->pending($id, 1)['count'];
                $previousConfirmed = $this->transferReviews->confirmed($id, 1)['count'];
                $this->transferReviews->observe($id, $batch);
                $pendingReviews = $this->transferReviews->pending($id, 1)['count'];
                $confirmedTransfers = $this->transferReviews->confirmed($id, 1)['count'];
                if ($confirmedTransfers > $previousConfirmed) {
                    $this->emit('info', 'exchange_user_transfers_confirmed', ['account_id' => $id,
                        'new_labels' => $confirmedTransfers - $previousConfirmed, 'confirmed_labels' => $confirmedTransfers,
                        'status' => 'confirmed'],
                        'Exchange history explicitly identifies user transfers; their labels are confirmed.');
                }
                if ($pendingReviews > $previousReviews) {
                    $this->emit('info', 'exchange_transfer_review_pending', ['account_id' => $id,
                        'new_labels' => $pendingReviews - $previousReviews, 'pending_labels' => $pendingReviews,
                        'status' => 'pending_confirmation'],
                        'Possible user transfers were soft-labeled; confirmation or an explanation is pending for the future UI.');
                }
                if ($this->clients[$id] instanceof CcxtAccount && $this->monitor->needsRate($id)) {
                    $rates=new Prices($this->clients[$id]->publicClient(),$account,$this->settings['timeout_ms'],
                        candles:HistoricalCandles::open($this->dataDir));
                    try { $this->monitor->historical($id,$rates); }
                    finally { $rates->close(); }
                    $afterPrice=FinancialGeneration::snapshot($this->db);
                    if (!$this->compatible($id,$current,$afterPrice)) { throw new SnapshotSuperseded($current,$afterPrice); }
                }
                // A peer can publish a transfer while public pricing is in flight.
                // Replan once from the original private capture, never from stale rates.
                for ($pass=0;;++$pass) {
                    $prepared=await($this->preparation->prepare($id, $batch, $account,
                        $this->clients[$id] instanceof CcxtAccount ? $this->clients[$id]->publicClient() : null,
                        function (array $progress) use ($id): void {
                            if (!$this->closed && isset($this->syncs[$id])) {
                                $this->syncs[$id] = array_replace($this->syncs[$id], $progress);
                            }
                        },$this->compatible(...)));
                    if ($pass || !$this->preparation->planChanged($id,$prepared)) { return $prepared; }
                    $this->syncs[$id]['dependency_replans']=1;
                }
            })();
            $this->tasks[$id] = $promise;
            $promise->then(function (array $batch) use ($id, $account, $generation, $eventSequence, $invalidation, $origin, $lease, &$historyContext): void {
                if ($this->closed || $generation !== $this->generation[$id]) {
                    $lease->close();
                    unset($this->financialLeases[$id]);
                    return;
                }
                try {
                    $this->syncs[$id]['stage'] = 'reconcile_account';
                    $this->financialLeases[$id]->assertHeld($this->db);
                    if ($eventSequence !== $this->states[$id]['event_sequence']
                        || $invalidation !== FinancialGeneration::current($this->db, $id)) {
                        $this->states[$id]['due'] = 0;
                        return;
                    }
                    $wallet=$this->accounting->rows('SELECT wallet_balances_json FROM exchange_accounts WHERE id=?',[$id])[0];
                    $priorRevision=$this->db->revision($id);
                    $result = $this->preparation->apply($id, $batch, $account,
                        function (array $progress) use ($id): void {
                            $this->syncs[$id] = array_replace($this->syncs[$id], $progress);
                        },$lease,$invalidation);
                    $published=$this->published[$id]=FinancialGeneration::snapshot($this->db)[$id];
                    if ($result['reconciled'] && $this->dataDir !== null) {
                        \Trademinator\Client\M1\Paths::atomicJson(
                            \Trademinator\Client\M2\CommercialState::directory($this->dataDir).'/wallet-'.hash('sha256', $id).'.json',
                            ['account_id' => $id, 'revision' => $this->db->revision($id), 'at_ms' => $result['at_ms'], 'balances' => $result['balances']]);
                    }
                    // Only a completed wallet read counts. WS invalidations and status rendering do not.
                    if ($this->onWalletReview !== null && isset($result['balances'])) {
                        try { ($this->onWalletReview)($this->accountExchanges[$id], $id); }
                        catch (Throwable) {
                            $this->emit('warning', 'market_check_unavailable', ['account_id'=>$id], 'Wallet market check could not be queued.');
                        }
                    }
                    unset($this->states[$id]['snapshot_retries'], $this->states[$id]['snapshot_changes']);
                    // A later return to an older WS value must not look like a duplicate.
                    $baseline = $this->balanceBaseline[$id] ?? null;
                    $balances = $result['balances'] ?? null;
                    if (is_string($baseline)) {
                        // Only independently confirmed zero holdings can retain an empty notice
                        // across a completed read. A funded wallet needs a new invalidation.
                        if (!is_array($balances) || array_filter($balances, static fn($b) => ($b['total'] ?? null) !== '0')) {
                            unset($this->balanceBaseline[$id]);
                        }
                    } elseif ($baseline !== $balances) {
                        unset($this->balanceBaseline[$id]);
                    }
                    $financial = array_intersect_key($result, array_flip(['reconciled','discrepancies','at_ms','balances']));
                    $this->states[$id] = array_replace($this->states[$id], $financial, ['quotes' => $batch['quotes'] ?? $this->states[$id]['quotes'],'rest_ok' => $result['reconciled'],'state' => $result['reconciled'] ? 'READY' : (isset($result['review_required'])?'REVIEW_REQUIRED':'RECONCILING'),'warning' => $result['reconciled'] ? null : ($result['review_required']??'wallet_discrepancy'),'failures' => 0,'due' => (int)floor(microtime(true) * 1000) + $this->settings['sync_interval_ms']]);
                    if ($result['reconciled']) {
                        $this->states[$id]['cursor_ms'] = $batch['started_at_ms'] ?? $batch['at_ms'];
                        if($historyContext!==null){$this->db->transaction(function()use($id,$historyContext,$batch):void{
                            $this->financialLeases[$id]->assertHeld($this->db);
                            HistoryWatermark::remember($this->db,$id,$historyContext,$batch);
                        });}
                        if($this->clients[$id] instanceof CcxtAccount){$this->clients[$id]->acceptCapture($batch);}
                    }
                    if ($result['reconciled']) {
                        $this->monitor->settled($id,$batch);
                    } elseif (!empty($result['discrepancies'])) {
                        $this->states[$id]['warning']=$this->monitor->warning($id,(int)floor(microtime(true)*1000));
                    }
                    $previous=array_column($this->transferCandidates,'withdrawal','deposit');
                    $this->transferCandidates = $result['transfer_candidates'];
                    $this->transferBlocks = $result['transfer_blocks'];
                    foreach ($result['transfer_links'] as $link) {
                        $receiver=$link['rate_account']??null;
                        if ($receiver!==null && $receiver!==$id && isset($this->states[$receiver])
                            && ($previous[$link['deposit']]??null)!==$link['withdrawal']
                            && $this->states[$receiver]['state']!=='AUTH_BLOCKED') {
                            $this->states[$receiver]['due']=0;
                        }
                        $this->emit(($link['linked'] ?? false) ? 'info' : 'warning', 'exchange_transfer_match', $link, 'Transfer matching reviewed.');
                    }
                    foreach ($result['affected_accounts'] as $other) {
                        if ($other === $id || !isset($this->states[$other])) { continue; }
                        $this->states[$other]['rest_ok'] = false;
                        if ($this->states[$other]['state'] === 'AUTH_BLOCKED') { continue; }
                        $this->states[$other]['state'] = 'RECONCILING';
                        $this->states[$other]['warning'] = 'transfer_reconciliation_required';
                        $this->states[$other]['due'] = 0;
                    }
                    if ($this->hard !== null && $result['reconciled']) {
                        $this->syncs[$id]['stage'] = 'hardpoint_verification';
                        $this->hard->verifyPending($id, $batch);
                        $this->syncs[$id]['stage'] = 'hardpoint_capture';
                        $this->hard->capture($id);
                    }
                    if (isset($this->weekly[$id]) && $this->clients[$id] instanceof CcxtAccount) {
                        $this->weekly[$id]->observe((int)floor(microtime(true)*1000),
                            [5=>$this->clients[$id]->snapshotProgress()['requests_started']??0]);
                    }
                    if ($result['reconciled'] && isset($this->weekly[$id])) {
                        $this->queueAudit($id,$account,$batch['at_ms'],$result['balances']);
                    }
                    if (($batch['history_only_orders'] ?? 0) > 0) {
                        $this->emit('info', 'exchange_historical_orders_imported',
                            ['account_id' => $id, 'orders' => $batch['history_only_orders']],
                            'Verified historical executions retained. Original order details and final status are unavailable.');
                    }
                    unset($this->states[$id]['last_error'], $this->states[$id]['last_review']);
                    if ($result['reconciled'] && $this->states[$id]['state']==='READY') {
                        $totals=array_map(static fn($b)=>$b['total'],$result['balances']);
                        if ($published['revision']===$origin['revision'] && !$result['affected_accounts']
                            && $published['generation']===$result['invalidation_generation']
                            && Numbers::decode($wallet['wallet_balances_json'])===Ledger::normalizeBalances($totals)) {
                            $this->advancePeer($id,$origin,$published,'unchanged');
                        } elseif ($priorRevision===$origin['revision'] && $published['revision']===$result['prepared_revision']
                            && $published['generation']===$result['invalidation_generation']
                            && !array_diff($result['affected_accounts'],[$id])) {
                            $this->advancePeer($id,$origin,$published,'publication');
                        }
                        $this->reviews->finishReceipt($id,$batch);
                    }
                    $this->emit($result['reconciled'] ? 'info' : 'warning', 'exchange_sync_completed',
                        ($result['reconciled']?$this->schedule->complete($id,(int)floor(microtime(true)*1000)):[])+[
                        'isolated_peer_events'=>$this->syncs[$id]['isolated']??[],
                        'dependency_replans'=>$this->syncs[$id]['dependency_replans']??0,
                        'bitso_http'=>$this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['bitso_http']??null) : null,
                        'account_id' => $id,'reconciled' => $result['reconciled'],'discrepancies' => $result['discrepancies'],
                        'reader_ms'=>$this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['reader_ms']??[]) : [],
                        'reader_calls'=>$this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['reader_calls']??[]) : [],
                        'cancelled_fill_lists_saved'=>$this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['cancelled_fill_lists_saved']??0) : 0,
                        'pricing'=>$this->preparation->pricingStats($id),
                        'ndax_http'=>$this->accountExchanges[$id]==='ndax' && $this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['ndax_http']??null) : null,
                        'ndax_scans'=>$this->accountExchanges[$id]==='ndax' && $this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['ndax_scans']??[]) : [],
                        'historical_candles'=>$this->preparation->candleStats($id),
                        'soft_h'=>$this->reconciler->inventoryPreview($id)['soft_h']??null,
                        'verified_startup_peers'=>$this->syncs[$id]['verified_startup_peers']??0,
                        'unchanged_peer_refreshes'=>$this->syncs[$id]['unchanged_peers']??0,
                        'history_rechecks'=>$this->clients[$id] instanceof CcxtAccount
                            ? ($this->clients[$id]->snapshotProgress()['ndax_history_rechecks']??0) : 0],
                        'Exchange account synchronization completed.');
                } catch (Throwable $error) {
                    $this->failed($id, $error);
                } finally {
                    $this->reviews->finishReceipt($id);
                    $lease->close();
                    unset($this->financialLeases[$id]);
                    unset($this->tasks[$id], $this->syncs[$id]);
                }
            }, function (Throwable $error) use ($id, $generation, $lease): void {
                $this->reviews->failed($id);
                try {
                    if ($this->closed || $generation !== $this->generation[$id]) { return; }
                    if ($error instanceof SnapshotSuperseded) {
                        $this->retrySnapshot($id, $error);
                        return;
                    }
                    $stage = $this->syncs[$id]['stage'];
                    $this->failed($id, $error, $stage);
                } finally {
                    $lease->close();
                    unset($this->financialLeases[$id], $this->tasks[$id], $this->syncs[$id]);
                }
            });
        } catch (Throwable $error) {
            try {
                $this->reviews->failed($id);
                $stage = $this->syncs[$id]['stage'] ?? 'prepare_reconciliation';
                $this->failed($id, $error, $stage);
            } finally {
                $lease->close();
                unset($this->financialLeases[$id], $this->tasks[$id], $this->syncs[$id]);
            }
        }
    }
    /** Discard the entire capture before any movement, review or wallet handoff. */
    private function retrySnapshot(string $id, SnapshotSuperseded $error): void
    {
        if (isset($this->audits[$id])) { ++$this->audits[$id]['interruptions']; }
        $state = &$this->states[$id];
        $state['rest_ok'] = false;
        $this->invalidateLocal($id,'snapshot_retry');
        if ($state['state'] === 'AUTH_BLOCKED') { return; }
        $attempt = ($state['snapshot_retries'] ?? 0) + 1;
        $delay = min($this->settings['retry_max_ms'], $this->settings['retry_base_ms'] * (2 ** min(16, $attempt - 1)));
        $state['snapshot_retries'] = $attempt;
        $state['snapshot_changes'] = $error->changes;
        $state['state'] = 'RECONCILING';
        $state['warning'] = $attempt >= 3 ? 'repeated_snapshot_changes' : 'snapshot_superseded';
        $state['due'] = (int)floor(microtime(true) * 1000) + $delay;
        if (!$state['failures']) { unset($state['last_error']); }
        $this->emit($attempt >= 3 ? 'warning' : 'info', 'exchange_snapshot_superseded', [
            'account_id'=>$id, 'exchange'=>$this->accountExchanges[$id],
            'changes'=>$error->changes, 'attempt'=>$attempt, 'retry_in_ms'=>$delay,
        ], 'Account data changed during the history read. Discarded the snapshot. New orders remain blocked pending reconciliation.');
    }

    private static function auth(Throwable $e): bool
    {
        return is_a($e, 'ccxt\\AuthenticationError') || is_a($e, 'ccxt\\PermissionDenied') || is_a($e, 'ccxt\\AccountSuspended');
    }
    private function failed(string $id, Throwable $error, ?string $stage = null): void
    {
        $this->monitor->gap($id);
        unset($this->states[$id]['snapshot_retries'], $this->states[$id]['snapshot_changes']);
        $stage ??= $this->syncs[$id]['stage'] ?? 'reconcile_account';
        $this->invalidateLocal($id,'capture_failed');
        $this->states[$id]['rest_ok'] = false;
        if (self::auth($error)) {
            $this->blockAuth($id, $error, $stage);
            return;
        }
        if ($error instanceof InventoryEvidenceError) {
            $review = $this->movementReviews->observeInventoryGap($id, $error);
            if ($review !== null) {
                unset($review['changed']);
                $display = self::reviewForDisplay($review);
                $changed = ($this->states[$id]['last_review'] ?? null) !== $display;
                $this->states[$id]['last_review'] = $display;
                if ($review['decision'] === 'soft_label' && $review['status'] === 'pending_confirmation') {
                    // A durable review is not a transient transport failure. Keep
                    // checking for new history at the normal synchronization cadence.
                    $this->states[$id]['state'] = 'REVIEW_REQUIRED';
                    $this->states[$id]['failures'] = 0;
                    $this->states[$id]['warning'] = 'exchange_history_gap';
                    $this->states[$id]['due'] = (int)floor(microtime(true) * 1000) + $this->settings['sync_interval_ms'];
                    unset($this->states[$id]['last_error']);
                    if ($changed) {
                        $this->emit('warning', 'exchange_history_gap', ['account_id' => $id] + $display,
                            'Imported history cannot explain at least '.$review['minimum_unexplained_amount'].' '.$review['currency']
                            .' needed by '.$review['required_by'].'. This is a funding gap, not an observed user deposit.'
                            .' Missing trades, conversions or earlier funding may explain it. Accounting remains unverified; new orders are blocked.');
                    }
                    return;
                }
                if ($changed && $review['decision'] === 'reject' && $review['status'] === 'rejected') {
                    $this->emit('error', 'exchange_movement_rejected', ['account_id' => $id, 'red_flag' => true] + $review,
                        'Unclassified funding was rejected and red-flagged: inter-user transfer support is not established for this exchange.');
                }
            }
        }
        $failures = ++$this->states[$id]['failures'];
        $delay = min($this->settings['retry_max_ms'], $this->settings['retry_base_ms'] * (2 ** min(16, $failures - 1)));
        $this->states[$id]['state'] = 'RECOVERING';
        $this->states[$id]['warning'] = 'exchange_reconciliation_required';
        $this->states[$id]['due'] = (int)floor(microtime(true) * 1000) + $delay;
        $this->clients[$id]->resetRest();
        $exchange = $this->accounting->rows('SELECT exchange FROM exchange_accounts WHERE id=?', [$id])[0]['exchange'];
        $call = $this->clients[$id] instanceof CcxtAccount ? $this->clients[$id]->failureContext($error) : [];
        $diagnostic = array_merge(['account_id' => $id, 'exchange' => $exchange,
            'stage' => $stage, 'operation' => $stage, 'error_type' => get_class($error)],
            $call, SyncDiagnostics::describe($error, $exchange));
        $this->states[$id]['last_error'] = $diagnostic;
        $summary = $exchange.' '.$diagnostic['operation'].(empty($diagnostic['symbol']) ? '' : ' '.$diagnostic['symbol']);
        if (isset($diagnostic['exchange_code'])) {
            $summary .= ' ('.$diagnostic['exchange_code'].')';
        }
        if (isset($diagnostic['http_status'])) {
            $summary .= ' (HTTP '.$diagnostic['http_status'].')';
        }
        if (isset($diagnostic['source_file'], $diagnostic['source_line'])) {
            $summary .= ' ('.$diagnostic['source_file'].':'.$diagnostic['source_line'].')';
        }
        $this->emit('warning', 'exchange_sync_failed', $diagnostic + ['retry_in_ms' => $delay],
            $summary.': '.$diagnostic['detail'].' New orders are blocked.');
    }
    private function blockAuth(string $id, Throwable $error, string $stage): void
    {
        $this->monitor->gap($id);
        $this->states[$id]['state'] = 'AUTH_BLOCKED';
        $this->states[$id]['rest_ok'] = false;
        $this->states[$id]['warning'] = 'credentials_or_permissions';
        $this->invalidateLocal($id,'auth_blocked');
        // Do not emit raw exception messages: exchange responses can echo keys/signatures.
        $diagnostic = $error instanceof CredentialError ? $error->diagnostic : match (true) {
            is_a($error, 'ccxt\\AccountSuspended') => ['reason' => 'account_suspended', 'detail' => 'Exchange reports that this account is suspended. Check account status with the exchange.'],
            is_a($error, 'ccxt\\PermissionDenied') => ['reason' => 'permission_denied', 'detail' => 'Exchange denied access. Check private balance/order/trade/ledger read permissions and API IP restrictions.'],
            default => ['reason' => 'authentication_rejected', 'detail' => 'Exchange rejected authentication. Check the API key/secret pair, key validity, IP restrictions, and system clock.'],
        };
        $exchange = $this->accounting->rows('SELECT exchange FROM exchange_accounts WHERE id=?', [$id])[0]['exchange'];
        $specific = SyncDiagnostics::describe($error, $exchange);
        if (($specific['reason'] ?? null) === 'ip_not_whitelisted') {
            $diagnostic = $specific;
            $this->states[$id]['warning'] = 'ip_not_whitelisted';
        }
        $diagnostic = array_merge(['account_id' => $id, 'exchange' => $exchange, 'stage' => $stage], $diagnostic);
        $this->states[$id]['auth_error'] = $diagnostic;
        $this->emit('error', 'exchange_auth_blocked', $diagnostic,
            ($diagnostic['config_field'] ?? $exchange).': '.$diagnostic['detail'].' Recheck exchange access in Reviews after correcting the problem.');
    }
    public function ready(string $marketId, ?int $now = null): array
    {
        $now ??= (int)floor(microtime(true) * 1000);
        $m = $this->accounting->rows('SELECT * FROM markets WHERE id=?', [$marketId])[0] ?? throw new RuntimeException('Unknown market.');
        $s = $this->states[$m['account_id']] ?? null;
        $reasons = [];
        if (isset($this->weekly[$m['account_id']]) && WeeklyReview::blocked($this->dataDir,$m['account_id'],$m['symbol'])) {
            $reasons[]='weekly_reconciliation_required';
        }
        if (isset($this->transferBlocks[$marketId])) {
            $reasons[] = $this->transferBlocks[$marketId];
        }
        if ($m['state'] !== 'ACTIVE') {
            $reasons[] = 'market_not_active';
        }
        if (isset($this->pendingCsv[$m['account_id']]) || $s === null || !$s['rest_ok'] || $s['at_ms'] === null || $now < $s['at_ms'] || $now - $s['at_ms'] > $this->settings['sync_interval_ms'] + $this->settings['timeout_ms']) {
            $reasons[] = 'exchange_reconciliation_required';
        }
        $ledger = new Ledger($this->db);
        $state = $ledger->marketState($marketId);
        if (!$ledger->accountState($m['account_id'])['reconciled']) {
            $reasons[] = 'financial_revision_unreconciled';
        }
        if ($state['open_orders'] > 0) {
            $reasons[] = 'open_or_uncertain_order';
        }if (!$state['acquisition_cost_known']) {
            $reasons[] = 'acquisition_cost_unknown';
        }
        return ['ready' => $reasons === [],'reasons' => array_values(array_unique($reasons)),'live_execution_enabled' => false];
    }
    private function progressFor(string $id, ?int $now = null): array
    {
        if (!isset($this->tasks[$id])) {
            return ['in_progress' => false];
        }
        $now ??= (int)floor(microtime(true) * 1000);
        $sync = $this->syncs[$id];
        $progress = ['in_progress' => true, 'started_at_ms' => $sync['started_at_ms'],
            'elapsed_ms' => max(0, $now - $sync['started_at_ms']), 'stage' => $sync['stage']];
        if ($sync['stage'] === 'rest_snapshot' && $this->clients[$id] instanceof CcxtAccount) {
            $progress += $this->clients[$id]->snapshotProgress($now);
        }
        if ($sync['stage'] === 'deposit_pricing') {
            $progress['pricing'] = $sync['pricing'] ?? [];
            $progress += $this->preparation->progress($id, $now);
        }
        return $progress;
    }
    /** Present missing history separately from an observed transfer awaiting confirmation. */
    private static function reviewForDisplay(array $review): array
    {
        if (($review['source_kind'] ?? null) !== 'inventory_shortfall'
            || ($review['decision'] ?? null) !== 'soft_label'
            || ($review['status'] ?? null) !== 'pending_confirmation') {
            return $review;
        }
        // Preserve the stored review and policy; these are presentation fields only.
        unset($review['evidence']);
        return array_replace($review, ['decision' => 'review', 'label' => null,
            'status' => 'needs_explanation', 'reason' => 'historical_funding_gap']);
    }
    public function status(): array
    {
        $accounts = $this->states;
        foreach ($accounts as $id => &$state) {
            unset($state['due']);
            if (isset($this->weekly[$id])) {
                $state['weekly_review']=$this->weekly[$id]->status()+['in_progress'=>isset($this->audits[$id]),
                    'cutoff_ms'=>$this->audits[$id]['cutoff']??null];
            }
            $state['sync'] = $this->progressFor($id);
            if (($preview = $this->reconciler->inventoryPreview($id)) !== null) { $state['inventory_preview'] = $preview; }
            $state['transfer_review'] = $this->transferReviews->pending($id);
            $state['confirmed_user_transfers'] = $this->transferReviews->confirmed($id);
            $state['unclassified_review'] = $this->movementReviews->pending($id);
            $state['unclassified_review']['items'] = array_map(self::reviewForDisplay(...), $state['unclassified_review']['items']);
            if ($state['discrepancies'] !== []) {
                $state['adjustment_token'] = $this->adjustmentToken($id, $state);
            }$state['transport'] = count(array_filter($state['ws'], static fn ($s) => $s['state'] === 'connected')) > 0 ? 'websocket_with_rest' : 'rest';
        }unset($state);
        return ['coingecko_mappings' => $this->mappings?->status(), 'enabled' => $accounts !== [],'live_execution_enabled' => false,'accounts' => $accounts,'transfer_candidates' => $this->transferCandidates, 'transfer_blocks' => $this->transferBlocks];
    }
    public function evaluation(string $id):void
    {
        if (isset($this->weekly[$id])) {
            $this->weekly[$id]->observe((int)floor(microtime(true)*1000),[4=>1,5=>1]);
        }
    }

    public function configuredAccountIds(): array { return array_column($this->settings['accounts'], 'account_id'); }
    /** Existing bindings only; share with the private worker snapshot, never telemetry. */
    public function resolvedSettings(): array { return $this->settings; }
    private function commitCsv(string $id,array $intent):array
    {
        $lease=FinancialLease::acquire($this->db,[$id]);
        try {
            // Recheck the document against the newly committed ledger before writing.
            $result=(new Supplement($this->db))->upload($id,$intent['csv'],$intent['since'],true,$intent['remove']);
            if (!$result['known']) {
                $this->states[$id]['rest_ok']=false;
                $this->states[$id]['state']='RECONCILING';
                $this->states[$id]['due']=0;
            }
            $this->csvStatus[$id]=$intent['remove']?'csv_withdrawn':'csv_saved';
            return $result;
        } finally { $lease->close(); }
    }

    private function accessRecheckWait(string $id):int
    {
        return max(0,(int)ceil((($this->accessRecheckAt[$id]??0)-hrtime(true))/1000000));
    }

    /** Replace only a blocked account's reader. Readiness still requires a fresh full capture. */
    private function recheckAccess(string $id):array
    {
        if ($this->states[$id]['state']!=='AUTH_BLOCKED') { throw new RuntimeException('review_unavailable'); }
        if (isset($this->tasks[$id]) || isset($this->audits[$id]) || isset($this->pendingCsv[$id])
            || $this->accessRecheckWait($id)>0) { throw new RuntimeException('review_busy'); }
        try { $lease=FinancialLease::acquire($this->db,[$id]); }
        catch (FinancialPreparationBusy) { throw new RuntimeException('review_busy'); }
        try {
            $this->accessRecheckAt[$id]=hrtime(true)+10_000_000_000;
            // Retire callbacks before close/cancel can reject pending private reads.
            ++$this->generation[$id];
            $this->wsGeneration[$id]=($this->wsGeneration[$id]??0)+1;
            $poll=$this->polls[$id]??null;
            unset($this->polls[$id],$this->watchers[$id],$this->wsRetryAt[$id],
                $this->nextPoll[$id],$this->balanceBaseline[$id]);
            $this->monitor->gap($id);
            $this->reviews->resume($id,true);
            $this->invalidateLocal($id,'access_recheck');
            try { if (isset($this->clients[$id])) { $this->clients[$id]->close(); } } catch (Throwable) {}
            try { if (is_object($poll) && method_exists($poll,'cancel')) { $poll->cancel(); } } catch (Throwable) {}
            unset($this->clients[$id]);
            $this->states[$id]['ws']=[];
            $this->states[$id]['quotes']=[];
            $account=$this->settings['accounts'][array_search($id,array_column($this->settings['accounts'],'account_id'),true)];
            try {
                $client=($this->factory)($this->accountExchanges[$id],$this->settings,$account);
                if ($this->dataDir!==null && $client instanceof CcxtAccount) {
                    $client->historyDirectory($this->dataDir.'/reconciliation');
                }
                $this->clients[$id]=$client;
            } catch (Throwable $error) {
                if (self::auth($error)) {
                    $this->blockAuth($id,$error,'access_recheck');
                    return ['scheduled'=>false,'state'=>'AUTH_BLOCKED'];
                }
                throw new RuntimeException('review_unavailable');
            }
            $s=&$this->states[$id];
            $s['state']='RECONCILING';
            $s['rest_ok']=false;
            $s['warning']='access_recheck';
            $s['due']=0;
            $s['failures']=0;
            $s['at_ms']=$s['cursor_ms']=$s['last_event_ms']=null;
            unset($s['auth_error'],$s['last_error'],$s['snapshot_retries'],$s['snapshot_changes']);
            $this->emit('info','exchange_access_recheck_requested',['account_id'=>$id],
                'Exchange access recheck requested. Fresh reconciliation is required before new orders.');
            return ['scheduled'=>true,'state'=>'RECONCILING'];
        } finally { $lease->close(); }
    }

    /** Live wallets only refresh through normal reconciliation; no data is reset or rebuilt. */
    public function walletCommand(string $command,array $args):array
    {
        \Trademinator\Client\M4\WalletCommands::validate($command,$args);
        $id=$args['account'];$request=$args['request'];$now=(int)floor(microtime(true)*1000);
        if ($this->closed || !isset($this->states[$id]) || $args['mode']!=='live') { throw new RuntimeException('wallet_unavailable'); }
        if ($command==='wallets.options') {
            return ['complete'=>true,'sources'=>[['id'=>$id,'label'=>'Current exchange account','exchange'=>$this->accountExchanges[$id]]]];
        }
        $key=$id.':'.$request;
        if (isset($this->walletRefresh[$key])) {
            $job=&$this->walletRefresh[$key];
            if (isset($job['result'])) { return $job['result']; }
            $state=$this->states[$id];
            if (($state['rest_ok']??false) && ($state['at_ms']??0)>=$job['at_ms']) {
                return $job['result']=['complete'=>true,'at_ms'=>$state['at_ms']];
            }
            if ($state['state']==='AUTH_BLOCKED') {
                return $job['result']=['complete'=>true,'error'=>'Exchange access is blocked. Recheck exchange access from Reviews before refreshing.'];
            }
            if ($now-$job['at_ms']>300000) {
                return $job['result']=['complete'=>true,'error'=>'Exchange refresh timed out. Check synchronization in Reviews. Live data was not reset.'];
            }
            // An older in-flight capture may have completed after the request. Ask for a newer one.
            if (!isset($this->tasks[$id]) && ($state['at_ms']??0)<$job['at_ms']) { $this->states[$id]['due']=0; }
            return ['pending'=>true];
        }
        if ($command==='wallets.job') { throw new RuntimeException('wallet_unavailable'); }
        if ($command!=='wallets.reset') { throw new RuntimeException('invalid_arguments'); }
        if ($this->states[$id]['state']==='AUTH_BLOCKED') { $this->recheckAccess($id); }
        else { $this->command('exchange-refresh',['account'=>$id]); }
        // Refresh is read-only and safely repeatable after a daemon restart.
        $this->walletRefresh[$key]=['at_ms'=>$now];
        if (count($this->walletRefresh)>32) { array_shift($this->walletRefresh); }
        return ['pending'=>true];
    }

    public function reviews(string $command,array $args):array
    {
        $id=$args['account']??'';
        if ($this->closed || !isset($this->states[$id])) { throw new RuntimeException('review_unavailable'); }
        if ($command==='reviews.account') {
            $state=$this->states[$id];
            $state['sync']=$this->progressFor($id);
            if (isset($this->weekly[$id])) {
                $state['weekly_review']=$this->weekly[$id]->status()+['in_progress'=>isset($this->audits[$id])];
            }
            return $this->reviews->view($id,$state,$args['page']??0)+['csv_status'=>$this->csvStatus[$id]??null,
                'access_recheck_wait_ms'=>$this->accessRecheckWait($id)];
        }
        if ($command==='reviews.preview') {
            return (new Supplement($this->db))->upload($id,$args['csv']??'',array_column($this->settings['accounts'],'history_since_ms','account_id')[$id],false);
        }
        if (!in_array($command,['reviews.action','reviews.import'],true) || ($args['confirm']??null)!==true) { throw new RuntimeException('confirmation_required'); }
        if ($command==='reviews.action' && ($args['action']??null)==='recheck_access') {
            return $this->recheckAccess($id);
        }
        if ($this->states[$id]['state']==='AUTH_BLOCKED') { throw new RuntimeException('review_unavailable'); }
        if (isset($this->pendingCsv[$id])) { throw new RuntimeException('review_busy'); }
        if ($command==='reviews.import') {
            if ($this->reviews->waiting($id)) { throw new RuntimeException('review_busy'); }
            $intent=['csv'=>$args['csv']??'','remove'=>$args['remove']??false,
                'since'=>array_column($this->settings['accounts'],'history_since_ms','account_id')[$id]];
            if (!isset($this->tasks[$id]) && !isset($this->audits[$id])) {
                try { return $this->commitCsv($id,$intent); }
                catch (FinancialPreparationBusy) { /* another account owns the ledger */ }
            }
            $result=(new Supplement($this->db))->upload($id,$intent['csv'],$intent['since'],false,$intent['remove']);
            if ($result['known'] && !$intent['remove']) { return $result; }
            $this->pendingCsv[$id]=$intent;
            $this->csvStatus[$id]='csv_queued';
            return ['queued'=>true,'digest'=>$result['digest']];
        }
        // Only stage the intent here. The next full capture holds the financial
        // lease, checks the account generation and validates every proposal again.
        if (($args['action']??null)==='confirm') {
            if (isset($args['tickets'],$args['ticket'])) { throw new RuntimeException('invalid_arguments'); }
            $result=$this->reviews->request($id,'confirm',$args['tickets']??$args['ticket']??'',
                $args['reason']??'',isset($this->tasks[$id]));
            $this->states[$id]['due']=0;
            return $result;
        }
        if (($args['action']??null)==='acknowledge') {
            if (isset($args['tickets']) || !is_string($args['ticket']??null)) { throw new RuntimeException('invalid_arguments'); }
            if (isset($this->tasks[$id])) {
                return $this->reviews->request($id,'acknowledge',$args['ticket'],'',true);
            }
        }
        if (isset($this->tasks[$id])) { throw new RuntimeException('review_busy'); }
        try { $lease=FinancialLease::acquire($this->db,[$id]); }
        catch (FinancialPreparationBusy) { throw new RuntimeException('review_busy'); }
        try {
            $result=$this->reviews->request($id,$args['action']??'',$args['ticket']??'',$args['reason']??'');
            if (($args['action']??null)==='confirm_cost') {
                $this->states[$id]['rest_ok']=false;
                $this->states[$id]['state']='RECONCILING';
            }
            $this->states[$id]['due']=0;
            return $result;
        } finally { $lease->close(); }
    }

    public function command(string $command, array $args): array
    {
        if ($command === 'exchange-status') {
            return $this->status();
        }
        if ($command === 'exchange-refresh') {
            $id = $args['account'] ?? '';
            if (!isset($this->states[$id])) {
                throw new RuntimeException('Account is not connected.');
            }$this->states[$id]['due'] = 0;
            return ['scheduled' => true];
        }
        $lease = FinancialLease::acquire($this->db);
        try {
            if ($command === 'exchange-adjust') {
                $id = $args['account'] ?? '';
                $currency = $args['currency'] ?? '';
                $state = $this->states[$id] ?? null;
                if ($state === null || !isset($state['discrepancies'][$currency]) || $state['at_ms'] === null || (int)floor(microtime(true) * 1000) - $state['at_ms'] > $this->settings['sync_interval_ms'] + $this->settings['timeout_ms']) {
                    throw new RuntimeException('A recent observed discrepancy is required.');
                }
                $token = $this->adjustmentToken($id, $state);
                if (!hash_equals($token, $args['approve'] ?? '')) {
                    throw new RuntimeException('Approve the exact discrepancy token from exchange-status.');
                }
                $classification=$args['classification']??'manual';
                if(!in_array($classification,['manual','rounding'],true)){throw new RuntimeException('Adjustment classification must be manual or rounding.');}
                $rounding=$classification==='rounding'?['reference'=>$args['evidence']??'',
                    'residual'=>$state['discrepancies'][$currency],'approved_by'=>'operator','automatic'=>false]:null;
                $result = $this->reconciler->adjustment($id, $currency, $state['discrepancies'][$currency]['actual'], $args['price'] ?? null, $args['reason'] ?? '', $token,$rounding);
                $this->states[$id]['due'] = 0;
                $this->states[$id]['rest_ok'] = false;
                return $result;
            }
            if ($command === 'deposit-basis') {
                return $this->reconciler->basis($args['operation'] ?? '', $args['price'] ?? '', $args['reason'] ?? '');
            }
            if ($command === 'ndax-transfer-ack') {
                return $this->transferReviews->acknowledgeNdax($args['account']??'', $args['approve']??'');
            }
            if ($command === 'transfer-link') {
                if (($args['approve'] ?? '') !== 'yes') {
                    throw new RuntimeException('Explicit transfer confirmation is required.');
                }
                try {
                    return (new Transfers($this->db, $this->settings, $this->dataDir))->link($args['withdrawal'] ?? '', $args['deposit'] ?? '', true);
                } catch (TransferRateRequired $missing) {
                    $receiver=$missing->receiver;
                    if (!isset($this->states[$receiver]) || $this->states[$receiver]['state']==='AUTH_BLOCKED') { throw $missing; }
                    $this->preparation->requestTransferRates($receiver,$args['withdrawal'],$args['deposit']);
                    $this->states[$receiver]['due']=0;
                    throw new RuntimeException('Historical transfer pricing scheduled. Review and confirm the link again after synchronization.',0,$missing);
                }
            }
            if ($command === 'hard-h-propose') {
                return $this->hard?->capture($args['account'] ?? '', true) ?? [];
            }
            if ($command === 'hard-h-promote') {
                return $this->hard?->promote($args['account'] ?? '', $args['approve'] ?? '') ?? [];
            }
            throw new RuntimeException('Unknown exchange command.');
        } finally { $lease->close(); }

    }
    private function adjustmentToken(string $id, array $state): string
    {
        return hash('sha256', Numbers::json([$id,$this->db->revision($id),$state['at_ms'],$state['discrepancies']]));
    }
    private function emit(string $level, string $event, array $context, string $message): void
    {
        if ($this->sink !== null) {
            $accountId = $context['account_id'] ?? null;
            if (is_string($accountId) && isset($this->accountExchanges[$accountId])) {
                $context['exchange'] ??= $this->accountExchanges[$accountId];
            }
            ($this->sink)($level, $event, $context, $message);
        }
    }
    public function close(): void
    {
        if ($this->closed) {
            return;
        }$this->closed = true;
        try {
            foreach (array_keys($this->audits) as $id) { $this->releaseAudit($id); }
            $this->preparation->close();
            $this->mappings?->close();
            foreach ($this->clients as $id => $client) {
                $this->generation[$id]++;
                $client->close();
            }
            foreach (array_merge($this->tasks,$this->polls) as $task) {
                if (is_object($task) && method_exists($task, 'cancel')) { $task->cancel(); }
            }
        } finally {
            foreach ($this->financialLeases as $lease) { $lease->close(); }
            $this->financialLeases = [];
            $this->tasks = $this->watchers = $this->syncs = [];
        }
    }
}
