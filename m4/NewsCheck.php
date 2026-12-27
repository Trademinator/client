<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Throwable;
use Trademinator\Client\M2\{Intelligence,NewsQueue,Scheduler};

/** The wire request has no action, sizing, ledger data, article sentiment or forecast. */
final class NewsCheck
{
    public static function partial(array $rows,string $period,int $observed):array
    {
        $start=Scheduler::candleBounds($period,$observed)['start'];
        $row=end($rows);
        if ($observed<=$start || !is_array($row) || ($row[0]??null)!==$start) { throw new RuntimeException('Current exchange candle unavailable.'); }
        $out=[$start];
        for ($i=1;$i<=5;$i++) {
            $v=LiveFeed::decimal($row[$i]??null);
            if (!preg_match('/^[0-9]{1,40}(?:\.[0-9]{1,24})?$/D',$v) || ($i<5 && bccomp($v,'0',24)<=0)) {
                throw new RuntimeException('Invalid partial candle.');
            }
            $out[]=$v;
        }
        foreach ([$out[1],$out[4]] as $price) {
            if (bccomp($price,$out[2],24)>0 || bccomp($price,$out[3],24)<0) { throw new RuntimeException('Inconsistent candle range.'); }
        }
        return $out;
    }

    public static function request(Server $server,NewsQueue $queue,array $claim,string $mode,string $sub,
        string $exchange,string $symbol,string $period,array $rows,int $observed,callable $clock,int $deadline,
        ?string $model=null):array
    {
        try {
            $body=['instruction_id'=>$claim['id'],'revision'=>$claim['revision'],'request_id'=>$claim['request_id'],
                'instance_id'=>$queue->instance,'period'=>$period,'mode'=>$mode,'observed_at_ms'=>$observed,
                'partial_candle'=>self::partial($rows,$period,$observed)];
            $valid=static function () use ($queue,$claim,$mode,$sub,$exchange,$symbol,$period,$observed,$clock,$deadline):array {
                $now=$clock();
                $row=$queue->current($claim,$mode,$sub,$exchange,$symbol,$period,$now);
                if ($now>=$deadline || $now<$observed || $observed<$row['execute_at_ms']
                    || $now-$observed>15000 || $now>=Scheduler::candleBounds($period,$observed)['end']) {
                    throw new RuntimeException('Expired news check.');
                }
                return $row;
            };
            for ($i=0;;++$i) {
                $row=$valid();
                try { $answer=$server->request($sub,'signal-check',$body,[],true); break; }
                catch (ServerRequestFailed|RequestDeferred $e) {
                    $delay=max(250,$e->retryAfterMs);
                    if ($i>0 || ($e instanceof ServerRequestFailed && !$e->isTransient()) || $delay>2000
                        || $clock()+$delay>=min($deadline,$row['expires_at_ms'])) { throw $e; }
                    usleep(1000*$delay);
                }
            }
            $valid();
            $result=Intelligence::validate($answer,$sub,$period,$clock(),exchange:$exchange,symbol:$symbol);
            $signal=$result['signal'];
            if (($answer['news_check_id']??null)!==$claim['id'] || !$result['detail']['market']['active']
                || $result['detail']['market']['period']!==$period || !$signal || $signal['period']!==$period
                || !$signal['is_current_model'] || !$signal['is_fresh'] || $signal['expires_at_ms']<=$clock()
                || $signal['decision_at_ms']<$row['execute_at_ms'] || ($model!==null && $signal['model_id']!==$model)) {
                throw new RuntimeException('Incompatible check response.');
            }
            $queue->finish($claim,$result['action'],$clock(),$observed);
            return ['signal'=>$signal,'trigger'=>$claim['trigger'],'news_check_id'=>$claim['id'],'evidence'=>$result];
        } catch (Throwable $e) {
            $queue->finish($claim,'failed',$clock());
            throw $e;
        }
    }
}
