<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\ConsoleEvents;
use Trademinator\Client\M1\EventRecord;

final class Live
{
    public static function run(Store $store,string $run,Server $server,int $seconds,ConsoleEvents|callable $console,?callable $feedFactory=null,?callable $keepRunning=null): array
    {
        $initial=$store->run($run);$c=$initial['config'];PaperConfig::live($c);
        $lock=$store->acquireLiveLock($run);$execution=null;$source=null;
        $end=$seconds===0?INF:microtime(true)+$seconds;$next=[];$feedNext=[];$failures=[];$fxNext=[];$cursors=[];$seen=[];
        $gapped=$initial['state']['paused']??[];$gapSince=[];$expectedLoopAt=null;
        // A resumed worker can measure recovery from its persisted gap as well.
        foreach($initial['state']['gaps']??[] as $gap) {
            $symbol=$gap['symbol']??null;$at=$gap['to_ms']??null;
            if(is_string($symbol) && ($gapped[$symbol]??false) && is_int($at)) { $gapSince[$symbol]=$at; }
        }
        $feedFactory??=static fn(string $exchange):object=>new LiveFeed($exchange);
        $emit=static function(string $level,string $name,array $data)use($console,$run):void {
            $record=EventRecord::create($level,$name,$data,$run);
            if($console instanceof ConsoleEvents) { $console->write($record); } else { $console($record); }
        };
        $apply=static function(array $event)use($store,$run,$keepRunning):array {
            if($keepRunning!==null && !$keepRunning()) { throw new RuntimeException('Paper session stopped.'); }
            $event['id']??='live-'.bin2hex(random_bytes(12));return $store->apply($run,$event);
        };
        $applyBatch=static function(array $events)use($store,$run,$keepRunning):array {
            if(!$events) { return []; }
            if($keepRunning!==null && !$keepRunning()) { throw new RuntimeException('Paper session stopped.'); }
            foreach($events as &$event) { $event['id']??='live-'.bin2hex(random_bytes(12)); }unset($event);
            return $store->applyBatch($run,$events);
        };
        try {
            $c = $store->resolve($run, static function (array $settings) use ($server, $keepRunning): array {
                $resolved = IntelligenceSetup::resolve($settings, $server);
                if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Paper session stopped during intelligence discovery.'); }
                return $resolved;
            });
            $execution=$feedFactory($c['execution_exchange']);$source=$c['source_exchange']===$c['execution_exchange']?$execution:$feedFactory($c['source_exchange']);
            foreach($c['markets'] as $s=>$m) {
                $execution->market($s);$source->market($s);
                if($gapped[$s]??false) { $emit('warning','paper_paused',['symbol'=>$s,'message'=>'Saved run remains paused until fresh inference succeeds.']); }
            }
            while(microtime(true)<$end && ($keepRunning===null || $keepRunning())) {
                $loopAt=microtime(true);
                if($expectedLoopAt!==null) { Timing::record('worker.scheduler_lag_ms',max(0.0,($loopAt-$expectedLoopAt)*1000)); }
                $selection = getenv('TRADEMINATOR_M4_BITSO_PRIORITY') === '1'
                    && $c['source_exchange'] === 'bitso'
                    ? BitsoPollPlan::select($c, $store->run($run)['state'], $next, (int) floor($loopAt * 1000))
                    : array_keys($c['markets']);
                foreach($selection as $symbol) {
                    $m=$c['markets'][$symbol];
                    $cycleAt=Timing::start();
                    $stage='feed';$operation='source_book';$bookTimestampDiagnostic=[];
                    try {
                        if($keepRunning!==null && !$keepRunning()) { break 2; }
                        $started=(int)floor(microtime(true)*1000);
                        if($started<($feedNext[$symbol]??0)) { continue; }
                        if($started>=($next[$symbol]??0)) {
                            $apply(['type'=>'evaluate','time_ms'=>$started,'symbol'=>$symbol,'action'=>'hold','expires_at_ms'=>$started+$m['evaluation_ms'],'intelligence'=>['reason'=>'evaluation_cancel_before_refresh']]);
                        }
                        $quote=explode('/',$symbol)[1];
                        if($quote!==$c['reporting_currency'] && $started>=($fxNext[$quote]??0)) {
                            $operation='fx_conversion';
                            $fx=$execution->conversion($quote,$c['reporting_currency'])??$source->conversion($quote,$c['reporting_currency']);
                            if($fx!==null) { $apply(['type'=>'fx','time_ms'=>(int)floor(microtime(true)*1000),'currency'=>$quote,...$fx]); }
                            $fxNext[$quote]=$started+60000;
                        }
                        $operation='source_book';
                        $bookAt=Timing::start();
                        try { $book=$source->book($symbol); }
                        finally { Timing::record('market.'.$symbol.'.book_fetch_ms',Timing::elapsed($bookAt)); }
                        $now=(int)floor(microtime(true)*1000);
                        $last=$store->run($run)['state'];
                        if(!($gapped[$symbol]??false) && isset($last['books'][$symbol]) && $now-$last['books'][$symbol]['time_ms']>$c['stale_ms']) {
                            $apply(['type'=>'gap','time_ms'=>$now,'symbol'=>$symbol,'from_ms'=>$last['books'][$symbol]['time_ms'],'reason'=>'restart_live_history_not_proven_complete']);
                            $gapped[$symbol]=true;$gapSince[$symbol]=$now;$next[$symbol]=$now;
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
                        try {
                            $result=$apply(['type'=>'book','time_ms'=>$now,...$timestampFields,'symbol'=>$symbol,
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
                            $tradeBatch[]=['id'=>'live-'.bin2hex(random_bytes(12)),'type'=>'trade','time_ms'=>(int)floor(microtime(true)*1000),
                                'source_time_ms'=>$trade['timestamp'],'symbol'=>$symbol,
                                'price'=>LiveFeed::decimal($trade['price']??null,'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=trade field=price transport=rest index='.$tradeIndex),
                                'quantity'=>LiveFeed::decimal($trade['amount']??null,'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=trade field=amount transport=rest index='.$tradeIndex),
                                'side'=>$trade['side'],'source_id'=>$id];
                            $tradeIds[$id]=true;$tradeCursor=$trade['timestamp'];
                            if(count($tradeBatch)===Store::MAX_BATCH_EVENTS) { $flushTrades(); }
                        }
                        $flushTrades();
                        if(count($seen[$symbol]??[])>5000) { $seen[$symbol]=array_slice($seen[$symbol],-2500,null,true); }
                        if($now>=($next[$symbol]??0)) {
                            $stage='inference';$operation='source_candles';
                            $spec=$m['intelligence']??throw new RuntimeException('Market needs intelligence subscription, period, family, model_id and source.');
                            $candlesAt=Timing::start();
                            try { $rows=$source->candles($symbol,$spec['period'],(int)($spec['warmup']??500)); }
                            finally { Timing::record('market.'.$symbol.'.candles_fetch_ms',Timing::elapsed($candlesAt)); }
                            $closed=[];$batch=[];
                            $lastCandle=$store->run($run)['state']['candles'][$symbol]??[];$lastTime=$lastCandle?end($lastCandle)[0]:-1;
                            foreach($rows as $rowIndex=>$row) {
                                if($row[0]+$m['period_ms']>$now) { continue; }
                                $values=[];
                                foreach([1=>'open',2=>'high',3=>'low',4=>'close',5=>'volume'] as $offset=>$field) {
                                    $values[]=LiveFeed::decimal($row[$offset]??null,
                                        'exchange='.$c['source_exchange'].' symbol='.$symbol.' source=candle field='.$field.' transport=rest index='.$rowIndex);
                                }
                                $row=[(int)$row[0],...$values];$closed[]=$row;
                                if($row[0]>$lastTime) {
                                    $batch[]=['id'=>'live-'.bin2hex(random_bytes(12)),'type'=>'candle','time_ms'=>(int)floor(microtime(true)*1000),'symbol'=>$symbol,'ohlcv'=>$row];
                                    if(count($batch)===Store::MAX_BATCH_EVENTS) { $applyBatch($batch);$batch=[]; }
                                }
                            }
                            $applyBatch($batch);
                            if(!$closed) { throw new RuntimeException('No completed source candles.'); }
                            $operation='server_inference';
                            $inferenceAt=Timing::start();
                            try {
                                $response=$server->request($spec['subscription'],'replay/infer',['source_exchange'=>$c['source_exchange'],'model_exchange'=>$spec['model_exchange']??$c['execution_exchange'],
                                    'period'=>$spec['period'],'model_id'=>$spec['model_id'],'family'=>$spec['family']??'production','intelligence'=>$spec['source']??'current',
                                    'decision_at_ms'=>end($closed)[0]+$m['period_ms'],'candles'=>$closed],[],true);
                            } finally { Timing::record('market.'.$symbol.'.inference_ms',Timing::elapsed($inferenceAt)); }
                            $action=$response['signal']['action']??null;
                            if(!is_string($action) || !in_array($action,['buy','sell','hold','hodl'],true)) { throw new RuntimeException('Server inference returned an invalid action.'); }
                            $time=(int)floor(microtime(true)*1000);$next[$symbol]=$time+$m['evaluation_ms'];
                            // Receiving a book alone cannot recover an unresolved inference failure.
                            $decision=['type'=>'evaluate','time_ms'=>$time,'symbol'=>$symbol,'action'=>$action,'expires_at_ms'=>$next[$symbol],'intelligence'=>$response];
                            if($gapped[$symbol]??false) {
                                $result=$applyBatch([['type'=>'resume','time_ms'=>$time,'symbol'=>$symbol],$decision]);$gapped[$symbol]=false;
                                if(isset($gapSince[$symbol])) { Timing::record('market.'.$symbol.'.recovery_ms',max(0,$time-$gapSince[$symbol]));unset($gapSince[$symbol]); }
                            } else { $result=$apply($decision); }
                            $failures[$symbol]=0;$feedNext[$symbol]=0;
                            $emit('info','paper_evaluated',['symbol'=>$symbol,'signal'=>$action,...$result]);
                        }
                        // Leave the worker's last status paused while fresh books continue to be captured.
                        if(!($gapped[$symbol]??false)) { $emit('info','paper_market_event',['symbol'=>$symbol,'transport'=>$book['transport'],...$result]); }
                    } catch(RequestDeferred $deferred) {
                        if($keepRunning!==null && !$keepRunning()) { break 2; }
                        $next[$symbol]=(int)floor(microtime(true)*1000)+max(1,$deferred->retryAfterMs);
                        if(!($gapped[$symbol]??false)) { $emit('info','paper_inference_waiting',['symbol'=>$symbol,'retry_after_ms'=>$deferred->retryAfterMs]); }
                    } catch(\Throwable $error) {
                        if($keepRunning!==null && !$keepRunning()) { break 2; }
                        $now=(int)floor(microtime(true)*1000);
                        $failures[$symbol]=min(5,($failures[$symbol]??0)+1);
                        $retryMs=min(60000,5000*(2**($failures[$symbol]-1)));
                        if($error instanceof ServerRequestFailed) { $retryMs=max($retryMs,$error->retryAfterMs); }
                        $next[$symbol]=$now+$retryMs;
                        if($stage==='feed') { $feedNext[$symbol]=$next[$symbol]; }
                        if(!($gapped[$symbol]??false)) { $apply(['type'=>'gap','time_ms'=>$now,'symbol'=>$symbol,'from_ms'=>$store->run($run)['state']['books'][$symbol]['time_ms']??$now,'reason'=>'live_data_or_inference_unavailable']);$gapped[$symbol]=true;$gapSince[$symbol]=$now; }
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
                $expectedLoopAt=microtime(true)+0.5;
                usleep(500000);
            }
        } finally {
            Timing::flush($emit,true);
            $execution?->close();if($source!==$execution) { $source?->close(); }flock($lock,LOCK_UN);fclose($lock);
        }
        return Report::build($store->run($run));
    }
}
