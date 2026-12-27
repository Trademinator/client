<?php
declare(strict_types=1);
namespace Trademinator\Client\M2;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** Local timers only. No actions, portfolio state, article text or client credentials. */
final class NewsQueue
{
    private PDO $db;
    private array $updated=[];
    public readonly string $instance;

    public function __construct(private readonly string $dir)
    {
        $base=CommercialState::directory($dir);
        $this->instance=CommercialState::instance($dir);
        $context=CommercialState::read($base.'/context.json')['context']??'';
        if (!preg_match('/^[0-9a-f]{64}$/D',$context)) { throw new RuntimeException('No commercial context.'); }
        $file=$base.'/news-'.hash('sha256',$context.$this->instance).'.sqlite';
        if (is_link($file)) { throw new RuntimeException('Unsafe news state.'); }
        $this->db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA busy_timeout=50;
            CREATE TABLE IF NOT EXISTS preferences (mode TEXT, subscription_id TEXT, enabled INTEGER,
                PRIMARY KEY(mode,subscription_id));
            CREATE TABLE IF NOT EXISTS markets (mode TEXT, subscription_id TEXT, exchange TEXT, symbol TEXT,
                selected_period TEXT, next_regular_ms INTEGER, seen INTEGER, PRIMARY KEY(mode,subscription_id));
            CREATE TABLE IF NOT EXISTS timers (id TEXT PRIMARY KEY, revision INTEGER, mode TEXT, subscription_id TEXT,
                exchange TEXT, symbol TEXT, selected_period TEXT, execute_at_ms INTEGER, expires_at_ms INTEGER,
                received INTEGER, state TEXT, ack INTEGER DEFAULT 0, request_id TEXT, trigger TEXT, checked INTEGER,
                result TEXT);
            CREATE INDEX IF NOT EXISTS due ON timers(mode,subscription_id,state,execute_at_ms);');
    }

    public static function optional(?string $dir):?self
    {
        try { return $dir===null?null:new self($dir); }
        catch (Throwable) { return null; }
    }

    private function sql(string $query,array $params=[]):PDOStatement
    {
        $s=$this->db->prepare($query);
        $s->execute($params);
        return $s;
    }

    public function enabled(string $mode,string $subscription='*'):bool
    {
        $value=$this->sql('SELECT enabled FROM preferences WHERE mode=? AND subscription_id=?',[$mode,$subscription])->fetchColumn();
        return $value===false?($mode==='paper'||$subscription!=='*'):(bool)$value;
    }

    public function configure(array $args):array
    {
        $sub=$args['subscription']??'';
        $mode=$args['mode']??'';
        $value=$args['value']??'';
        if (!in_array($mode,['live','paper'],true) || !in_array($value,['on','off'],true)
            || ($args['confirm']??false)!==true || ($sub!=='*' && !ServerApi::identifier($sub))) {
            throw new InvalidArgumentException('invalid_arguments');
        }
        $this->db->beginTransaction();
        try {
            $this->sql('INSERT OR REPLACE INTO preferences VALUES(?,?,?)',[$mode,$sub,(int)($value==='on')]);
            if ($value==='off') {
                $this->sql("UPDATE timers SET state='disabled' WHERE mode=? AND (?='*' OR subscription_id=?)
                    AND state IN ('pending','claimed')",[$mode,$sub,$sub]);
            }
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        return ['saved'=>true];
    }

    /** Publication refreshes a short lease. Stopped workers cannot keep requesting timers. */
    public function due(string $mode,string $sub,string $exchange,string $symbol,string $period,int $next,int $now):?array
    {
        try {
            $key=$mode.'/'.$sub;
            $binding=[$mode,$sub,$exchange,$symbol,$period,$next];
            if (($this->updated[$key][0]??null)!==$binding || ($this->updated[$key][1]??0)<=$now-15000) {
                $this->sql('INSERT OR REPLACE INTO markets VALUES(?,?,?,?,?,?,?)',[...$binding,$now]);
                $this->updated[$key]=[$binding,$now];
            }
            $row=$this->sql("SELECT * FROM timers WHERE mode=? AND subscription_id=? AND exchange=? AND symbol=?
                AND selected_period=? AND state='pending' AND execute_at_ms<=? AND expires_at_ms>?
                ORDER BY execute_at_ms,id LIMIT 1",[$mode,$sub,$exchange,$symbol,$period,$now,$now])->fetch();
            if (!$row || !$this->enabled($mode) || !$this->enabled($mode,$sub)) { return null; }
            // Wait for a nearby regular/manual slot only if the timer will still be valid.
            if ($now<$next && $next-$now<=5000 && $row['expires_at_ms']>$next) { return null; }
            return $row;
        } catch (Throwable) { return null; }
    }

    public function heartbeat(int $now):array
    {
        $this->sql("UPDATE timers SET state='expired' WHERE state='pending' AND expires_at_ms<=?",[$now]);
        $this->sql("UPDATE timers SET state='unknown' WHERE state='claimed' AND expires_at_ms<=?",[$now]);
        $this->sql('DELETE FROM timers WHERE expires_at_ms<?',[$now-90*86400000]);
        $this->sql('DELETE FROM markets WHERE seen<?',[$now-86400000]);
        $markets=[];
        foreach ($this->sql('SELECT subscription_id,mode,next_regular_ms FROM markets WHERE seen BETWEEN ? AND ?
            AND next_regular_ms>? ORDER BY next_regular_ms',[$now-60000,$now+5000,$now]) as $m) {
            if ($this->enabled($m['mode']) && $this->enabled($m['mode'],$m['subscription_id'])) { $markets[]=$m; }
            if (count($markets)>=100) { break; }
        }
        $acks=$this->sql('SELECT id FROM timers WHERE ack=0 ORDER BY received LIMIT 100')->fetchAll(PDO::FETCH_COLUMN);
        return !$markets && !$acks?[]:['news'=>['version'=>1,'instance_id'=>$this->instance,'markets'=>$markets,'acks'=>$acks]];
    }

    /** Ack the previous batch only on a successful, versioned heartbeat. */
    public function receive(mixed $news,array $acks,int $now):int
    {
        if (($news['version']??null)!==1 || !is_int($news['server_ms']??null) || abs($now-$news['server_ms'])>15000
            || !is_array($news['instructions']??null) || !array_is_list($news['instructions'])
            || count($news['instructions'])>256) { return 0; }
        $count=0;
        $this->db->beginTransaction();
        try {
            foreach ($acks as $id) { $this->sql('UPDATE timers SET ack=1 WHERE id=?',[$id]); }
            foreach ($news['instructions'] as $i) {
                if (!is_array($i) || !ServerApi::identifier($i['id']??null) || !is_int($i['revision']??null) || $i['revision']<1
                    || !in_array($i['action']??null,['schedule_signal_check','cancel_signal_check'],true)
                    || !in_array($i['mode']??null,['paper','live'],true) || !ServerApi::identifier($i['subscription_id']??null)
                    || !is_int($i['execute_at_ms']??null) || !is_int($i['expires_at_ms']??null)
                    || $i['expires_at_ms']<=$i['execute_at_ms'] || $i['expires_at_ms']>$now+8*86400000
                    || $i['expires_at_ms']<$now-86400000) { continue; }
                $m=$this->sql('SELECT * FROM markets WHERE mode=? AND subscription_id=?',[$i['mode'],$i['subscription_id']])->fetch();
                if (!$m || $m['exchange']!==($i['exchange']??null) || $m['symbol']!==($i['symbol']??null)
                    || $m['selected_period']!==($i['selected_period']??null)) { continue; }
                $state=match(true) {
                    $i['action']==='cancel_signal_check'=>'cancelled',
                    $i['expires_at_ms']<=$now=>'expired',
                    !$this->enabled($m['mode']) || !$this->enabled($m['mode'],$m['subscription_id'])=>'disabled',
                    default=>'pending',
                };
                $changed=$this->sql("INSERT INTO timers(id,revision,mode,subscription_id,exchange,symbol,selected_period,
                    execute_at_ms,expires_at_ms,received,state) VALUES(?,?,?,?,?,?,?,?,?,?,?)
                    ON CONFLICT(id) DO UPDATE SET revision=excluded.revision, state=excluded.state,
                    execute_at_ms=excluded.execute_at_ms,expires_at_ms=excluded.expires_at_ms,ack=0,received=excluded.received
                    WHERE timers.mode=excluded.mode AND timers.subscription_id=excluded.subscription_id
                    AND timers.selected_period=excluded.selected_period AND timers.revision<excluded.revision
                    AND (timers.state='pending' OR (timers.state='claimed' AND excluded.state='cancelled'))",
                    [$i['id'],$i['revision'],$m['mode'],$m['subscription_id'],$m['exchange'],$m['symbol'],
                        $m['selected_period'],$i['execute_at_ms'],$i['expires_at_ms'],$now,$state]);
                $count+=$changed->rowCount();
            }
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        return $count;
    }

    /** Claim before handing off. After a crash the outcome can be unknown, never blindly repeated. */
    public function claim(array $timer,int $now,bool $combined):?array
    {
        try {
            $id=bin2hex(random_bytes(16));
            $trigger=$combined?'combined':'news';
            $s=$this->sql("UPDATE timers SET state='claimed',request_id=?,trigger=?,checked=?
                WHERE id=? AND revision=? AND state='pending' AND execute_at_ms<=? AND expires_at_ms>?",
                [$id,$trigger,$now,$timer['id'],$timer['revision'],$now,$now]);
            return $s->rowCount()===1?['id'=>$timer['id'],'request_id'=>$id,'revision'=>$timer['revision'],'trigger'=>$trigger]:null;
        } catch (Throwable) { return null; }
    }

    public function current(array $claim,string $mode,string $sub,string $exchange,string $symbol,string $period,int $now):array
    {
        $row=$this->sql("SELECT * FROM timers WHERE id=? AND revision=? AND request_id=? AND state='claimed'
            AND mode=? AND subscription_id=? AND exchange=? AND symbol=? AND selected_period=?
            AND execute_at_ms<=? AND expires_at_ms>?",[$claim['id'],$claim['revision'],$claim['request_id'],
                $mode,$sub,$exchange,$symbol,$period,$now,$now])->fetch();
        $snapshot=CommercialState::read(CommercialState::directory($this->dir).'/snapshot.json');
        if (!$row || !$this->enabled($mode) || !$this->enabled($mode,$sub) || Emergency::blocked($this->dir,$row)
            || !CommercialState::permits($snapshot,$exchange,$symbol,$mode.'_trading',intdiv($now,1000))
            || !CommercialState::permits($snapshot,$exchange,$symbol,'intelligence',intdiv($now,1000))) {
            throw new RuntimeException('News check unavailable.');
        }
        return $row;
    }

    public function finish(array $claim,string $result,int $now,?int $observed=null):void
    {
        try {
            $this->sql("UPDATE timers SET state=?,result=?,checked=? WHERE id=? AND request_id=? AND state='claimed'",
                [$result==='failed'?'failed':'checked',$result,$now,$claim['id'],$claim['request_id']]);
            if ($observed!==null) {
                // An already refreshed signal covers nearby checkpoints only through observation time.
                $this->sql("UPDATE timers SET state='checked',result=?,trigger='combined',checked=?
                    WHERE state='pending' AND execute_at_ms BETWEEN ? AND ? AND expires_at_ms>?
                    AND (mode,subscription_id,exchange,symbol,selected_period) IN
                        (SELECT mode,subscription_id,exchange,symbol,selected_period FROM timers
                         WHERE id=? AND request_id=? AND state='checked')",
                    [$result,$now,$observed-5000,$observed,$now,$claim['id'],$claim['request_id']]);
            }
        } catch (Throwable) { /* A storage failure must not repeat an evaluation. */ }
    }

    public function status(int $now):array
    {
        $markets=[];
        foreach ($this->sql("SELECT m.*,(SELECT min(execute_at_ms) FROM timers t WHERE t.subscription_id=m.subscription_id
            AND t.mode=m.mode AND t.state='pending' AND t.expires_at_ms>?) AS news_ms
            FROM markets m WHERE seen>? ORDER BY exchange,symbol,mode LIMIT 200",[$now,$now-60000]) as $row) {
            $markets[]=$row+['enabled'=>$this->enabled($row['mode'],$row['subscription_id'])];
        }
        return ['paper'=>$this->enabled('paper'),'live'=>$this->enabled('live'),'markets'=>$markets,
            'recent'=>$this->sql('SELECT id,mode,exchange,symbol,selected_period,execute_at_ms,state,trigger,checked,result
                FROM timers ORDER BY coalesce(checked,received) DESC LIMIT 30')->fetchAll()];
    }
}
