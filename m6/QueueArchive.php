<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Closure;
use PDO;
use RuntimeException;
use Trademinator\Client\M4\Archive;
use Trademinator\Client\M5\ManagedArchive;

/** Lossless queue telemetry. Never an input to execution or financial reconciliation. */
final class QueueArchive
{
    public const BATCH=64;
    public const BYTES=4194304;
    private const FIELDS=['positions'=>['account','symbol','id','at_ms','initial','current_json'],
        'origins'=>['simulation','order_id','original_eta','original_ahead']];

    private static function keys(string $kind):array
    {
        return match($kind) {'positions'=>['account','symbol','id'],'origins'=>['simulation','order_id'],default=>throw new RuntimeException('Unknown queue record kind.')};
    }
    private static function scope(string $kind,array $row):array
    {
        return $kind==='positions'?[$row['account'],$row['symbol'],(string)$row['id']]:[$row['simulation'],'',(string)$row['order_id']];
    }
    public static function open(string $path,bool $write=false):?PDO
    {
        if (is_link(dirname($path)) || !is_dir(dirname($path)) || (!$write && !is_file($path))) { return null; }
        foreach (['','-wal','-shm','-journal'] as $suffix) { if (is_link($path.$suffix)) { throw new RuntimeException('Unsafe queue telemetry path.'); } }
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS=>$write?(PDO::SQLITE_OPEN_READWRITE|PDO::SQLITE_OPEN_CREATE):PDO::SQLITE_OPEN_READONLY]);
        $db->exec('PRAGMA busy_timeout=0; PRAGMA trusted_schema=OFF');
        if ($write) { chmod($path,0600);$db->exec('PRAGMA journal_mode=WAL'); \Trademinator\Client\M1\SqliteMaintenance::configure($db); }
        return $db;
    }
    public static function install(PDO $db,string $kind):void
    {
        self::keys($kind);
        $db->exec($kind==='positions'?'CREATE TABLE IF NOT EXISTS positions(account TEXT,symbol TEXT,id TEXT,at_ms INTEGER,initial TEXT,current_json TEXT,PRIMARY KEY(account,symbol,id))':
            'CREATE TABLE IF NOT EXISTS origins(simulation TEXT,order_id TEXT,original_eta INTEGER,original_ahead TEXT,PRIMARY KEY(simulation,order_id))');
        $db->exec('CREATE TABLE IF NOT EXISTS queue_archives(kind TEXT,scope TEXT,market TEXT,order_id TEXT,payload BLOB NOT NULL,digest TEXT NOT NULL,
            PRIMARY KEY(kind,scope,market,order_id)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS queue_archive_cursor(kind TEXT PRIMARY KEY,scope TEXT,market TEXT,order_id TEXT) WITHOUT ROWID');
        $db->prepare("INSERT OR IGNORE INTO queue_archive_cursor VALUES(?,'','','')")->execute([$kind]);
    }
    private static function available(PDO $db):bool
    {
        return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE name='queue_archives' AND type='table'")->fetchColumn();
    }
    private static function decode(array $row,string $kind,array $scope):array
    {
        $payload=$row['payload'];
        $json=match(substr($payload,0,1)) {'J'=>substr($payload,1),'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1),self::BYTES):false,default=>false};
        if (!is_string($json) || strlen($json)>self::BYTES || !hash_equals($row['digest'],hash('sha256',$json))) { throw new QueueArchiveException('Damaged queue estimate archive.'); }
        try { $data=json_decode($json,true,32,JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new QueueArchiveException('Invalid queue estimate JSON.',0,$error); }
        if (!is_array($data) || array_keys($data)!==self::FIELDS[$kind] || self::scope($kind,$data)!==$scope) { throw new QueueArchiveException('Queue estimate archive identity mismatch.'); }
        return $data;
    }
    /** Prepared exact-key union: no full simulation collection and no gap during concurrent moves. */
    public static function reader(PDO $db,string $kind):Closure
    {
        $keys=self::keys($kind);$columns=self::FIELDS[$kind];$archived=self::available($db);
        $sql='SELECT '.implode(',',$columns).',NULL AS payload,NULL AS digest FROM '.$kind.' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'=?',$keys));
        if ($archived) { $sql.=' UNION ALL SELECT '.implode(',',array_fill(0,count($columns),'NULL')).',payload,digest FROM queue_archives WHERE kind=? AND scope=? AND market=? AND order_id=?'; }
        $q=$db->prepare($sql);$upgraded=null;
        return static function(array $key)use($db,$q,$kind,$columns,$archived,&$upgraded):?array {
            if ($upgraded!==null) { return $upgraded($key); }
            $scope=$kind==='positions'?[$key[0],$key[1],(string)$key[2]]:[$key[0],'',(string)$key[1]];
            $q->execute($archived?[...$key,$kind,...$scope]:$key);
            try {
                $row=$q->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $q->closeCursor();
                    // A reader prepared before the additive migration must not miss a later move.
                    if (!$archived && self::available($db)) { $upgraded=self::reader($db,$kind);return $upgraded($key); }
                    return null;
                }
                if ($q->fetch(PDO::FETCH_ASSOC)) { throw new QueueArchiveException('Overlapping queue estimate history.'); }
                return $row['payload']!==null?self::decode($row,$kind,$scope):array_intersect_key($row,array_flip($columns));
            } finally { $q->closeCursor(); }
        };
    }
    private static function transaction(PDO $db,string $kind,callable $work):mixed
    {
        $db->beginTransaction();
        try {
            $db->prepare('UPDATE queue_archive_cursor SET order_id=order_id WHERE kind=?')->execute([$kind]);
            $result=$work();$db->commit();return $result;
        } catch (\Throwable $error) { $db->rollBack();throw $error; }
    }
    /** An observed ID can reappear after recovery; restore its first observation before updating. */
    public static function write(PDO $db,string $kind,array $row):void
    {
        self::transaction($db,$kind,function()use($db,$kind,$row):void {
            $scope=self::scope($kind,$row);$q=$db->prepare('SELECT payload,digest FROM queue_archives WHERE kind=? AND scope=? AND market=? AND order_id=?');
            $q->execute([$kind,...$scope]);$old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            $columns=self::FIELDS[$kind];$insert='INSERT INTO '.$kind.'('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')';
            if ($old) {
                $original=self::decode($old,$kind,$scope);
                $db->prepare($insert)->execute(array_values($original));
                $db->prepare('DELETE FROM queue_archives WHERE kind=? AND scope=? AND market=? AND order_id=?')->execute([$kind,...$scope]);
            }
            $sql=$insert.($kind==='positions'?' ON CONFLICT(account,symbol,id) DO UPDATE SET at_ms=excluded.at_ms,current_json=excluded.current_json WHERE excluded.at_ms>positions.at_ms':
                ' ON CONFLICT(simulation,order_id) DO NOTHING');
            $db->prepare($sql)->execute(array_map(fn($c)=>$row[$c],$columns));
        });
    }
    /** A single writer transaction stages at most 64 records and 4 MiB, including cursor progress. */
    public static function compact(PDO $db,string $kind,callable $eligible):array
    {
        return self::transaction($db,$kind,function()use($db,$kind,$eligible):array {
            $keys=self::keys($kind);$columns=self::FIELDS[$kind];
            $q=$db->prepare('SELECT scope,market,order_id FROM queue_archive_cursor WHERE kind=?');$q->execute([$kind]);$cursor=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            $after=$kind==='positions'?array_values($cursor):[$cursor['scope'],$cursor['order_id']];
            $size=implode('+',array_map(fn($c)=>'COALESCE(length(CAST('.$c.' AS BLOB)),0)',$columns));
            $q=$db->prepare('SELECT '.implode(',',$keys).','.$size.' AS raw_bytes FROM '.$kind.' WHERE ('.implode(',',$keys).')>('.implode(',',array_fill(0,count($keys),'?')).') ORDER BY '.implode(',',$keys).' LIMIT '.self::BATCH);
            $q->execute($after);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            $read=self::reader($db,$kind);$through=['','',''];$moved=$bytes=$scanned=0;
            foreach ($candidates as $candidate) {
                $key=array_map(fn($k)=>(string)$candidate[$k],$keys);$scope=$kind==='positions'?$key:[$key[0],'',$key[1]];
                if ((int)$candidate['raw_bytes']>intdiv(self::BYTES-1024,6)) { $through=$scope;++$scanned;continue; }
                $row=$read($key);if (!$row) { $through=$scope;++$scanned;continue; }
                $json=json_encode($row,JSON_THROW_ON_ERROR);
                if ($bytes+strlen($json)>self::BYTES) { break; }
                $bytes+=strlen($json);$through=$scope;++$scanned;
                if (!$eligible($row)) { continue; }
                $packed=function_exists('gzdeflate')?gzdeflate($json,6):false;$payload=$packed!==false && strlen($packed)<strlen($json)?'Z'.$packed:'J'.$json;
                $save=$db->prepare('INSERT INTO queue_archives VALUES(?,?,?,?,?,?)');
                foreach ([$kind,...$scope] as $i=>$value) { $save->bindValue($i+1,$value); }
                $save->bindValue(5,$payload,PDO::PARAM_LOB);$save->bindValue(6,hash('sha256',$json));$save->execute();
                $db->prepare('DELETE FROM '.$kind.' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'=?',$keys)))->execute($key);++$moved;
            }
            $db->prepare('UPDATE queue_archive_cursor SET scope=?,market=?,order_id=? WHERE kind=?')->execute([...$through,$kind]);
            return ['scanned'=>$scanned,'archived'=>$moved];
        });
    }
    /** Reuse durable managed-order closure evidence; absence from the financial ledger proves nothing. */
    public static function liveEvidence(PDO $journal):Closure
    {
        $available=(bool)$journal->query("SELECT 1 FROM sqlite_master WHERE name='managed_order_archives'")->fetchColumn();
        if (!$available) { return static fn(array $row):bool=>false; }
        $q=$journal->prepare("SELECT a.* FROM market_cycles c CROSS JOIN managed_order_archives a USING(account_id,exchange,symbol)
            WHERE c.account_id=? AND c.symbol=? AND a.order_id=? AND c.phase IN ('complete','awaiting_evaluation')
            AND NOT EXISTS(SELECT 1 FROM managed_orders m WHERE m.account_id=a.account_id AND m.exchange=a.exchange AND m.symbol=a.symbol AND m.order_id=a.order_id)");
        return static function(array $row)use($q):bool {
            $q->execute([$row['account'],$row['symbol'],$row['id']]);
            try { $found=$q->fetch(PDO::FETCH_ASSOC);if (!$found || $q->fetch(PDO::FETCH_ASSOC)) { return false; }$data=ManagedArchive::unpack($found);
                return in_array($data['closure']['status'],['filled','cancelled','expired','rejected'],true);
            } finally { $q->closeCursor(); }
        };
    }
    /** Only immutable archived paper orders qualify. Live-tail, missing and other-simulation IDs stay active. */
    public static function paperEvidence(PDO $paper):Closure
    {
        if (!(bool)$paper->query("SELECT 1 FROM sqlite_master WHERE name='archived_state'")->fetchColumn()) { return static fn(array $row):bool=>false; }
        $q=$paper->prepare("SELECT a.payload,a.digest FROM runs r JOIN archived_state a ON a.run_id=r.id
            WHERE r.simulation_uuid=? AND a.kind='orders' AND a.item_key=?");
        return static function(array $row)use($q):bool {
            $q->execute([$row['simulation'],$row['order_id']]);
            try { $found=$q->fetch(PDO::FETCH_ASSOC);if (!$found || $q->fetch(PDO::FETCH_ASSOC)) { return false; }
                $order=json_decode(Archive::unpack($found['payload'],$found['digest']),true,32,JSON_THROW_ON_ERROR);
                return ($order['id']??null)===$row['order_id'] && isset($order['closed_at_ms'])
                    && in_array($order['status']??null,['filled','cancelled','expired','rejected'],true);
            } finally { $q->closeCursor(); }
        };
    }
    /** Existing background maintenance worker only; two independently atomic bounded databases. */
    public static function maintain(string $dir):array
    {
        $result=[];
        foreach (['positions'=>['live','live/live-orders.sqlite','liveEvidence'],'origins'=>['paper','paper/paper.sqlite','paperEvidence']] as $kind=>[$folder,$source,$factory]) {
            $file=$dir.'/'.$folder.'/queue-estimates.sqlite';
            if (!is_file($file)) { continue; }
            $evidence=self::open($dir.'/'.$source);if (!$evidence) { continue; }
            $evidence->beginTransaction();
            try {
                $eligible=self::$factory($evidence);$db=self::open($file,true);self::install($db,$kind);
                $result[$kind]=self::compact($db,$kind,$eligible);
            } finally { $evidence->rollBack(); }
        }
        return $result;
    }
}
