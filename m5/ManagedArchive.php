<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use PDO;
use RuntimeException;

/** Order identities stay queryable forever; closure receipts never authorize trading. */
final class ManagedArchive
{
    public const BATCH=64;
    public const BYTES=4194304;
    private const COLUMNS='account_id,exchange,symbol,order_id,client_id,role,parent_id,side,price,expires_at_ms';

    public static function install(PDO $db):void
    {
        if ((int)$db->query('PRAGMA user_version')->fetchColumn()===2) { return; }
        $db->beginTransaction();
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS managed_order_archives(
                account_id TEXT NOT NULL,exchange TEXT NOT NULL,symbol TEXT NOT NULL,order_id TEXT NOT NULL,
                payload BLOB NOT NULL,digest TEXT NOT NULL,
                PRIMARY KEY(account_id,exchange,symbol,order_id)) WITHOUT ROWID;
                CREATE TABLE IF NOT EXISTS managed_order_closures(
                account_id TEXT NOT NULL,exchange TEXT NOT NULL,symbol TEXT NOT NULL,order_id TEXT NOT NULL,
                identity_digest TEXT NOT NULL,status TEXT NOT NULL,reconciled_at_ms INTEGER NOT NULL,
                revision INTEGER NOT NULL,generation TEXT NOT NULL,
                PRIMARY KEY(account_id,exchange,symbol,order_id)) WITHOUT ROWID;
                CREATE TABLE IF NOT EXISTS managed_archive_cursors(
                account_id TEXT NOT NULL,exchange TEXT NOT NULL,symbol TEXT NOT NULL,
                evidence_after TEXT NOT NULL DEFAULT \'\',archive_after TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY(account_id,exchange,symbol)) WITHOUT ROWID;
                CREATE INDEX IF NOT EXISTS managed_orders_parent ON managed_orders(account_id,exchange,symbol,parent_id);
                CREATE TRIGGER IF NOT EXISTS managed_orders_reserved_insert BEFORE INSERT ON managed_orders
                WHEN EXISTS(SELECT 1 FROM managed_order_archives a WHERE a.account_id=NEW.account_id
                    AND a.exchange=NEW.exchange AND a.symbol=NEW.symbol AND a.order_id=NEW.order_id)
                BEGIN SELECT RAISE(ABORT,\'Archived exchange order identity already exists.\'); END;
                CREATE TRIGGER IF NOT EXISTS managed_orders_reserved_update BEFORE UPDATE OF account_id,exchange,symbol,order_id ON managed_orders
                WHEN EXISTS(SELECT 1 FROM managed_order_archives a WHERE a.account_id=NEW.account_id
                    AND a.exchange=NEW.exchange AND a.symbol=NEW.symbol AND a.order_id=NEW.order_id)
                BEGIN SELECT RAISE(ABORT,\'Archived exchange order identity already exists.\'); END;
                PRAGMA user_version=2');
            $db->commit();
        } catch (\Throwable $error) { $db->rollBack();throw $error; }
    }

    private static function key(array $m):array { return [$m['account_id'],$m['exchange'],$m['symbol']]; }
    private static function order(array $row):array
    {
        $out=[];foreach (explode(',',self::COLUMNS) as $column) { $out[$column]=$row[$column]; }
        $out['expires_at_ms']=(int)$out['expires_at_ms'];return $out;
    }
    private static function digest(array $row):string { return hash('sha256',json_encode(self::order($row),JSON_THROW_ON_ERROR)); }
    private static function transaction(PDO $db):void
    {
        if (!$db->inTransaction()) { throw new RuntimeException('Managed order maintenance requires a write transaction.'); }
    }

    /** One SQL statement gives readers a single snapshot, even during an atomic move. Legacy databases remain read-only. */
    public static function reader(PDO $db):Closure
    {
        $available=(bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='managed_order_archives'")->fetchColumn();
        $sql='SELECT '.self::COLUMNS.',NULL AS payload,NULL AS digest FROM managed_orders WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?';
        if ($available) {
            $sql.=' UNION ALL SELECT account_id,exchange,symbol,order_id,NULL,NULL,NULL,NULL,NULL,NULL,payload,digest
                FROM managed_order_archives WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?';
        }
        $q=$db->prepare($sql);
        return static function(array $m,string $id)use($q,$available):?array {
            $key=[...self::key($m),$id];$q->execute($available?[...$key,...$key]:$key);
            try {
                $row=$q->fetch(PDO::FETCH_ASSOC);
                if (!$row) { return null; }
                if ($q->fetch(PDO::FETCH_ASSOC)) { throw new RuntimeException('Conflicting active and archived order identities.'); }
                return $row['payload']===null?self::order($row):self::unpack($row)['order'];
            } finally { $q->closeCursor(); }
        };
    }

    public static function unpack(array $archive):array
    {
        $payload=$archive['payload'];
        $json=match(substr($payload,0,1)) {
            'J'=>substr($payload,1),'Z'=>function_exists('gzinflate')?gzinflate(substr($payload,1),self::BYTES):false,default=>false,
        };
        if (!is_string($json) || strlen($json)>self::BYTES || !hash_equals($archive['digest'],hash('sha256',$json))) {
            throw new RuntimeException('Invalid managed order archive.');
        }
        $data=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data['order']??null) || !is_bool($data['clustered']??null) || !is_array($data['closure']??null)
            || [...self::key($data['order']),$data['order']['order_id']]!==[...self::key($archive),$archive['order_id']]
            || !hash_equals($data['closure']['identity_digest']??'',self::digest($data['order']))) {
            throw new RuntimeException('Managed order archive identity mismatch.');
        }
        return $data;
    }

    private static function archived(PDO $db,array $m,string $id):?array
    {
        $q=$db->prepare('SELECT * FROM managed_order_archives WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?');
        $q->execute([...self::key($m),$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
    }

    public static function clustered(PDO $db,array $m,string $id):bool
    {
        $key=[...self::key($m),$id];
        $q=$db->prepare('SELECT NULL AS payload,NULL AS digest,account_id,exchange,symbol,order_id FROM clustered_backups
            WHERE account_id=? AND exchange=? AND symbol=? AND order_id=? UNION ALL
            SELECT payload,digest,account_id,exchange,symbol,order_id FROM managed_order_archives
            WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?');
        $q->execute([...$key,...$key]);
        try { while ($row=$q->fetch(PDO::FETCH_ASSOC)) { if ($row['payload']===null || self::unpack($row)['clustered']) { return true; } } }
        finally { $q->closeCursor(); }
        return false;
    }

    /** Restore before a live mutation/reference; a prior receipt cannot certify the renewed identity. */
    public static function restore(PDO $db,array $m,string $id):void
    {
        self::transaction($db);$key=[...self::key($m),$id];
        if ($archive=self::archived($db,$m,$id)) {
            $data=self::unpack($archive);$row=$data['order'];
            // Only Main can be a parent; reject corrupt recursive relationships rather than recurse without a bound.
            if ($row['parent_id']!==null) {
                $parent=(self::reader($db))($m,$row['parent_id']);
                if (!$parent || $parent['role']!=='main' || $parent['parent_id']!==null) { throw new RuntimeException('Missing archived Main identity.'); }
                self::restore($db,$m,$row['parent_id']);
            }
            $db->prepare('DELETE FROM managed_order_archives WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?')->execute($key);
            $db->prepare('INSERT INTO managed_orders('.self::COLUMNS.') VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(array_values(self::order($row)));
            if ($data['clustered']) { $db->prepare('INSERT OR IGNORE INTO clustered_backups VALUES(?,?,?,?)')->execute($key); }
        }
        $db->prepare('DELETE FROM managed_order_closures WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?')->execute($key);
    }

    /** Round-robin keyset scans prevent a protected/unproven prefix from starving later orders. */
    public static function candidates(PDO $db,array $m,string $cursor='evidence_after'):array
    {
        if (!in_array($cursor,['evidence_after','archive_after'],true)) { throw new RuntimeException('Invalid archive cursor.'); }
        $q=$db->prepare('SELECT '.$cursor.' FROM managed_archive_cursors WHERE account_id=? AND exchange=? AND symbol=?');
        $q->execute(self::key($m));$after=(string)$q->fetchColumn();$q->closeCursor();
        $size=implode('+',array_map(static fn($c)=>'COALESCE(length(CAST('.$c.' AS BLOB)),0)',explode(',',self::COLUMNS)));
        $q=$db->prepare('SELECT order_id AS scan_id,'.$size.' AS raw_bytes FROM managed_orders WHERE account_id=? AND exchange=? AND symbol=? AND order_id>? ORDER BY order_id LIMIT '.self::BATCH);
        $read=$db->prepare('SELECT order_id AS scan_id,* FROM managed_orders WHERE order_id=? AND account_id=? AND exchange=? AND symbol=?');
        $q->execute([...self::key($m),$after]);$rows=[];$bytes=0;$through='';
        try {
            while ($sizeRow=$q->fetch(PDO::FETCH_ASSOC)) {
                // Six bytes per source byte covers JSON escaping; never fetch an oversized legacy payload into PHP.
                if ((int)$sizeRow['raw_bytes']>intdiv(self::BYTES-4096,6)) { $through=(string)$sizeRow['scan_id'];continue; }
                $read->execute([$sizeRow['scan_id'],...self::key($m)]);$row=$read->fetch(PDO::FETCH_ASSOC);$read->closeCursor();
                if (!$row) { $through=(string)$sizeRow['scan_id'];continue; }
                $size=strlen(json_encode($row,JSON_THROW_ON_ERROR));
                if ($rows && $bytes+$size>self::BYTES-4096) { break; }
                $through=(string)$row['scan_id'];$rows[]=$row;$bytes+=$size;
            }
        } finally { $q->closeCursor(); }
        return ['rows'=>$rows,'through'=>$through];
    }

    private static function advance(PDO $db,array $m,string $cursor,string $through):void
    {
        $db->prepare('INSERT INTO managed_archive_cursors(account_id,exchange,symbol,'.$cursor.') VALUES(?,?,?,?)
            ON CONFLICT(account_id,exchange,symbol) DO UPDATE SET '.$cursor.'=excluded.'.$cursor)->execute([...self::key($m),$through]);
    }

    /** Only Comptability supplies these receipts after a fresh successful M3 apply, while financial/account ownership is held. */
    public static function certify(PDO $db,array $m,array $scan,array $terminal,int $at,array $generation):void
    {
        self::transaction($db);
        if (count($scan['rows'])>self::BATCH || $at<0 || !is_int($generation['revision']??null) || !is_string($generation['generation']??null)) {
            throw new RuntimeException('Invalid reconciliation receipt.');
        }
        $read=self::reader($db);
        $save=$db->prepare('INSERT INTO managed_order_closures VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT(account_id,exchange,symbol,order_id) DO UPDATE SET identity_digest=excluded.identity_digest,
            status=excluded.status,reconciled_at_ms=excluded.reconciled_at_ms,revision=excluded.revision,generation=excluded.generation');
        foreach ($scan['rows'] as $row) {
            $id=$row['order_id'];$status=$terminal[$id]??null;
            if (self::key($row)!==self::key($m)) { throw new RuntimeException('Reconciliation receipt scope mismatch.'); }
            $db->prepare('DELETE FROM managed_order_closures WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?')->execute([...self::key($m),$id]);
            if (!in_array($status,['filled','cancelled','expired','rejected'],true)) { continue; }
            $current=$read($m,$id);
            if ($current===null || self::digest($row)!==self::digest($current) || self::archived($db,$m,$id)!==null) { continue; }
            $save->execute([...self::key($m),$id,self::digest($row),$status,$at,$generation['revision'],$generation['generation']]);
        }
        self::advance($db,$m,'evidence_after',$scan['through']);
    }

    /** Same transaction as the cycle fence: bounded rows/bytes, with no exchange or accounting I/O. */
    public static function maintain(PDO $db,array $m):int
    {
        self::transaction($db);
        $q=$db->prepare('SELECT slot,phase FROM market_cycles WHERE account_id=? AND exchange=? AND symbol=?');
        $q->execute(self::key($m));$cycle=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$cycle || !in_array($cycle['phase'],['complete','awaiting_evaluation'],true)) { return 0; }
        // Until legacy cycle indexing catches up, defer rather than repeatedly scan raw event history.
        if (!(bool)$db->query('SELECT indexed_through>=(SELECT COALESCE(MAX(sequence),0) FROM market_cycle_events) FROM cycle_archive_state WHERE id=1')->fetchColumn()) { return 0; }
        $scan=self::candidates($db,$m,'archive_after');$moved=0;$bytes=0;
        $proof=$db->prepare('SELECT * FROM managed_order_closures WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?');
        $parent=$db->prepare('SELECT 1 FROM managed_orders WHERE account_id=? AND exchange=? AND symbol=? AND parent_id=? LIMIT 1');
        $protected=$db->prepare("SELECT 1 FROM cycle_event_orders i JOIN market_cycle_events e ON e.sequence=i.sequence
            WHERE i.account_id=? AND i.exchange=? AND i.symbol=? AND i.order_id=?
            AND (e.slot=? OR (SELECT last.phase FROM market_cycle_events last WHERE last.account_id=e.account_id
                AND last.exchange=e.exchange AND last.symbol=e.symbol AND last.slot=e.slot ORDER BY last.sequence DESC LIMIT 1)
                NOT IN ('complete','awaiting_evaluation')) LIMIT 1");
        $previous='';
        foreach ($scan['rows'] as $row) {
            $before=$previous;$previous=$row['order_id'];
            $key=[...self::key($m),$row['order_id']];$proof->execute($key);$closure=$proof->fetch(PDO::FETCH_ASSOC);$proof->closeCursor();
            if (!$closure || !hash_equals($closure['identity_digest'],self::digest($row))) { continue; }
            $parent->execute($key);$hasChild=(bool)$parent->fetchColumn();$parent->closeCursor();if ($hasChild) { continue; }
            $protected->execute([...$key,$cycle['slot']]);$needed=(bool)$protected->fetchColumn();$protected->closeCursor();if ($needed) { continue; }
            $json=json_encode(['order'=>self::order($row),'clustered'=>self::clustered($db,$m,$row['order_id']),'closure'=>$closure],JSON_THROW_ON_ERROR);
            if ($bytes+strlen($json)>self::BYTES) { $scan['through']=$before;break; }
            $bytes+=strlen($json);$packed=function_exists('gzdeflate')?gzdeflate($json,6):false;
            $payload=$packed!==false && strlen($packed)<strlen($json)?'Z'.$packed:'J'.$json;
            $save=$db->prepare('INSERT INTO managed_order_archives VALUES(?,?,?,?,?,?)');
            foreach ($key as $i=>$value) { $save->bindValue($i+1,$value); }
            $save->bindValue(5,$payload,PDO::PARAM_LOB);$save->bindValue(6,hash('sha256',$json));$save->execute();
            foreach (['clustered_backups','managed_order_closures','managed_orders'] as $table) {
                $db->prepare('DELETE FROM '.$table.' WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?')->execute($key);
            }
            ++$moved;
        }
        self::advance($db,$m,'archive_after',$scan['through']);return $moved;
    }
}
