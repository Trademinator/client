<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use PDO;
use Throwable;
use RuntimeException;
use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M2\Scheduler;
use Trademinator\Client\M4\Server;

/** Worker-only public data cache. No private exchange credentials and no intelligence evaluations. */
final class ChartStore
{
    /** Use the exact account/market join, independent of dashboard pagination. */
    public static function liveScope(PDO $db,array $args):array
    {
        $q=$db->prepare('SELECT a.id,a.exchange,m.symbol,m.subscription_id FROM markets m
            JOIN exchange_accounts a ON a.id=m.account_id WHERE m.account_id=? AND m.symbol=?');
        $q->execute([$args['account'],$args['symbol']]);
        $accounts=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $accounts[]=['mode'=>'live','id'=>$row['id'],'exchange'=>$row['exchange'],
                'markets'=>[['symbol'=>$row['symbol'],'subscription'=>$row['subscription_id']]]];
        }
        return $accounts;
    }

    public static function resolve(array $args,array $targets,array $accounts):array
    {
        foreach ($accounts as $a) {
            if ($a['mode']!==$args['mode'] || $a['id']!==$args['account']) { continue; }
            foreach ($a['markets'] as $m) {
                if ($m['symbol']!==$args['symbol']) { continue; }
                foreach ($targets['catalog'] as $sub) {
                    if (!$sub['is_active'] || $sub['symbol']!==$m['symbol']
                        || $sub['exchange']!==($a['source_exchange']??$a['exchange'])) { continue; }
                    if (isset($m['subscription']) && $m['subscription']!==$sub['subscription_id']) { continue; }
                    return array_intersect_key($args,['part'=>true])+['symbol'=>$m['symbol'],'exchange'=>$sub['exchange'],'subscription'=>$sub['subscription_id'],
                        'period'=>$sub['chart_period']??null,'has_winner'=>$sub['has_winner']??false,
                        'before'=>$args['before']??0,'count'=>$args['count']??240];
                }
            }
        }
        throw new RuntimeException('forbidden');
    }

    public static function preferences(string $dir,array $args,bool $owner):array
    {
        $key=$args['key']??'';
        if (!preg_match('/^(default|m\.[A-Za-z0-9_-]{1,64})$/D',$key)) { throw new RuntimeException('invalid_arguments'); }
        $path=$dir.'/'.($owner?'owner':'user').'-charts.json';
        if (is_link($path)) { throw new RuntimeException('forbidden'); }
        $settings=is_file($path)?json_decode((string)file_get_contents($path),true):[];
        if (!is_array($settings)) { $settings=[]; }
        if (isset($args['value'])) {
            if (!is_array(json_decode($args['value'],true,8))) { throw new RuntimeException('invalid_arguments'); }
            if ($key==='default') { $settings=[]; }
            unset($settings[$key]);
            $settings[$key]=$args['value'];
            if (count($settings)>512) { $settings=array_slice($settings,-511,null,true)+array_intersect_key($settings,['default'=>1]); }
            Paths::atomicJson($path,$settings);
        }
        return ['value'=>$settings[$key]??$settings['default']??null];
    }

    private static function quarantine(string $file,Throwable $error):bool
    {
        if (!$error instanceof \PDOException || !in_array($error->errorInfo[1]??0,[11,26],true)) { return false; }
        $damaged=$file.'.damaged-'.bin2hex(random_bytes(6));
        if (is_link($file) || !@rename($file,$damaged)) { return false; }
        foreach (['-journal','-shm','-wal'] as $suffix) {
            if (is_file($file.$suffix)) { @rename($file.$suffix,$damaged.$suffix); }
        }
        return true;
    }

    private static function cache(string $file,int $limit):?PDO
    {
        foreach (['','-journal','-wal','-shm'] as $suffix) {
            if (is_link($file.$suffix)) { return null; }
        }
        for ($try=0;$try<2;$try++) {
            try {
                $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_TIMEOUT=>1,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                $db->exec('PRAGMA trusted_schema=OFF; PRAGMA synchronous=FULL');
                $db->exec('CREATE TABLE IF NOT EXISTS bars(exchange TEXT,symbol TEXT,period TEXT,ms INTEGER,
                    open TEXT,high TEXT,low TEXT,close TEXT,volume TEXT,touched INTEGER,observed INTEGER,
                    PRIMARY KEY(exchange,symbol,period,ms)) WITHOUT ROWID');
                $db->exec('CREATE INDEX IF NOT EXISTS bars_lru ON bars(touched)');
                $db->exec('CREATE TABLE IF NOT EXISTS cache_limits(id INTEGER PRIMARY KEY,mb INTEGER NOT NULL)');
                if((int)$db->query('SELECT mb FROM cache_limits WHERE id=1')->fetchColumn()!==$limit){
                    $q=$db->prepare('INSERT INTO cache_limits VALUES(1,?) ON CONFLICT(id) DO UPDATE SET mb=excluded.mb WHERE mb<>excluded.mb');$q->execute([$limit]);
                }
                $pages=(int)floor($limit*1048576/$db->query('PRAGMA page_size')->fetchColumn());
                $db->exec('PRAGMA max_page_count='.$pages);
                return $db;
            } catch (Throwable $error) {
                $db=null;
                if (!self::quarantine($file,$error)) { return null; }
            }
        }
        return null;
    }

    // Touch the requested window before choosing eviction victims, including on cache hits.
    private static function evict(PDO $db,int $limit,array $protect=[]):void
    {
        $pages=(int)floor($limit*1048576/$db->query('PRAGMA page_size')->fetchColumn());
        $used=(int)$db->query('PRAGMA page_count')->fetchColumn()-(int)$db->query('PRAGMA freelist_count')->fetchColumn();
        if($used<=$pages*.95){return;}
        $where=$protect?'WHERE NOT(exchange=? AND symbol=? AND period=? AND ms>=? AND ms<?)':'';
        $q=$db->prepare("DELETE FROM bars WHERE (exchange,symbol,period,ms) IN
            (SELECT exchange,symbol,period,ms FROM bars $where ORDER BY touched,ms LIMIT 512)");$q->execute($protect);
    }
    /** Physical shrinking belongs to the scheduled worker, never a chart request. */
    public static function maintain(string $dir):array
    {
        $file=$dir.'/chart-cache.sqlite';if(!is_file($file)){return ['status'=>'absent'];}
        foreach(['','-wal','-shm','-journal'] as $suffix){if(is_link($file.$suffix)){throw new RuntimeException('Unsafe chart cache.');}}
        $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA synchronous=FULL; PRAGMA busy_timeout=0');
        if(!$db->query("SELECT 1 FROM sqlite_master WHERE name='cache_limits'")->fetchColumn()){return ['status'=>'legacy'];}
        $limit=(int)$db->query('SELECT mb FROM cache_limits WHERE id=1')->fetchColumn();
        $pages=(int)floor($limit*1048576/$db->query('PRAGMA page_size')->fetchColumn());
        for($n=0;$n<32;$n++){
            $used=(int)$db->query('PRAGMA page_count')->fetchColumn()-(int)$db->query('PRAGMA freelist_count')->fetchColumn();
            if($used<=$pages*.95){break;}self::evict($db,$limit);
        }
        if($used>$pages*.95){return ['status'=>'deferred'];}
        if((int)$db->query('PRAGMA page_count')->fetchColumn()>$pages){$db->exec('VACUUM');}
        $db->exec('PRAGMA max_page_count='.$pages);
        return ['status'=>'complete'];
    }

    private static function rows(array $rows,int $from,int $until):array
    {
        $valid=[];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row)<6 || !is_int($row[0])
                || $row[0]<$from || $row[0]>=$until) { continue; }
            try {
                for ($i=1;$i<=5;$i++) {
                    $value=$row[$i];
                    if (!is_numeric($value) || !is_finite((float)$value) || $value<0 || strlen((string)$value)>64
                        || preg_match('/e([+-]?\d+)$/i',(string)$value,$m) && abs((float)$m[1])>48) { continue 2; }
                    $row[$i]=\Trademinator\Client\M4\LiveFeed::decimal($value);
                    if (strlen($row[$i])>64) { continue 2; }
                }
                if (bccomp($row[3],'0',24)<=0 || bccomp($row[2],$row[1],24)<0 || bccomp($row[2],$row[4],24)<0
                    || bccomp($row[3],$row[1],24)>0 || bccomp($row[3],$row[4],24)>0) { continue; }
            } catch (Throwable) { continue; }
            $valid[$row[0]]=array_slice($row,0,6);
        }
        ksort($valid,SORT_NUMERIC);
        return $valid;
    }

    /** UTC period starts, respecting Monday-based weeks and variable calendar lengths. */
    private static function window(string $period,int $before,int $count):array
    {
        $duration=Scheduler::periodMilliseconds($period,$before-1);
        $starts=[];
        if (in_array(substr($period,-1),['M','y'],true)) {
            $months=str_ends_with($period,'y')?12:(int)$period;
            $date=new \DateTimeImmutable('@'.intdiv($before-1,1000));
            $month=(int)$date->format('n')-1;
            $date=$date->setDate((int)$date->format('Y'),$month-$month%$months+1,1)->setTime(0,0);
            for ($i=0;$i<$count && $date->getTimestamp()>=0;$i++) {
                $starts[]=$date->getTimestamp()*1000;
                $date=$date->modify('-'.$months.' months');
            }
        } else {
            $anchor=str_ends_with($period,'w')?345600000:0;
            $last=(int)floor(($before-1-$anchor)/$duration)*$duration+$anchor;
            for ($i=0;$i<$count && $last>=0;$i++,$last-=$duration) { $starts[]=$last; }
        }
        return array_reverse($starts);
    }

    private static function publicRead(string $directory,string $exchange,string $symbol,string $period,int $start,int $count):array
    {
        if (!preg_match('/^[a-z][a-z0-9]{1,40}$/D',$exchange)) { return []; }
        $class=$exchange==='ndax'?\Trademinator\Client\M4\NdaxRest::class:'\\ccxt\\'.$exchange;
        $client=new $class(['enableRateLimit'=>true,'timeout'=>7000,'number'=>'strval',
            'options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0]]);
        MarketMetadata::load($client,$directory,$exchange,$symbol);
        $market=$client->market($symbol);
        if (empty($client->has['fetchOHLCV']) || empty($market['spot']) || $market['symbol']!==$symbol
            || (!empty($client->timeframes) && !isset($client->timeframes[$period]))) { return []; }
        return $client->fetch_ohlcv($symbol,$period,$start,$count);
    }

    /** Bounded worker read. A preview never creates, repairs or promotes cache entries. */
    private static function preview(string $file,array $key,array $starts,int $before):array
    {
        try {
            if (!$starts || !is_file($file)) { return []; }
            foreach (['','-wal','-journal','-shm'] as $suffix) {
                if (is_link($file.$suffix)) { return []; }
            }
            $db=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY,PDO::ATTR_TIMEOUT=>0]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; PRAGMA busy_timeout=0');
            $q=$db->prepare('SELECT ms,open,high,low,close,volume,observed FROM bars
                WHERE exchange=? AND symbol=? AND period=? AND ms>=? AND ms<? ORDER BY ms LIMIT 300');
            $q->execute([...$key,$starts[0],$before]);
            $raw=$q->fetchAll(PDO::FETCH_NUM);
            $rows=array_intersect_key(self::rows($raw,$starts[0],$before),array_flip($starts));
            $observed=array_column($raw,6,0);
            return ['candles'=>array_values($rows),'observed_at_ms'=>$observed[array_key_last($rows)]??null];
        } catch (Throwable) { return []; }
    }

    public static function read(Config $config,array $args,bool $owner,?callable $fetch=null,?callable $fallback=null):array
    {
        $period=$args['period']??null;
        if (!$period) { return ['waiting'=>true,'candles'=>[]]; }
        $exchange=$args['exchange'];$symbol=$args['symbol'];$key=[$exchange,$symbol,$period];
        $now=(int)floor(microtime(true)*1000);
        $before=min(($args['before']??0)?:$now+1,$now+1);
        $count=min(300,max(1,$args['count']??240));
        $duration=Scheduler::periodMilliseconds($period,$now);
        $starts=self::window($period,$before,$count);
        $start=$starts[0]??0;
        $current=self::window($period,$now+1,1)[0]??0;
        $file=$config->dataDir.'/chart-cache.sqlite';
        $part=$args['part']??null;
        $base=['period'=>$period,'period_ms'=>$duration,'last_winner'=>!$args['has_winner']];
        if ($part==='preview') {
            return self::preview($file,$key,$starts,$before)+$base+['source'=>'Cache','preview'=>true,
                'stale'=>true,'incomplete'=>true,'candles'=>[]];
        }
        if ($part==='indicators') {
            if (!$owner) { throw new RuntimeException('forbidden'); }
            $query=['period'=>$period,'count'=>$count];
            if (!empty($args['before'])) { $query['before']=$before; }
            $reply=$fallback?$fallback($args['subscription'],$query):(new Server($config))->request($args['subscription'],'chart',null,$query);
            if (($reply['period']??null)!==$period || ($reply['symbol']??$symbol)!==$symbol
                || ($reply['exchange']??$exchange)!==$exchange || ($reply['owner']??false)!==true) {
                throw new RuntimeException('chart_unavailable');
            }
            $meta=array_intersect_key($reply,['algorithm'=>true,'indicators'=>true]);
            if (strlen(json_encode($meta,JSON_THROW_ON_ERROR))>250000) { throw new RuntimeException('chart_unavailable'); }
            return $base+['owner'=>true]+$meta;
        }
        $limit=$config->webUi['chart_cache_mb'];
        $db=self::cache($file,$limit);
        $old=[];$observed=[];$cached=[];$network=[];$extra=[];$metadata=[];
        try {
            if ($db) {
                $q=$db->prepare('SELECT ms,open,high,low,close,volume,observed FROM bars WHERE exchange=? AND symbol=? AND period=? AND ms>=? AND ms<? ORDER BY ms LIMIT 301');
                $q->execute([...$key,$start,$before]);
                foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $observed[$r[0]]=(int)array_pop($r);$old[]=$r; }
                $cached=self::rows($old,$start,$before);
                $touch=$db->prepare('SELECT 1 FROM bars WHERE exchange=? AND symbol=? AND period=? AND ms>=? AND ms<? AND (touched<? OR touched>?) LIMIT 1');
                $touch->execute([...$key,$start,$before,$now-60000,$now]);$due=$touch->fetchColumn();$touch->closeCursor();
                if($due){$db->prepare('UPDATE bars SET touched=? WHERE exchange=? AND symbol=? AND period=? AND ms>=? AND ms<? AND (touched<? OR touched>?)')->execute([$now,...$key,$start,$before,$now-60000,$now]);}

                self::evict($db,$limit,[...$key,$start,$before]);
            }
        } catch (Throwable $error) {
            unset($q);$db=null;
            if (self::quarantine($file,$error)) { $db=self::cache($file,$limit); }
        }
        $slots=array_flip($starts);
        $cached=array_intersect_key($cached,$slots);
        // A bar observed while open is never promoted to completed just because the clock advanced.
        $fresh=$cached;
        foreach ($cached as $ms=>$bar) {
            $age=$now-$observed[$ms];
            $close=$starts[$slots[$ms]+1]??$ms+Scheduler::periodMilliseconds($period,$ms);
            if ($age<0 || ($ms===$current ? $age>=max(1000,$duration/120) : $observed[$ms]<$close)) {
                unset($fresh[$ms]);
            }
        }
        $native=[];$history=[];
        $diagnosis=['exchange'=>'empty','server'=>'empty'];
        $missing=array_diff_key($slots,$fresh);
        if ($missing) {
            $first=array_key_first($missing);
            $size=$slots[array_key_last($missing)]-$slots[$first]+1;
            try {
                $fetch??=static fn(...$args)=>self::publicRead($config->dataDir,...$args);
                $raw=$fetch($exchange,$symbol,$period,$first,$size);
                $native=self::rows($raw,$first,$before);
                $network=array_intersect_key($native,$slots);
                if ($raw && !$network) { $diagnosis['exchange']=$native?'offset':'invalid'; }
            } catch (Throwable) { $diagnosis['exchange']='failed'; }
        }
        $missing=array_diff_key($missing,$network);
        $wantMetadata=$part!=='candles' && $owner && empty($args['skip_metadata']);
        if ($missing || $wantMetadata) {
            try {
                $query=['period'=>$period,'count'=>$count];
                if (!empty($args['before'])) { $query['before']=$before; }
                if (!$wantMetadata && $missing) {
                    $last=array_key_last($missing);
                    $query['before']=$starts[$slots[$last]+1]??$before;
                    $query['count']=$slots[$last]-$slots[array_key_first($missing)]+1;
                }
                $reply=$fallback?$fallback($args['subscription'],$query):(new Server($config))->request($args['subscription'],'chart',null,$query);
                if (($reply['period']??null)===$period && ($reply['symbol']??$symbol)===$symbol && ($reply['exchange']??$exchange)===$exchange) {
                    // The Server returns the last N closed bars. Sparse markets may
                    // have valid history entirely before our N calendar slots.
                    $history=self::rows($reply['candles']??[],0,$before);
                    $extra=array_intersect_key($history,$missing);
                    if (!empty($reply['candles']) && !$extra) { $diagnosis['server']=$history?'outside window':'invalid'; }
                    if ($wantMetadata && ($reply['owner']??false)===true) {
                        $meta=array_intersect_key($reply,array_flip(['algorithm','indicators']));
                        if (strlen(json_encode($meta,JSON_THROW_ON_ERROR))<=250000) { $metadata=$meta; }
                    }
                } else { $diagnosis['server']='scope changed'; }
            } catch (\Trademinator\Client\M4\ServerRequestFailed $error) {
                $diagnosis['server']=$error->status?'HTTP '.$error->status:'offline';
            } catch (\Trademinator\Client\M4\RequestDeferred) {
                $diagnosis['server']='deferred';
            } catch (Throwable) { $diagnosis['server']='failed'; }
        }
        // Display only. Preserve original timestamps, never manufacture missing bars,
        // never merge a shifted series into the UTC cache or mark it current.
        if (!$network && !$extra && !$cached) {
            foreach (['CCXT'=>$native,'Trademinator'=>$history] as $source=>$series) {
                $series=array_filter($series,static fn($r)=>$r[0]>0 && $r[0]%1000===0);
                if (!$series) { continue; }
                return $base+['owner'=>$owner,'observed_at_ms'=>$now,'stale'=>true,'incomplete'=>true,
                    'source'=>$source.' · historical','historical_only'=>true,
                    'candles'=>array_values(array_slice($series,-$count))]+$metadata;
            }
            $metadata['empty_reason']=$diagnosis;
        }
        $new=$network+$extra;
        $withinLimit=$db && (int)$db->query('PRAGMA page_count')->fetchColumn()*(int)$db->query('PRAGMA page_size')->fetchColumn()<=$limit*1048576;
        if ($db && $new && $withinLimit) {
            try {
                $db->beginTransaction();
                $q=$db->prepare('INSERT INTO bars VALUES(?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(exchange,symbol,period,ms)
                    DO UPDATE SET open=excluded.open,high=excluded.high,low=excluded.low,close=excluded.close,
                    volume=excluded.volume,touched=excluded.touched,observed=excluded.observed WHERE bars.observed<=excluded.observed');
                foreach ($new as $row) { $q->execute([...$key,...$row,$now,$now]); }
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) { $db->rollBack(); }
                unset($q);$db=null;self::quarantine($file,$error);
            }
        }
        $rows=$new+$cached;ksort($rows,SORT_NUMERIC);
        $last=array_key_last($rows);
        $unresolved=array_diff_key($missing,$extra);
        $stale=empty($args['before']) && (!$rows || isset($unresolved[$current]));
        return ['period'=>$period,'period_ms'=>$duration,'last_winner'=>!$args['has_winner'],'owner'=>$owner,
            'observed_at_ms'=>isset($new[$last])?$now:($observed[$last]??null),'stale'=>$stale,'incomplete'=>!empty($unresolved),
            'source'=>$network?($extra?'CCXT + Trademinator':'CCXT'):($extra?'Trademinator':($rows?'Cache':'Unavailable')),
            'candles'=>array_values($rows)]+$metadata;
    }
}
