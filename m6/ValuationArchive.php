<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use PDO;
use RuntimeException;
use Throwable;

/** Lossless reporting evidence; never a trading or reconciliation input. */
final class ValuationArchive
{
    public const BATCH=128;
    public const BYTES=4194304;
    public const HOT_MS=86400000;
    private const COLUMNS='scope,ms,digest,event,usd,payload';

    private static function available(PDO $db):bool
    {
        return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='valuation_archives'")->fetchColumn();
    }

    /** Additive, atomic installation. The time index is built once, never per maintenance pass. */
    public static function install(PDO $db):void
    {
        if (self::available($db)) { return; }
        $db->beginTransaction();
        try {
            $db->exec('CREATE TABLE valuation_archives (
                scope TEXT NOT NULL,ms INTEGER NOT NULL,payload BLOB NOT NULL,digest TEXT NOT NULL,
                bytes INTEGER NOT NULL CHECK(bytes BETWEEN 1 AND '.self::BYTES.'),
                PRIMARY KEY(scope,ms)) WITHOUT ROWID;
                CREATE TABLE valuation_archive_cursor (
                    id INTEGER PRIMARY KEY CHECK(id=1),after_ms INTEGER,after_scope TEXT);
                INSERT INTO valuation_archive_cursor VALUES(1,NULL,NULL);
                CREATE INDEX valuation_archive_scan ON valuations(ms,scope);
                CREATE TRIGGER valuation_reserved_insert BEFORE INSERT ON valuations
                    WHEN EXISTS(SELECT 1 FROM valuation_archives a WHERE a.scope=NEW.scope AND a.ms=NEW.ms)
                    BEGIN SELECT RAISE(ABORT,\'Archived valuation identity already exists.\'); END;
                CREATE TRIGGER valuation_reserved_update BEFORE UPDATE OF scope,ms ON valuations
                    WHEN EXISTS(SELECT 1 FROM valuation_archives a WHERE a.scope=NEW.scope AND a.ms=NEW.ms)
                    BEGIN SELECT RAISE(ABORT,\'Archived valuation identity already exists.\'); END;');
            $db->commit();
        } catch (Throwable $error) { $db->rollBack();throw $error; }
    }

    private static function encode(array $row):string
    {
        return json_encode($row,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function decode(array $row):array
    {
        $payload=$row['archive_payload'];
        $json=match(substr($payload,0,1)) {
            'J'=>substr($payload,1),
            'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1),self::BYTES):false,
            default=>false,
        };
        if (!is_string($json) || strlen($json)>self::BYTES || strlen($json)!==$row['archive_bytes']
            || !hash_equals($row['archive_digest'],hash('sha256',$json))) {
            throw new RuntimeException('Damaged valuation archive.');
        }
        $saved=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($saved) || array_keys($saved)!==explode(',',self::COLUMNS)
            || $saved['scope']!==$row['scope'] || $saved['ms']!==$row['ms']
            || !is_string($saved['payload']) || !is_string($saved['digest'])
            || !in_array($saved['event'],[0,1],true)
            || ($saved['usd']!==null && !is_float($saved['usd']) && !is_int($saved['usd']))) {
            throw new RuntimeException('Invalid valuation archive identity or evidence.');
        }
        return $saved;
    }

    /** One finite pass, including protected/oversized rows in the scan budget. Caller installs first. */
    public static function compact(PDO $db,int $now):array
    {
        if ($now<0) { throw new RuntimeException('Invalid valuation maintenance time.'); }
        $db->beginTransaction();
        try {
            // Acquire the writer before reading eligibility; observations cannot race a move.
            $db->exec('UPDATE valuation_archive_cursor SET id=id WHERE id=1');
            $cursor=$db->query('SELECT after_ms,after_scope FROM valuation_archive_cursor WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if (!$cursor) { throw new RuntimeException('Missing valuation archive cursor.'); }
            $sql='SELECT scope,ms,length(CAST(payload AS BLOB)) AS bytes FROM valuations INDEXED BY valuation_archive_scan WHERE ms<?';
            $params=[$now-self::HOT_MS];
            if ($cursor['after_ms']!==null) { $sql.=' AND (ms,scope)>(?,?)';array_push($params,$cursor['after_ms'],$cursor['after_scope']); }
            $q=$db->prepare($sql.' ORDER BY ms,scope LIMIT '.self::BATCH);$q->execute($params);
            $candidates=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            $scanned=$archived=$bytes=$pinned=$oversized=0;
            $current=$db->prepare('SELECT ms FROM current WHERE scope=?');
            $load=$db->prepare('SELECT '.self::COLUMNS.' FROM valuations WHERE scope=? AND ms=?');
            $save=$db->prepare('INSERT INTO valuation_archives VALUES(?,?,?,?,?)');
            $delete=$db->prepare('DELETE FROM valuations WHERE scope=? AND ms=?');
            foreach ($candidates as $candidate) {
                $current->execute([$candidate['scope']]);$head=$current->fetchColumn();$current->closeCursor();
                if ($head!==false && (int)$head===$candidate['ms']) { ++$pinned; }
                elseif ($candidate['bytes']>self::BYTES) { ++$oversized; }
                else {
                    $load->execute([$candidate['scope'],$candidate['ms']]);$row=$load->fetch(PDO::FETCH_ASSOC);$load->closeCursor();
                    if (!$row) { throw new RuntimeException('Valuation archive source disappeared.'); }
                    $json=self::encode($row);$size=strlen($json);
                    if ($size>self::BYTES) { ++$oversized; }
                    elseif ($bytes+$size>self::BYTES) { break; }
                    else {
                        $packed=function_exists('gzdeflate')?gzdeflate($json,6):false;
                        $payload=$packed!==false && strlen($packed)<$size?'Z'.$packed:'J'.$json;
                        $save->bindValue(1,$row['scope']);$save->bindValue(2,$row['ms'],PDO::PARAM_INT);
                        $save->bindValue(3,$payload,PDO::PARAM_LOB);$save->bindValue(4,hash('sha256',$json));
                        $save->bindValue(5,$size,PDO::PARAM_INT);$save->execute();
                        $delete->execute([$row['scope'],$row['ms']]);
                        if ($delete->rowCount()!==1) { throw new RuntimeException('Valuation archive source disappeared.'); }
                        ++$archived;$bytes+=$size;
                    }
                }
                ++$scanned;$cursor=['after_ms'=>$candidate['ms'],'after_scope'=>$candidate['scope']];
            }
            // Wrapping is its own finite pass. Skipped heads become eligible when a scope advances.
            if (!$candidates) { $cursor=['after_ms'=>null,'after_scope'=>null]; }
            $db->prepare('UPDATE valuation_archive_cursor SET after_ms=?,after_scope=? WHERE id=1')->execute(array_values($cursor));
            $db->commit();
            return compact('scanned','archived','bytes','pinned','oversized')+['wrapped'=>!$candidates];
        } catch (Throwable $error) { $db->rollBack();throw $error; }
    }

    /** Preserve the existing upsert semantics even if a historical identity is revisited. */
    public static function write(PDO $db,array $values):void
    {
        if (!$db->inTransaction()) { throw new RuntimeException('Valuation updates require a transaction.'); }
        [$scope,$ms]=$values;
        $q=$db->prepare('SELECT scope,ms,payload AS archive_payload,digest AS archive_digest,bytes AS archive_bytes
            FROM valuation_archives WHERE scope=? AND ms=?');$q->execute([$scope,$ms]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if ($row) {
            self::decode($row);
            $q=$db->prepare('SELECT 1 FROM valuations WHERE scope=? AND ms=?');$q->execute([$scope,$ms]);
            $overlap=$q->fetchColumn();$q->closeCursor();
            if ($overlap) { throw new RuntimeException('Overlapping valuation history.'); }
            $db->prepare('DELETE FROM valuation_archives WHERE scope=? AND ms=?')->execute([$scope,$ms]);
        }
        $db->prepare('INSERT OR REPLACE INTO valuations('.self::COLUMNS.') VALUES(?,?,?,?,?,?)')->execute($values);
    }

    private static function select(bool $archive,string $where,bool $current):string
    {
        $sql='SELECT '.self::COLUMNS.',NULL AS archive_payload,NULL AS archive_digest,NULL AS archive_bytes,0 AS source FROM valuations WHERE '.$where;
        if ($archive) { $sql.=' UNION ALL SELECT scope,ms,NULL,NULL,NULL,NULL,payload,digest,bytes,1 FROM valuation_archives WHERE '.$where; }
        if ($current) { $sql.=' UNION ALL SELECT scope,ms,digest,NULL,NULL,payload,NULL,NULL,NULL,2 FROM current WHERE '.$where; }
        return $sql;
    }

    /** Scope/date predicates apply before decoding. A read snapshot also covers concurrent first installation. */
    public static function range(PDO $db,string $scope,int $from,int $to,bool $current=false):iterable
    {
        $owned=!$db->inTransaction();if ($owned) { $db->beginTransaction(); }
        $q=null;
        try {
            $archive=self::available($db);$args=[$scope,$from,$to];
            $q=$db->prepare(self::select($archive,'scope=? AND ms>=? AND ms<?',$current).' ORDER BY ms,source');
            $q->execute(array_merge(...array_fill(0,1+(int)$archive+(int)$current,$args)));
            $previous=null;
            while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                $isCurrent=$row['source']===2;
                if ($row['archive_payload']!==null) { $row=self::decode($row); }
                else { unset($row['archive_payload'],$row['archive_digest'],$row['archive_bytes'],$row['source']); }
                if ($previous!==null && $row['ms']===$previous['ms']) {
                    if (!$isCurrent || $row['payload']!==$previous['payload'] || $row['digest']!==$previous['digest']) {
                        throw new RuntimeException('Overlapping valuation history.');
                    }
                    continue; // Current is the same observation, not an extra return interval.
                }
                if ($previous!==null) { yield $previous; }
                $previous=$row;
            }
            if ($previous!==null) { yield $previous; }
        } finally { $q?->closeCursor();if ($owned && $db->inTransaction()) { $db->rollBack(); } }
    }

    /** Same inclusive historical-price window as before; never decode unrelated samples. */
    public static function latest(PDO $db,string $scope,int $from,int $to):?array
    {
        $owned=!$db->inTransaction();if ($owned) { $db->beginTransaction(); }
        $q=null;
        try {
            $archive=self::available($db);$args=[$scope,$from,$to];
            $q=$db->prepare(self::select($archive,'scope=? AND ms>=? AND ms<=?',false).' ORDER BY ms DESC LIMIT 2');
            $q->execute($archive?[...$args,...$args]:$args);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row) { return null; }
            $next=$q->fetch(PDO::FETCH_ASSOC);
            if ($next && $next['ms']===$row['ms']) { throw new RuntimeException('Overlapping valuation history.'); }
            if ($row['archive_payload']!==null) { return self::decode($row); }
            unset($row['archive_payload'],$row['archive_digest'],$row['archive_bytes'],$row['source']);return $row;
        } finally { $q?->closeCursor();if ($owned && $db->inTransaction()) { $db->rollBack(); } }
    }
}
