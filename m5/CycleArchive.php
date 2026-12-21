<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use PDO;
use RuntimeException;

/** Lossless cycle blocks and an order-scoped timeline index in the live journal. */
final class CycleArchive
{
    public const BATCH = 64;
    private const BYTES = 4194304;

    public static function install(PDO $db):void
    {
        $version=(int)$db->query('PRAGMA user_version')->fetchColumn();
        if ($version>2) { throw new RuntimeException('Live journal schema is newer than this Client.'); }
        $db->exec('CREATE TABLE IF NOT EXISTS cycle_scan_cursors(
            account_id TEXT NOT NULL,exchange TEXT NOT NULL,symbol TEXT NOT NULL,after_sequence INTEGER NOT NULL,
            PRIMARY KEY(account_id,exchange,symbol)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS market_cycle_events_sequence_scope ON market_cycle_events(account_id,exchange,symbol,sequence)');
        if ($version>=1) { return; }
        $db->beginTransaction();
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS cycle_archive_state(id INTEGER PRIMARY KEY CHECK(id=1),indexed_through INTEGER NOT NULL);
                INSERT OR IGNORE INTO cycle_archive_state VALUES(1,0);
                CREATE TABLE IF NOT EXISTS cycle_event_orders(
                    account_id TEXT,exchange TEXT,symbol TEXT,order_id TEXT,sequence INTEGER,bytes INTEGER,last_ms INTEGER,
                    PRIMARY KEY(account_id,exchange,symbol,order_id,sequence)) WITHOUT ROWID;
                CREATE INDEX IF NOT EXISTS cycle_event_orders_sequence ON cycle_event_orders(sequence);
                CREATE TABLE IF NOT EXISTS cycle_event_archives(id INTEGER PRIMARY KEY,payload BLOB NOT NULL,digest TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS cycle_archive_orders(
                    account_id TEXT,exchange TEXT,symbol TEXT,order_id TEXT,archive_id INTEGER,
                    events INTEGER,bytes INTEGER,last_ms INTEGER,
                    PRIMARY KEY(account_id,exchange,symbol,order_id,archive_id)) WITHOUT ROWID;
                CREATE INDEX IF NOT EXISTS market_cycle_events_scope ON market_cycle_events(account_id,exchange,symbol,slot,sequence);
                PRAGMA user_version=1');
            $db->commit();
        } catch (\Throwable $error) { $db->rollBack();throw $error; }
    }

    private static function key(array $row):array { return [$row['account_id'],$row['exchange'],$row['symbol']]; }

    private static function ids(array $row):array
    {
        $ids=json_decode($row['exchange_ids'],true,32,JSON_THROW_ON_ERROR);
        if (!is_array($ids) || !array_is_list($ids)) { throw new RuntimeException('Invalid cycle order identities.'); }
        foreach ($ids as $id) { if (!is_string($id) || $id==='' || strlen($id)>200) { throw new RuntimeException('Invalid cycle order identity.'); } }
        return array_values(array_unique($ids));
    }

    private static function event(array $row):array
    {
        return ['time_ms'=>(int)$row['updated_at_ms'],'type'=>$row['phase'],'origin'=>'client'];
    }

    /** Byte contribution includes one array separator; subtract one for an otherwise empty timeline. */
    private static function bytes(array $row):int { return strlen(json_encode(self::event($row),JSON_THROW_ON_ERROR))+1; }

    public static function index(PDO $db,array $row):void
    {
        $save=$db->prepare('INSERT OR IGNORE INTO cycle_event_orders VALUES(?,?,?,?,?,?,?)');
        foreach (self::ids($row) as $id) {
            $save->execute([...self::key($row),$id,$row['sequence'],self::bytes($row),$row['updated_at_ms']]);
        }
    }

    /** Stage a bounded batch before mutating its source cursor. Oversized first records move alone. */
    private static function batch(\PDOStatement $q):array
    {
        $rows=[];$bytes=0;
        try {
            while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                $size=strlen(json_encode($row,JSON_THROW_ON_ERROR));
                if ($rows && $bytes+$size>self::BYTES) { break; }
                $rows[]=$row;$bytes+=$size;
                if ($bytes>=self::BYTES) { break; }
            }
        } finally { $q->closeCursor(); }
        return $rows;
    }

    /** Caller owns a write transaction; index backfill and archival each have a separate batch budget. */
    public static function maintain(PDO $db,?array $market=null):array
    {
        if (!$db->inTransaction()) { throw new RuntimeException('Cycle maintenance requires a transaction.'); }
        $through=(int)$db->query('SELECT indexed_through FROM cycle_archive_state WHERE id=1')->fetchColumn();
        $q=$db->prepare('SELECT * FROM market_cycle_events WHERE sequence>? ORDER BY sequence LIMIT '.self::BATCH);
        $q->execute([$through]);$backfill=self::batch($q);
        foreach ($backfill as $row) { self::index($db,$row);$through=(int)$row['sequence']; }
        if ($backfill) { $db->prepare('UPDATE cycle_archive_state SET indexed_through=? WHERE id=1')->execute([$through]); }
        $indexed=count($backfill);unset($backfill,$row);

        // Scan at most BATCH source rows, including protected rows. The cursor
        // wraps so a previously unresolved slot can become eligible later.
        $scope=$market===null?['','','']:self::key($market);
        $cursor=$db->prepare('SELECT after_sequence FROM cycle_scan_cursors WHERE account_id=? AND exchange=? AND symbol=?');
        $cursor->execute($scope);$after=(int)$cursor->fetchColumn();$cursor->closeCursor();
        $q=$db->prepare('SELECT sequence,account_id,exchange,symbol,slot FROM market_cycle_events WHERE sequence>?'.
            ($market===null?'':' AND account_id=? AND exchange=? AND symbol=?').' ORDER BY sequence LIMIT '.self::BATCH);
        $q->execute($market===null?[$after]:[$after,...$scope]);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        $eligible=$db->prepare("SELECT 1 FROM market_cycles c WHERE c.account_id=? AND c.exchange=? AND c.symbol=? AND c.slot>?
            AND (SELECT phase FROM market_cycle_events WHERE account_id=? AND exchange=? AND symbol=? AND slot=?
                 ORDER BY sequence DESC LIMIT 1) IN ('complete','awaiting_evaluation')");
        $rows=[];$bytes=0;
        $payload=$db->prepare('SELECT * FROM market_cycle_events WHERE sequence=?');
        foreach ($candidates as $row) {
            $key=[...self::key($row),$row['slot']];$eligible->execute([...$key,...$key]);
            $ok=(bool)$eligible->fetchColumn();$eligible->closeCursor();
            if ($ok) {
                $payload->execute([$row['sequence']]);$row=$payload->fetch(PDO::FETCH_ASSOC);$payload->closeCursor();
                $size=strlen(json_encode($row,JSON_THROW_ON_ERROR));
                if ($rows && $bytes+$size>self::BYTES) { break; }
                $rows[]=$row;$bytes+=$size;
            }
            $after=(int)$row['sequence'];
            if ($bytes>=self::BYTES) { break; }
        }
        $end=$db->prepare('SELECT MAX(sequence) FROM market_cycle_events'.
            ($market===null?'':' WHERE account_id=? AND exchange=? AND symbol=?'));
        $end->execute($market===null?[]:$scope);
        if (!$candidates || $after>=(int)$end->fetchColumn()) { $after=0; }
        $end->closeCursor();
        $db->prepare('INSERT INTO cycle_scan_cursors VALUES(?,?,?,?) ON CONFLICT(account_id,exchange,symbol)
            DO UPDATE SET after_sequence=excluded.after_sequence')->execute([...$scope,$after]);
        unset($candidates,$row);
        if (!$rows) { return ['indexed'=>$indexed,'archived'=>0]; }
        $json=json_encode($rows,JSON_THROW_ON_ERROR);
        $packed=function_exists('gzdeflate')?gzdeflate($json,6):false;
        $payload=$packed!==false && strlen($packed)<strlen($json)?'Z'.$packed:'J'.$json;
        $id=(int)$rows[0]['sequence'];
        $save=$db->prepare('INSERT INTO cycle_event_archives VALUES(?,?,?)');
        $save->bindValue(1,$id,PDO::PARAM_INT);$save->bindValue(2,$payload,PDO::PARAM_LOB);
        $save->bindValue(3,hash('sha256',$json));$save->execute();
        $link=$db->prepare('INSERT INTO cycle_archive_orders VALUES(?,?,?,?,?,1,?,?)
            ON CONFLICT(account_id,exchange,symbol,order_id,archive_id) DO UPDATE SET
            events=events+1,bytes=bytes+excluded.bytes,last_ms=MAX(last_ms,excluded.last_ms)');
        $unindex=$db->prepare('DELETE FROM cycle_event_orders WHERE sequence=?');
        $delete=$db->prepare('DELETE FROM market_cycle_events WHERE sequence=?');
        foreach ($rows as $row) {
            foreach (self::ids($row) as $order) { $link->execute([...self::key($row),$order,$id,self::bytes($row),$row['updated_at_ms']]); }
            $unindex->execute([$row['sequence']]);$delete->execute([$row['sequence']]);
        }
        return ['indexed'=>$indexed,'archived'=>count($rows)];
    }

    public static function available(PDO $db):bool
    {
        return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='cycle_archive_state'")->fetchColumn();
    }

    /** Filter legacy/unindexed rows in SQLite; never materialize other orders' event histories in PHP. */
    private static function active(PDO $db,array $market,string $id,bool $indexed):\PDOStatement
    {
        $scope='e.account_id=? AND e.exchange=? AND e.symbol=?';
        $keys=[...self::key($market),$id];
        $fallback="SELECT e.sequence,e.phase,e.updated_at_ms FROM market_cycle_events e WHERE $scope
            AND EXISTS (SELECT 1 FROM json_each(e.exchange_ids) j WHERE j.value=?)";
        if ($indexed) {
            $fallback.=' AND e.sequence>(SELECT indexed_through FROM cycle_archive_state WHERE id=1)
                AND NOT EXISTS (SELECT 1 FROM cycle_event_orders i WHERE i.sequence=e.sequence AND i.order_id=?)';
            $sql='SELECT e.sequence,e.phase,e.updated_at_ms FROM cycle_event_orders i
                JOIN market_cycle_events e ON e.sequence=i.sequence
                WHERE i.account_id=? AND i.exchange=? AND i.symbol=? AND i.order_id=? UNION ALL '.$fallback;
            $params=[...$keys,...$keys,$id];
        } else { $sql=$fallback;$params=$keys; }
        $q=$db->prepare($sql.' ORDER BY sequence');$q->execute($params);return $q;
    }

    /** Indexed byte/count metadata makes pagination independent of historical payload reads. */
    public static function summary(PDO $db,array $market,string $id):array
    {
        $out=['events'=>0,'bytes'=>0,'last_ms'=>0];$indexed=self::available($db);
        $keys=[...self::key($market),$id];
        if ($indexed) {
            foreach (['cycle_event_orders'=>'1','cycle_archive_orders'=>'events'] as $table=>$count) {
                $q=$db->prepare('SELECT SUM('.$count.') AS events,SUM(bytes) AS bytes,MAX(last_ms) AS last_ms
                    FROM '.$table.' WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?');
                $q->execute($keys);$row=$q->fetch(PDO::FETCH_ASSOC);
                $out['events']+=(int)$row['events'];$out['bytes']+=(int)$row['bytes'];$out['last_ms']=max($out['last_ms'],(int)$row['last_ms']);
            }
            // During bounded migration, the unindexed tail is filtered by exact order identity.
            $q=$db->prepare('SELECT e.phase,e.updated_at_ms FROM market_cycle_events e
                WHERE e.account_id=? AND e.exchange=? AND e.symbol=?
                AND e.sequence>(SELECT indexed_through FROM cycle_archive_state WHERE id=1)
                AND EXISTS (SELECT 1 FROM json_each(e.exchange_ids) j WHERE j.value=?)
                AND NOT EXISTS (SELECT 1 FROM cycle_event_orders i WHERE i.sequence=e.sequence AND i.order_id=?)');
            $q->execute([...$keys,$id]);
        } else { $q=self::active($db,$market,$id,false); }
        foreach ($q as $row) { ++$out['events'];$out['bytes']+=self::bytes($row);$out['last_ms']=max($out['last_ms'],(int)$row['updated_at_ms']); }
        $q->closeCursor();return $out;
    }

    public static function unpack(array $block):array
    {
        $payload=$block['payload'];
        $json=match($payload[0]??'') {
            'J'=>substr($payload,1),
            'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1)):false,
            default=>false,
        };
        if (!is_string($json) || !hash_equals($block['digest'],hash('sha256',$json))) {
            throw new RuntimeException('Cycle archive is damaged or requires PHP zlib.');
        }
        $rows=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows)>self::BATCH
            || (int)$rows[0]['sequence']!==(int)$block['id']) { throw new RuntimeException('Invalid cycle archive block.'); }
        return $rows;
    }

    /** Called only for requested orders. Active rows and archived blocks share one reader transaction. */
    public static function timeline(PDO $db,array $market,string $id):array
    {
        $indexed=self::available($db);$events=[];
        $put=static function(array $row)use(&$events):void {
            $sequence=(int)$row['sequence'];
            if (isset($events[$sequence])) { throw new RuntimeException('Overlapping cycle history.'); }
            $events[$sequence]=self::event($row);
        };
        $q=self::active($db,$market,$id,$indexed);foreach ($q as $row) { $put($row); }$q->closeCursor();
        if ($indexed) {
            $q=$db->prepare('SELECT b.* FROM cycle_archive_orders i JOIN cycle_event_archives b ON b.id=i.archive_id
                WHERE i.account_id=? AND i.exchange=? AND i.symbol=? AND i.order_id=? ORDER BY b.id');
            $q->execute([...self::key($market),$id]);
            foreach ($q as $block) {
                foreach (self::unpack($block) as $row) {
                    if (self::key($row)===self::key($market) && in_array($id,self::ids($row),true)) { $put($row); }
                }
            }
            $q->closeCursor();
        }
        ksort($events,SORT_NUMERIC);return array_values($events);
    }
}
