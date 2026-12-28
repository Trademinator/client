<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use PDO;
use Throwable;
use Trademinator\Client\M5\ManagedArchive;
use Trademinator\Client\M4\{Decimal as D,Engine,TwoOrderEngine};

/** Read models only. Never serialize a config, raw signal, account snapshot or exchange response. */
final class Operations
{
    private static function fields(array $data,string $keys):array
    {
        return array_filter(array_intersect_key($data,array_flip(explode(' ',$keys))),is_scalar(...));
    }

    public static function decision(array $signal,array $decision):array
    {
        $backup=$decision['backup']??[];
        $forecast=$backup['forecast']??[];
        $requests=$backup['requests']??[];
        $last=$requests?end($requests):[];
        $ctx=$signal['backup_context']??[];
        if (isset($ctx['local_atr'])) { $forecast['atr']=$ctx['local_atr']; }
        if (($backup['reason']??null)==='accepted' && isset($last['price'])) {
            $forecast['backup_price']=$last['price'];
            $forecast['backup_confidence']=$last['confidence']??null;
        }
        // Display only a recorded projection. Do not request another inference.
        if (isset($ctx['observed'][5],$ctx['elapsed_ms'],$last['projected_at_ms'],$last['price'])) {
            try {
                $forecast['volume_floor']=\Trademinator\Client\M5\BackupPricing::partial(
                    $ctx['observed'],$last['price'],$ctx['elapsed_ms'],$last['projected_at_ms']-$ctx['observed'][0])[5];
            } catch (Throwable) { /* Absent observations remain unavailable. */ }
        }
        return self::fields($signal,'action model_id confidence decision_at_ms expires_at_ms evidence_status reason')
            + ['outcome'=>$decision['reason']??null,'time_ms'=>$decision['time_ms']??null,
                'backup_reason'=>$backup['reason']??null,'attempts'=>count($backup['requests']??[]),
                'forecast'=>self::fields($forecast,'projection method speed_per_second cap horizon confidence atr backup_price backup_confidence volume_floor'),
                'inferences'=>array_map(static fn($r)=>self::fields($r,'price action confidence projected_at_ms comparable'),array_slice($requests,-32)),
                'periods'=>array_keys($forecast['direction']??[])];
    }

    private static function order(array $order,?string $current):array
    {
        $out=self::fields($order,'id role parent side status price quantity filled remaining reserve_currency reserve_unit eta evaluation_at_ms');
        if (isset($order['queue_view'])) { $out['queue']=$order['queue_view']; }
        $out['allocation']=self::fields($order['allocation']??[],'cap ordinary remaining reference');
        if (isset($order['reserve_unit'])) { $out['reserved']=D::mul($order['remaining'],$order['reserve_unit']); }
        if ($current!==null && D::cmp($current,'0')>0) {
            $out['distance']=D::sub($order['price'],$current);
            $out['percent']=D::mul(D::div($out['distance'],$current),'100');
        }
        return $out;
    }

    /** Called by a paper worker on demand. Retain no extra copy of the financial state in the daemon. */
    public static function paper(array $run,string $id,array $next,array $checks=[]):array
    {
        $state=$run['state'];$config=$run['config'];
        $engine=$state['version']===Engine::VERSION?new Engine($config,$state):new TwoOrderEngine($config,$state);
        $wallet=[];
        foreach ($state['balances'] as $currency=>$total) {
            $free=$engine->free($currency);
            $wallet[]=['currency'=>$currency,'total'=>$total,'free'=>$free,'used'=>D::sub($total,$free)];
        }
        $markets=$latest=$orders=$fills=$lots=[];
        foreach ($state['decisions'] as $d) { $latest[$d['symbol']]=$d; }
        foreach ($state['orders'] as $o) { if (Engine::open($o)) { $orders[$o['symbol']][]=$o; } }
        foreach ($state['fills'] as $f) { if ($f['side']==='sell') { $fills[$f['symbol']][]=$f; } }
        foreach ($state['lots'] as $lot) { $lots[$lot['symbol']][]=$lot; }
        foreach ($config['markets'] as $symbol=>$spec) {
            $book=$state['books'][$symbol]??null;
            $current=$book?D::div(D::add($book['asks'][0][0],$book['bids'][0][0]),'2'):null;
            $decision=$latest[$symbol]??[];
            $signal=$decision['intelligence']['signal']??[];
            $row=['symbol'=>$symbol,'subscription'=>$spec['intelligence']['subscription']??null,'period'=>$spec['period']??$spec['intelligence']['period']??null,'period_ms'=>$spec['period_ms'],
                'state'=>($state['paused'][$symbol]??false)?'paused':($book?'running':'waiting'),
                'at'=>$book['time_ms']??null,'current'=>$current,'next'=>$next[$symbol]??null,
                'orders'=>[],'decision'=>self::decision($signal,$decision)];
            foreach ($orders[$symbol]??[] as $order) {
                $order['eta']=isset($checks[$symbol])?$checks[$symbol]->estimate($order['id']):null;
                try { $order['queue_view']=OrderHistory::queue($order,$book??[],$state['candles'][$symbol]??[],true); }
                catch (Throwable) { $order['queue_view']=['type'=>'unavailable']; }
                $row['orders'][]=self::order($order,$current);
            }
            $report=MarketDetail::sales($fills[$symbol]??[],$lots[$symbol]??[],$symbol);
            $report['sales']=array_slice($report['sales'],-5);
            $markets[]=$row+$report;
        }
        return ['mode'=>'paper','source_exchange'=>$config['source_exchange']??$config['execution_exchange'],'id'=>$id,'sequence'=>$state['sequence'],'simulation'=>$run['simulation_uuid'],'exchange'=>$config['execution_exchange'],
            'label'=>$config['label']??null,'wallet'=>$wallet,'markets'=>$markets,'at'=>$state['time_ms'],'sampled'=>(int)floor(microtime(true)*1000)];
    }

    private static function journal(string $dir):?PDO
    {
        $file=$dir.'/live/live-orders.sqlite';
        if (is_link(dirname($file)) || is_link($file) || !is_file($file)) { return null; }
        $reader=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        $reader->exec('PRAGMA busy_timeout=0');
        return $reader;
    }

    public static function snapshot(PDO $db,string $dir,array $ledger,array $paper,?\Trademinator\Client\M5\Runtime $live=null):array
    {
        $server=$ledger['server']??[];
        $execution=$ledger['live_execution']??[];
        $accounts=[];$warnings=[];
        foreach ($db->query('SELECT id,exchange,label FROM exchange_accounts') as $a) {
            $id=$a['id'];$state=$ledger['exchange']['accounts'][$id]??[];
            $wallet=[];
            foreach ($state['balances']??[] as $currency=>$balance) {
                $wallet[]=['currency'=>$currency]+self::fields($balance,'total free used');
            }
            $accounts[$id]=['mode'=>'live','id'=>$id,'exchange'=>$a['exchange'],'label'=>$a['label'],
                'state'=>$state['state']??'offline','at'=>$state['at_ms']??null,'warning'=>$state['warning']??null,
                'snapshot_retries'=>$state['snapshot_retries']??0,
                'transfer_reviews'=>$state['transfer_review']['count']??0,
                'movement_reviews'=>$state['unclassified_review']['count']??0,
                'discrepancies'=>count($state['discrepancies']??[]),
                'reviews'=>($state['transfer_review']['count']??0)+($state['unclassified_review']['count']??0),
                'wallet'=>$wallet,'markets'=>[]];
        }
        $info=array_column($server['markets']??[],null,'id');
        $identity=null;
        try {
            $journal=self::journal($dir);$identity=$journal?ManagedArchive::reader($journal):null;
        } catch (Throwable) { $warnings[]='journal_unavailable'; }
        $open=$db->prepare("SELECT exchange_order_id AS id,lower(side) AS side,status,quantity,filled_quantity AS filled,remaining_quantity AS remaining,price FROM orders WHERE market_id=? AND account_id=? AND status IN ('open','partially_filled')");
        foreach ($db->query('SELECT id,account_id,symbol,state FROM markets') as $m) {
            $id=$m['id'];$account=$m['account_id'];$symbol=$m['symbol'];
            $exchange=$accounts[$account]['exchange'];$item=$info[$id]??[];
            $quote=$ledger['exchange']['accounts'][$account]['quotes'][$symbol]??[];
            $current=isset($quote['last'])?(string)$quote['last']:null;
            $row=['id'=>$id,'symbol'=>$symbol,'state'=>$m['state'],'period'=>$item['period']??null,
                'intelligence_refresh_available'=>$item['intelligence_refresh_available']??false,
                'intelligence_refresh_pending'=>$item['intelligence_refresh_pending']??false,
                'warning'=>$item['warning']??null,'decision'=>self::decision($item['signal']??[],[]),
                'next'=>$item['schedule']['next_check_at_ms']??null,'at'=>$quote['timestamp']??$quote['observed_at_ms']??null,
                'observed_at_ms'=>$quote['observed_at_ms']??null,'subscription'=>$item['subscription_id']??null,
                'current'=>$current,'orders'=>[]]+($live?->monitor($m+['exchange'=>$exchange])??[]);
            $open->execute([$id,$account]);
            foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $o) {
                try {
                    $managed=$identity?$identity(['account_id'=>$account,'exchange'=>$exchange,'symbol'=>$symbol],$o['id']):null;
                    $o+= $managed?['role'=>$managed['role'],'parent'=>$managed['parent_id'],'price'=>$managed['price'],
                        'side'=>$managed['side'],'evaluation_at_ms'=>$managed['expires_at_ms']]:['role'=>'unidentified'];
                } catch (Throwable) { $o['role']='unidentified';$warnings[]='journal_unavailable'; }
                $o['queue_view']=OrderHistory::liveQueue($dir,$account,$symbol,(string)$o['id']);
                $row['orders'][]=self::order($o,$current);
            }
            $pending=array_diff($row['pending_ids']??[],array_column($row['orders'],'id'));
            unset($row['pending_ids']);
            if ($pending) {
                $terminal=$db->prepare("SELECT status FROM orders WHERE market_id=? AND account_id=? AND exchange_order_id=?");
                foreach ($pending as $orderId) {
                    $terminal->execute([$id,$account,$orderId]);
                    if (!$terminal->fetchColumn()) {
                        $row['unconfirmed'][]=$orderId;
                        $awaiting=['id'=>$orderId,'role'=>'unidentified','status'=>'unconfirmed'];
                        try {
                            $known=$identity?$identity(['account_id'=>$account,'exchange'=>$exchange,'symbol'=>$symbol],(string)$orderId):null;
                            if ($known) { $awaiting=['role'=>$known['role'],'parent'=>$known['parent_id'],'price'=>$known['price'],
                                'side'=>$known['side'],'evaluation_at_ms'=>$known['expires_at_ms']]+$awaiting; }
                        } catch (Throwable) { $warnings[]='journal_unavailable'; }
                        $row['pending'][]=$awaiting;
                    }
                }
            }
            $accounts[$account]['markets'][]=$row;
        }
        if (!empty($server['warning'])) { $warnings[]=$server['warning']; }
        if (!empty($server['markets_has_more'])) { $warnings[]='schedule_coverage_limited'; }
        if (!empty($execution['recovery_required_count'])) { $warnings[]='recovery_required'; }
        if (($execution['journal_available']??true)===false) { $warnings[]='journal_unavailable'; }
        $result=['time'=>(int)floor(microtime(true)*1000),'accounts'=>[],
            'execution'=>self::fields($execution,'state writes_enabled qualified_scope_count scope_count recovery_required_count'),
            'paper'=>$ledger['paper_trading']['state']??'disabled','warnings'=>array_values(array_unique($warnings))];
        // Respect WebSocketPeer's frame ceiling. Disclose any omitted data.
        $budget=420000;
        foreach (array_merge($paper,array_values($accounts)) as $a) {
            $markets=$a['markets'];$a['markets']=[];
            $budget-=strlen(json_encode($a,JSON_THROW_ON_ERROR));
            if ($budget<0) { $result['warnings'][]='snapshot_truncated';break; }
            foreach ($markets as $market) {
                $size=strlen(json_encode($market,JSON_THROW_ON_ERROR));
                if ($size>16000 || $size>$budget) {
                    unset($market['sales']);$market['sales_omitted']=true;
                    $size=strlen(json_encode($market,JSON_THROW_ON_ERROR));
                }
                if ($size>$budget) { $result['warnings'][]='snapshot_truncated';break; }
                $budget-=$size;
                $a['markets'][]=$market;
            }
            $result['accounts'][]=$a;
        }
        return $result;
    }
}
