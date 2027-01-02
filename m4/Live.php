<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\ConsoleEvents;
use Trademinator\Client\M1\EventRecord;

final class Live
{
    public static function run(Store $store,string $run,Server $server,int $seconds,ConsoleEvents|callable $console,?callable $feedFactory=null,?callable $keepRunning=null,
        ?callable $requests=null, ?callable $clock=null, ?callable $sleep=null): array
    {
        // Offline fixtures can run hours of checkpoints without sleeping or making network calls.
        $clock ??= static fn(): float => microtime(true);
        $sleep ??= static fn(int $us) => usleep($us);
        $checks = [];
        $initial=$store->activeRun($run);$c=$initial['config'];PaperConfig::live($c);
        $lock=$store->acquireLiveLock($run);$execution=null;$source=null;
        $end=$seconds===0?INF:$clock()+$seconds;$next=[];$feedNext=[];$failures=[];$fxNext=[];$cursors=[];$seen=[];
        $gapped=$initial['state']['paused']??[];$gapSince=[];$expectedLoopAt=null;$refreshModels=[];
        // A resumed worker can measure recovery from its persisted gap as well.
        foreach($initial['state']['gaps']??[] as $gap) {
            $symbol=$gap['symbol']??null;$at=$gap['to_ms']??null;
            if(is_string($symbol) && ($gapped[$symbol]??false) && is_int($at)) { $gapSince[$symbol]=$at; }
        }
        $information=\Trademinator\Client\M5\ExchangeInformation::fromServer($server);
        $feedFactory??=static fn(string $exchange):object=>new LiveFeed($exchange, $information, $server);
        $emit=static function(string $level,string $name,array $data)use($console,$run):void {
            $record=EventRecord::create($level,$name,$data,$run);
            if($console instanceof ConsoleEvents) { $console->write($record); } else { $console($record); }
        };
        $apply=static function(array $event)use($store,$run,$keepRunning):array {
            if($keepRunning!==null && !$keepRunning()) { throw new RuntimeException('Paper session stopped.'); }
            $event['engine']=TwoOrderEngine::VERSION;
            $event['id']??='live-'.bin2hex(random_bytes(12));return $store->apply($run,$event);
        };
        $applyBatch=static function(array $events)use($store,$run,$keepRunning):array {
            if(!$events) { return []; }
            if($keepRunning!==null && !$keepRunning()) { throw new RuntimeException('Paper session stopped.'); }
            foreach($events as &$event) { $event['engine']=TwoOrderEngine::VERSION; $event['id']??='live-'.bin2hex(random_bytes(12)); }unset($event);
            return $store->applyBatch($run,$events);
        };
        try {
            $c = $store->resolve($run, static function (array $settings) use ($server, $keepRunning): array {
                $resolved = IntelligenceSetup::resolve($settings, $server);
                if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Paper session stopped during intelligence discovery.'); }
                return $resolved;
            });
            $execution=$feedFactory($c['execution_exchange']);$source=$c['source_exchange']===$c['execution_exchange']?$execution:$feedFactory($c['source_exchange']);
            $missingRules=null;
            foreach($c['markets'] as $s=>$m) {
                $checks[$s] = new PaperChecks($s, $m['period_ms'], (int)floor($clock()*1000));
                $execution->market($s);$source->market($s);
                if($execution instanceof LiveFeed){
                    // Collect missing rules for every pair in a resumed run before blocking it.
                    try { $execution->assertPaperRules($s,$m); }
                    catch (\Trademinator\Client\M5\MarketRulesUnavailable $error) { $missingRules??=$error; }
                }
                if($gapped[$s]??false) { $emit('warning','paper_paused',['symbol'=>$s,'message'=>'Saved run remains paused until fresh inference succeeds.']); }
            }
            if ($missingRules!==null) { throw $missingRules; }
            $manual=[];$lastEvaluation=[];
            $news=$server->newsQueue();
            $milliseconds=static fn():int=>(int)floor($clock()*1000);
            while($clock()<$end && ($keepRunning===null || $keepRunning())) {
                $loopAt=$clock();
                if($expectedLoopAt!==null) { Timing::record('worker.scheduler_lag_ms',max(0.0,($loopAt-$expectedLoopAt)*1000)); }
                foreach ($requests === null ? [] : $requests($next,$checks,$execution) as $reason) {
                    if ($reason==='wallet_wait') { $sleep(100000);continue 2; }
                    if ($reason==='wallet_reset') {
                        $next=$feedNext=$failures=$fxNext=$cursors=$seen=$gapped=$gapSince=$refreshModels=$manual=$lastEvaluation=[];
                        foreach ($c['markets'] as $s=>$m) { $checks[$s]=new PaperChecks($s,$m['period_ms'],(int)floor($clock()*1000)); }
                        continue 2;
                    }
                    if (str_starts_with($reason,'evaluate:')) {
                        $s=substr($reason,9);
                        $requested=(int)floor($loopAt*1000);
                        if (isset($checks[$s]) && $requested-($lastEvaluation[$s]??-10000)>5000) {
                            $manual[$s]=$requested;
                            $next[$s]=$requested;
                        }
                        continue;
                    }
                    foreach ($checks as $check) { $check->schedule->request($reason); }
                }
                $selection = $urgent = $timers = [];
                $loopMs = (int)floor($loopAt * 1000);
                foreach ($checks as $s => $check) {
                    if ($loopMs < ($feedNext[$s] ?? 0)) { continue; }
                    $due = $check->schedule->due($loopMs);
                    $spec=$c['markets'][$s]['intelligence']??[];
                    if ($news && isset($next[$s],$spec['subscription'],$spec['period']) && !isset($refreshModels[$s])
                        && !($gapped[$s]??false) && $c['source_exchange']===$c['execution_exchange']
                        && ($spec['model_exchange']??$c['source_exchange'])===$c['source_exchange']
                        && ($spec['source']??'current')==='current' && ($spec['family']??'production')==='production') {
                        $timers[$s]=$news->due('paper',$spec['subscription'],$c['source_exchange'],$s,$spec['period'],$next[$s],$loopMs);
                    }
                    if (!$due && !isset($timers[$s]) && $loopMs < ($next[$s] ?? 0)) { continue; }
                    $selection[] = $s;
                    if (isset($next[$s]) && ($loopMs >= $next[$s]
                        || array_intersect($due, ['pre_evaluation','post_evaluation','before_fill','after_fill','partial']))) {
                        $urgent[] = $s;
                    }
                }
                if ($selection && getenv('TRADEMINATOR_M4_BITSO_PRIORITY') === '1' && $c['source_exchange'] === 'bitso') {
                    // A priority hint can order due requests, never add polling or suppress a deadline.
                    $priority = BitsoPollPlan::select($c, $store->activeRun($run)['state'], $next, $loopMs);
                    $selection = array_values(array_unique([...array_intersect($priority, $selection), ...$selection]));
                }
                // Reconsider deadlines after each blocking request, especially during multi-market startup.
                $more = count($selection) > 1;
                if ($selection) {
                    $symbol = $urgent[0] ?? $selection[0];
                    $m=$c['markets'][$symbol];
                    $check=$checks[$symbol];
                    $cycleAt=Timing::start();
                    $stage='feed';$operation='source_book';$bookTimestampDiagnostic=[];
                    $started=(int)floor($clock()*1000);
                    $regular=$started>=($next[$symbol]??0);
                    $timer=$timers[$symbol]??null;
                    $evaluate=$regular || $timer!==null;
                    $reasons = $check->schedule->due($started);
                    // A failed or missed pre-check needs a fresh book. Successful pre-checks are reused.
                    if ($evaluate && ($check->preCheckedAt === null || $started - $check->preCheckedAt > 5000
                        || $started - ($check->observedAt ?? 0) > $c['stale_ms'])) {
                        if (!in_array('pre_evaluation', $reasons, true)) { $reasons[] = 'pre_evaluation'; }
                    }
                    try {
                        if($keepRunning!==null && !$keepRunning()) { break; }
                        if ($reasons) {
                            $quote=explode('/',$symbol)[1];
                            if($quote!==$c['reporting_currency'] && $started>=($fxNext[$quote]??0)) {
                                $operation='fx_conversion';
                                $fx=$execution->conversion($quote,$c['reporting_currency'])??$source->conversion($quote,$c['reporting_currency']);
                                if($fx!==null) { $apply(['type'=>'fx','time_ms'=>(int)floor($clock()*1000),'currency'=>$quote,...$fx]); }
                                $fxNext[$quote]=$started+60000;
                            }
                            $operation='source_book';
                            $bookAt=Timing::start();
                            try { $book=$source instanceof LiveFeed ? $source->book($symbol, $c['stale_ms']) : $source->book($symbol); }
                            finally { Timing::record('market.'.$symbol.'.book_fetch_ms',Timing::elapsed($bookAt)); }
                            $now=(int)floor($clock()*1000);
                            $last=$store->activeRun($run)['state'];
                            $sparse = isset($last['books'][$symbol]) && $now - $last['books'][$symbol]['time_ms'] > $c['stale_ms'];
                            // A known wait in this worker is distinct from a restart with unknown history.
                            if (!($gapped[$symbol]??false) && $sparse && $check->observedAt === null) {
                                $apply(['type'=>'gap','time_ms'=>$now,'symbol'=>$symbol,'from_ms'=>$last['books'][$symbol]['time_ms'],'reason'=>'restart_live_history_not_proven_complete']);
                                $gapped[$symbol]=true;$gapSince[$symbol]=$now;
                                $emit('warning','paper_paused',['symbol'=>$symbol,'message'=>'Book history is not proven complete; awaiting fresh inference.']);
                            }
                            $levels=static function(array $rows,string $side)use($c,$symbol,$book):array {
                                $result=[];
                                foreach($rows as $index=>$row) {
                                    $base='exchange='.$c['source_exchange'].' symbol='.$symbol.' source=book field='.$side.'['.$index.']';
                                    $transport=' transport='.($book['transport']??'unknown');
                                    $result[]=[
                                        LiveFeed::decimal(is_array($row)?($row[0]??null):null,$base.'.price'.$transport),
                                        LiveFeed::decimal(is_array($row)?($row[1]??null):null,$base.'.amount'.$transport),
                                    ];
                                }
                                return $result;
                            };
                            $observedAt=$book['timestamp']??$now;
                            $timestampFields=BookTimestamp::normalize($c['source_exchange'],$book,$now);
                            $observed = $timestampFields['observed_at_ms'];
                            if (is_int($observed) && $observed >= 0 && $now - $observed > $c['stale_ms']) {
                                throw new RuntimeException('Stale public book at market check.');
                            }
                            try {
                                $result=$apply(['type'=>'book','time_ms'=>$now,...$timestampFields,'symbol'=>$symbol,
                                    'checkpoint_sample'=>$sparse && $check->observedAt !== null,
                                    'bids'=>$levels(array_slice($book['bids'],0,50),'bids'),'asks'=>$levels(array_slice($book['asks'],0,50),'asks'),'transport'=>$book['transport']]);
                            } catch(RuntimeException $error) {
                                if($error->getMessage()==='Invalid book observation time.') {
                                    // Keep the Engine's fail-closed validation. Only enrich the existing pause event.
                                    $bookTimestampDiagnostic=[
                                        'source_timestamp_ms'=>is_scalar($observedAt)?$observedAt:null,
                                        'source_timestamp_type'=>get_debug_type($observedAt),
                                        'local_event_time_ms'=>$now,
                                        'source_minus_local_ms'=>is_int($observedAt)?$observedAt-$now:null,
                                        'transport'=>$book['transport']??'unknown',
                                    ];
                                }
                                throw $error;
                            }
                            if(isset($timestampFields['timestamp_adjustment_ms'])) {
                                // The unmodified source time is also retained in the durable book event.
                                $emit('warning','paper_book_timestamp_adjusted',[
                                    'symbol'=>$symbol,
                                    'source_timestamp_ms'=>$observedAt,
                                    'source_timestamp_type'=>get_debug_type($observedAt),
                                    'local_event_time_ms'=>$now,
                                    'accepted_observed_at_ms'=>$timestampFields['observed_at_ms'],
                                    'source_minus_local_ms'=>$timestampFields['timestamp_adjustment_ms'],
                                    'transport'=>$book['transport']??'unknown',
                                ]);
                            }
                            // Keep the first capture boundary if persistence fails before any trade commits.
                            $cursors[$symbol]??=$now;
                            $operation='source_trades';
                            $tradesAt=Timing::start();
                            try { $trades=$source->trades($symbol,$cursors[$symbol]); }
                            finally { Timing::record('market.'.$symbol.'.trades_fetch_ms',Timing::elapsed($tradesAt)); }
                            usort($trades,static fn($a,$b)=>($a['timestamp']??0)<=>($b['timestamp']??0));
                            $tradeBatch=[];$tradeIds=[];$tradeCursor=$cursors[$symbol];
                            $flushTrades=static function()use(&$tradeBatch,&$tradeIds,&$tradeCursor,&$seen,&$cursors,&$result,$symbol,$applyBatch):void {
                                if(!$tradeBatch) { return; }
                                $result=$applyBatch($tradeBatch);
                                // Failed persistence must not advance the fetch cursor or suppress unseen trades.
                                foreach($tradeIds as $id=>$_) { $seen[$symbol][$id]=true; }
                                $cursors[$symbol]=$tradeCursor;$tradeBatch=[];$tradeIds=[];
                            };
                            foreach($trades as $tradeIndex=>$trade) {
                                if(!is_int($trade['timestamp']??null) || $trade['timestamp']<$tradeCursor || !in_array($trade['side']??null,['buy','sell'],true)) { continue; }
                                $id=(string)($trade['id']??hash('sha256',json_encode($trade)));
                                if(isset($seen[$symbol][$id]) || isset($tradeIds[$id])) { continue; }
                                // Capture stable IDs and timestamps before waiting for the shared writer gate.
                                $tradeBatch[]=['id'=>'live-'.bin2hex(random_bytes(12)),'type'=>'trade','time_ms'=>(int)floor($clock()*1000),
                                    'source_time_ms'=>$trade['timestamp'],'symbol'=>$symbol,
                                    'price'=>LiveFeed::decimal($trade['price']??null,'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=trade field=price transport=rest index='.$tradeIndex),
                                    'quantity'=>LiveFeed::decimal($trade['amount']??null,'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=trade field=amount transport=rest index='.$tradeIndex),
                                    'side'=>$trade['side'],'source_id'=>$id];
                                $tradeIds[$id]=true;$tradeCursor=$trade['timestamp'];
                                if(count($tradeBatch)===Store::MAX_BATCH_EVENTS) { $flushTrades(); }
                            }
                            $flushTrades();
                            if(count($seen[$symbol]??[])>5000) { $seen[$symbol]=array_slice($seen[$symbol],-2500,null,true); }
                            $checkedAt=(int)floor($clock()*1000);
                            $check->schedule->consume($started);
                            $check->captured($checkedAt, $observed, $trades, $reasons);
                            $details=$check->update($store->activeRun($run)['state'], $checkedAt);
                            $feedNext[$symbol]=0;
                            if (!($gapped[$symbol]??false)) {
                                $failures[$symbol]=0;
                                $emit('info','paper_market_event',['symbol'=>$symbol,'transport'=>$book['transport'],
                                    'reasons'=>$reasons,...$details,...$result]);
                            }
                        }
                        if ($evaluate) {
                            // Current transport evidence gates new activity; replay never calls the transport.
                            $index=null;
                            if($execution instanceof LiveFeed){$stage='rules';$operation='market_rules';$index=$execution->assertPaperRules($symbol,$m);}
                            if (isset($refreshModels[$symbol])) {
                                $stage='inference';$operation='server_model_refresh';
                                $replacement=IntelligenceSetup::refresh($c,$symbol,$server);
                                if ($keepRunning!==null && !$keepRunning()) { break; }
                                $previous=$m['intelligence']['model_id'];
                                $c=$store->replaceResolvedModel($run,$symbol,$previous,$replacement);
                                $m=$c['markets'][$symbol];unset($refreshModels[$symbol]);
                                $emit('info','paper_model_refreshed',['symbol'=>$symbol,'previous_model_id'=>$previous,'model_id'=>$replacement]);
                                // Discovery may consume time or a shared request slot. Re-enter the normal
                                // evaluation path with a fresh book and fresh market-rule checks.
                                $next[$symbol]=(int)floor($clock()*1000)+1000;
                                $check->schedule->plan($next[$symbol]);
                                continue;
                            }
                            $now=(int)floor($clock()*1000);
                            $stage='inference';$operation='source_candles';
                            $spec=$m['intelligence']??throw new RuntimeException('Market needs intelligence subscription, period, family, model_id and source.');
                            $candlesAt=Timing::start();
                            try { $rows=$source->candles($symbol,$spec['period'],(int)($spec['warmup']??500)); }
                            finally { Timing::record('market.'.$symbol.'.candles_fetch_ms',Timing::elapsed($candlesAt)); }
                            $observed=$milliseconds();
                            $closed=[];$batch=[];
                            $lastCandle=$store->activeRun($run)['state']['candles'][$symbol]??[];$lastTime=$lastCandle?end($lastCandle)[0]:-1;
                            foreach($rows as $rowIndex=>$row) {
                                if($row[0]+$m['period_ms']>$now) { continue; }
                                $values=[];
                                foreach([1=>'open',2=>'high',3=>'low',4=>'close',5=>'volume'] as $offset=>$field) {
                                    $values[]=LiveFeed::decimal($row[$offset]??null,
                                        'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=candle field='.$field.' transport=rest index='.$rowIndex);
                                }
                                $row=[(int)$row[0],...$values];$closed[]=$row;
                                if($row[0]>$lastTime) {
                                    $batch[]=['id'=>'live-'.bin2hex(random_bytes(12)),'type'=>'candle','time_ms'=>(int)floor($clock()*1000),'symbol'=>$symbol,'ohlcv'=>$row];
                                    if(count($batch)===Store::MAX_BATCH_EVENTS) { $applyBatch($batch);$batch=[]; }
                                }
                            }
                            $applyBatch($batch);
                            if(!$closed) { throw new RuntimeException('No completed source candles.'); }
                            // On startup there is no previous scheduling tick. Give that check at least one second.
                            $lead = $check->preCheckedAt + 1000 - (int)floor($clock()*1000);
                            if ($lead > 0) { $sleep(min(1000, $lead)*1000); }
                            if ($keepRunning !== null && !$keepRunning()) { break; }
                            $operation='server_inference';
                            $inferenceAt=Timing::start();
                            try {
                                $response=null;
                                if ($timer && !($gapped[$symbol]??false)) {
                                    $claim=$news->claim($timer,$milliseconds(),$regular);
                                    if ($claim) {
                                        try {
                                            $response=NewsCheck::request($server,$news,$claim,'paper',$spec['subscription'],
                                                $c['source_exchange'],$symbol,$spec['period'],$rows,$observed,$milliseconds,
                                                $regular?$timer['expires_at_ms']:$next[$symbol],$spec['model_id']);
                                            unset($response['evidence']);
                                        } catch (\Throwable) {
                                            $emit('warning','news_check_unavailable',['symbol'=>$symbol]);
                                        }
                                    }
                                }
                                if (!$response && !$regular) { continue; }
                                $response??=$server->request($spec['subscription'],'replay/infer',['source_exchange'=>$c['source_exchange'],'model_exchange'=>$spec['model_exchange']??$c['execution_exchange'],
                                    'period'=>$spec['period'],'model_id'=>$spec['model_id'],'family'=>$spec['family']??'production','intelligence'=>$spec['source']??'current',
                                    'decision_at_ms'=>end($closed)[0]+$m['period_ms'],'candles'=>$closed],[],true);
                            } finally { Timing::record('market.'.$symbol.'.inference_ms',Timing::elapsed($inferenceAt)); }
                            $action=$response['signal']['action']??null;
                            if(!is_string($action) || !in_array($action,['buy','sell','hold','hodl'],true)) { throw new RuntimeException('Server inference returned an invalid action.'); }
                            $time=(int)floor($clock()*1000);
                            $response['trigger']??=isset($manual[$symbol])?'manual':'scheduled';
                            if ($regular) { $next[$symbol]=\Trademinator\Client\M5\TwoOrder::nextMain($time,$m['evaluation_ms']); }
                            if (isset($manual[$symbol]) && $next[$symbol]-$manual[$symbol]<=5000) {
                                $next[$symbol]+=$m['evaluation_ms'];
                            }
                            $lastEvaluation[$symbol]=$time;
                            unset($manual[$symbol]);
                            // Receiving a book alone cannot recover an unresolved inference failure.
                            $decision=['lifecycle'=>'m6.1c','type'=>'evaluate','time_ms'=>$time,'symbol'=>$symbol,'action'=>$action,'next_evaluation_ms'=>$next[$symbol],
                                'expires_at_ms'=>$response['signal']['expires_at_ms']??$next[$symbol],'intelligence'=>$response];
                            if($index!==null){$decision['quote_index']=$index;}
                            if (($response['signal']['backup_context']['supported']??false)===true && !($gapped[$symbol]??false)) {
                                if ($source instanceof LiveFeed) {
                                    try {
                                        $decision['intelligence']['signal']=$source->backupHistory($response['signal'],$symbol,$m['period_ms'],$time,$next[$symbol]);
                                    } catch (\Throwable) { unset($decision['intelligence']['signal']['backup_context']); }
                                }
                                $decision['intelligence']['signal']=$server->calibration($decision['intelligence']['signal'],
                                    $c['source_exchange'],$symbol,$next[$symbol]-$time);
                                $session=new \Trademinator\Client\M5\BackupSession(
                                    fn($body,$until)=>$server->hypothetical($spec['subscription'],$body,$until),
                                    fn()=>(int)floor($clock()*1000),$server->forecast(...));
                                $preview=new TwoOrderEngine($c,$store->activeRun($run)['state'],$session);
                                $preview->apply($decision);
                                $decision['intelligence']['signal']['backup_answers']=$session->trace['requests']??[];
                                if ((int)floor($clock()*1000)>=$decision['expires_at_ms']) { continue; }
                            }
                            $operation='paper_commit';
                            if($gapped[$symbol]??false) {
                                $result=$applyBatch([['type'=>'resume','time_ms'=>$time,'symbol'=>$symbol],$decision]);$gapped[$symbol]=false;
                                if(isset($gapSince[$symbol])) { Timing::record('market.'.$symbol.'.recovery_ms',max(0,$time-$gapSince[$symbol]));unset($gapSince[$symbol]); }
                            } else { $result=$apply($decision); }
                            $failures[$symbol]=0;$feedNext[$symbol]=0;
                            $completed=(int)floor($clock()*1000);
                            $state=$store->activeRun($run)['state'];
                            $mainDue=$next[$symbol];
                            $next[$symbol]=\Trademinator\Client\M5\TwoOrder::paperReview($state,$symbol,$completed,$mainDue,
                                $decision['intelligence']['signal']['backup_context']??[]);
                            $check->evaluated($completed,$next[$symbol]);
                            $details=$check->update($state, $completed);
                            $details['order_detail']=\Trademinator\Client\M6\MarketDetail::paper($state,$symbol,$next[$symbol]);
                            $details['main_due_ms']=$mainDue;
                            $details['trigger']=$response['trigger'];
                            $latest=end($state['decisions']);
                            if ($latest && $latest['symbol']===$symbol && $latest['time_ms']===$time) {
                                $details['decision_reason']=$latest['reason'];
                                $details['backup_reason']=$latest['backup']['reason']??null;
                                $details['forecast']=$latest['backup']['forecast']??null;
                                $details['algorithm']=$response['signal']['model_id']??$spec['model_id'];
                            }
                            $details['exchange']=$c['execution_exchange'];
                            $details['simulation']=$initial['simulation_uuid']??$run;
                            $details['paper_run']=$run;
                            $emit('info','paper_evaluated',['symbol'=>$symbol,'signal'=>$action,...$details,...$result]);
                        }
                    } catch(RequestDeferred $deferred) {
                        if($keepRunning!==null && !$keepRunning()) { break; }
                        $next[$symbol]=(int)floor($clock()*1000)+max(1,$deferred->retryAfterMs);
                        $check->schedule->plan($next[$symbol]);
                        if(!($gapped[$symbol]??false)) { $emit('info','paper_inference_waiting',['symbol'=>$symbol,'retry_after_ms'=>$deferred->retryAfterMs]); }
                    } catch(\Throwable $error) {
                        if($keepRunning!==null && !$keepRunning()) { break; }
                        $now=(int)floor($clock()*1000);
                        $failures[$symbol]=min(5,($failures[$symbol]??0)+1);
                        $retryMs=min(60000,5000*(2**($failures[$symbol]-1)));
                        if($error instanceof ServerRequestFailed) { $retryMs=max($retryMs,$error->retryAfterMs); }
                        if ($stage==='feed') { $feedNext[$symbol]=$now+$retryMs; }
                        if ($evaluate && $regular) {
                            $next[$symbol]=$now+$retryMs;
                            $check->schedule->plan($next[$symbol]);
                        }
                        if (in_array($operation,['server_inference','server_model_refresh'],true)) {
                            if ($operation==='server_inference' && $error instanceof ServerRequestFailed && $error->modelUnavailable()
                                && IntelligenceSetup::followsCurrent($initial['config'],$run,$symbol)) {
                                $refreshModels[$symbol]=true;
                            }
                            $details=FailureDiagnostics::describe($error,$c['source_exchange'],$operation,'https');
                            // Unexpected decoding/runtime errors may include untrusted response text.
                            if (!$error instanceof ServerRequestFailed && !$error instanceof CurrentModelUnavailable) {
                                $details['message']='Server inference response could not be used.';
                            }
                            $emit('warning','paper_intelligence_unavailable',['symbol'=>$symbol,'retry_after_ms'=>$retryMs,
                                'model_id'=>$m['intelligence']['model_id']??null,...$details]);
                            continue;
                        }
                        if(!($gapped[$symbol]??false)) { $apply(['type'=>'gap','time_ms'=>$now,'symbol'=>$symbol,'from_ms'=>$store->activeRun($run)['state']['books'][$symbol]['time_ms']??$now,'reason'=>'live_data_or_inference_unavailable']);$gapped[$symbol]=true;$gapSince[$symbol]=$now; }
                        $isPublicFeed=in_array($operation,['source_book','source_trades','source_candles'],true);
                        $feedDetails=$isPublicFeed && $source instanceof LiveFeed ? $source->failureContext() : [];
                        $transport=$feedDetails['transport']??match($operation) {
                            'source_trades','source_candles','fx_conversion'=>'rest',
                            'server_inference'=>'https',
                            default=>'unknown',
                        };
                        $diagnostics=FailureDiagnostics::describe($error,$c['source_exchange'],$operation,$transport);
                        $emit('warning','paper_paused',['symbol'=>$symbol,'stage'=>$stage,...$diagnostics,
                            'retry_after_ms'=>$retryMs,...$bookTimestampDiagnostic,
                            ...array_diff_key($feedDetails,['transport'=>true])]);
                    } finally {
                        Timing::record('market.'.$symbol.'.cycle_ms',Timing::elapsed($cycleAt));
                    }
                }
                Timing::flush($emit);
                $expectedLoopAt=$clock()+($more ? 0 : 0.5);
                if (!$more) { $sleep(500000); }
            }
        } finally {
            Timing::flush($emit,true);
            $execution?->close();if($source!==$execution) { $source?->close(); }flock($lock,LOCK_UN);fclose($lock);
        }
        return Report::build($store->run($run));
    }
}
