<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use PDO;
use RuntimeException;
use Throwable;

/** Compressed, lossless history in the same transaction/durability domain as live state. */
final class Archive
{
    public const LIVE_EVENTS = 12000;
    public const INTERVAL = 256;
    public const BATCH = 512;
    public const TAIL = 128;
    private const KINDS = ['orders','fills','decisions','gaps','lots'];

    public static function install(PDO $db):void
    {
        HistoryReader::install($db);
        $db->exec('CREATE TABLE IF NOT EXISTS archived_events (
            run_id TEXT NOT NULL,sequence INTEGER NOT NULL,id TEXT NOT NULL,digest TEXT NOT NULL,payload BLOB NOT NULL,
            PRIMARY KEY(run_id,id),UNIQUE(run_id,sequence));
            CREATE TABLE IF NOT EXISTS archived_state (
            run_id TEXT NOT NULL,kind TEXT NOT NULL,position INTEGER NOT NULL,item_key TEXT NOT NULL,
            digest TEXT NOT NULL,payload BLOB NOT NULL,PRIMARY KEY(run_id,kind,position),UNIQUE(run_id,kind,item_key));');
    }

    private static function pack(string $json):string
    {
        $compressed=function_exists('gzdeflate')?gzdeflate($json,6):false;
        return $compressed!==false && strlen($compressed)<strlen($json)?'Z'.$compressed:'J'.$json;
    }

    public static function unpack(string $payload,string $digest):string
    {
        $json=match($payload[0]??'') {
            'J'=>substr($payload,1),
            'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1),1048576):false,
            default=>false,
        };
        if (!is_string($json) || !hash_equals($digest,hash('sha256',$json))) {
            throw new RuntimeException('Paper archive is missing, damaged, or requires PHP zlib.');
        }
        return $json;
    }

    /** Count includes archived records, so compaction never reuses an order/fill/lot identity. */
    public static function count(array $state,string $kind):int
    {
        return ($state['_history']['removed'][$kind]??0)+count($state[$kind]);
    }

    /** Preserve PHP insertion order when a retained Backup moves behind a new Main. */
    public static function orderAdded(array &$state,string $id):void
    {
        if (isset($state['_history'])) {
            $state['_history']['order_positions'][$id]=$state['_history']['next_order_position']++;
        }
    }

    public static function orderRemoved(array &$state,string $id):void
    {
        unset($state['_history']['order_positions'][$id]);
    }

    /** Read state and its archived parts under one SQLite snapshot, including for UI readers. */
    public static function read(PDO $db,string $id,bool $full=true):?array
    {
        $own=!$db->inTransaction();
        if ($own) { $db->beginTransaction(); }
        try {
            $q=$db->prepare('SELECT * FROM runs WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if ($row) {
                $row['state']=json_decode($row['state'],true,512,JSON_THROW_ON_ERROR);
                $row['config']=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
                if (($row['resolved_config']??null)!==null) { $row['resolved_config']=json_decode($row['resolved_config'],true,512,JSON_THROW_ON_ERROR); }
                if ($full && isset($row['state']['_history'])) {
                    $positions=$row['state']['_history']['order_positions'];
                    foreach (self::KINDS as $kind) {
                        $q=$db->prepare('SELECT position,item_key,digest,payload FROM archived_state WHERE run_id=? AND kind=? ORDER BY position');
                        $q->execute([$id,$kind]);$count=0;
                        while ($item=$q->fetch(PDO::FETCH_ASSOC)) {
                            $key=$kind==='orders'?$item['item_key']:(int)$item['item_key'];
                            if (array_key_exists($key,$row['state'][$kind])) { throw new RuntimeException('Overlapping paper history.'); }
                            $row['state'][$kind][$key]=json_decode(self::unpack($item['payload'],$item['digest']),true,512,JSON_THROW_ON_ERROR);++$count;
                            if ($kind==='orders') { $positions[$key]=(int)$item['position']; }
                        }
                        $q->closeCursor();
                        if ($count!==($row['state']['_history']['removed'][$kind]??0)) { throw new RuntimeException('Incomplete paper state archive.'); }
                        if ($kind==='orders') { uksort($row['state'][$kind],static fn($a,$b)=>$positions[$a]<=>$positions[$b]); }
                        else { ksort($row['state'][$kind],SORT_NUMERIC);$row['state'][$kind]=array_values($row['state'][$kind]); }
                    }
                    unset($row['state']['_history']);
                }
            }
            if ($own) { $db->commit(); }
            return $row?:null;
        } catch (Throwable $e) { if ($own && $db->inTransaction()) { $db->rollBack(); }throw $e; }
    }

    /** Caller owns Store's writer gate and SQL transaction. Never changes financial values. */
    public static function compact(PDO $db,string $id,array $state):array
    {
        HistoryReader::backfill($db,$id);
        if (!isset($state['_history'])) {
            $positions=[];foreach (array_keys($state['orders']) as $i=>$key) { $positions[$key]=$i; }
            $state['_history']=['removed'=>array_fill_keys(self::KINDS,0),'last_sequence'=>0,
                'order_positions'=>$positions,'next_order_position'=>count($positions)];
        }
        $state['_history']['last_sequence']=$state['sequence'];
        $pin=[];
        foreach ($state['orders'] as $key=>$order) { if (Engine::open($order)) { $pin[$key]=true; } }
        foreach ($state['pending'] as $pending) {
            foreach (array_merge(array_values($pending['keep']??[]),$pending['cancel']??[]) as $key) { $pin[$key]=true; }
        }
        // A closed Main can still gate an open Backup; retain its ancestor chain.
        foreach (array_keys($pin) as $key) {
            $seen=[];
            while (isset($state['orders'][$key]['parent'])) {
                $key=$state['orders'][$key]['parent'];
                if (isset($seen[$key])) { throw new RuntimeException('Cyclic paper order parent.'); }
                $seen[$key]=true;$pin[$key]=true;
            }
        }
        $lots=[];
        foreach ($state['orders'] as $key=>$order) {
            if (isset($pin[$key])) { foreach ($order['allocations']??[] as $i=>$amount) { $lots[$i]=true; } }
        }
        $save=$db->prepare('INSERT INTO archived_state VALUES(?,?,?,?,?,?)');
        foreach (self::KINDS as $kind) {
            $keep=[];
            if (in_array($kind,['fills','decisions','gaps'],true)) {
                foreach (array_slice(array_keys($state[$kind]),-self::TAIL) as $key) { $keep[$key]=true; }
                if ($kind!=='fills') {
                    $last=[];foreach ($state[$kind] as $key=>$item) { $last[$item['symbol']]=$key; }
                    foreach ($last as $key) { $keep[$key]=true; }
                }
            }
            $moved=0;$bytes=0;
            foreach ($state[$kind] as $key=>$item) {
                if (isset($keep[$key]) || ($kind==='orders' && isset($pin[$key]))
                    || ($kind==='lots' && (isset($lots[$key]) || Decimal::cmp($item['remaining'],'0')!==0))) { continue; }
                $json=json_encode($item,JSON_THROW_ON_ERROR);
                if (strlen($json)>1048576) { continue; }
                if ($moved>=self::BATCH || $bytes+strlen($json)>4194304) { break; }
                if ($kind==='orders' && !preg_match('/^order-[1-9][0-9]*$/D',(string)$key)) { throw new RuntimeException('Unknown paper order identity.'); }
                $position=$kind==='orders'?$state['_history']['order_positions'][$key]:(int)$key;
                $save->execute([$id,$kind,$position,(string)$key,hash('sha256',$json),self::pack($json)]);
                HistoryReader::index($db,$id,$kind,$position,$item);
                unset($state[$kind][$key]);++$state['_history']['removed'][$kind];++$moved;$bytes+=strlen($json);
                if ($kind==='orders') { self::orderRemoved($state,$key); }
            }
        }
        $read=$db->prepare('SELECT * FROM events WHERE run_id=? AND sequence<=? AND length(payload)<=1048576 ORDER BY sequence LIMIT '.self::BATCH);
        $read->execute([$id,$state['sequence']-self::LIVE_EVENTS]);$rows=[];$bytes=0;
        while ($row=$read->fetch(PDO::FETCH_ASSOC)) {
            $bytes+=strlen($row['payload']);if ($bytes>4194304) { break; }$rows[]=$row;
        }
        $read->closeCursor();
        $save=$db->prepare('INSERT INTO archived_events VALUES(?,?,?,?,?)');
        $delete=$db->prepare('DELETE FROM events WHERE run_id=? AND id=?');
        foreach ($rows as $row) {
            $save->execute([$id,$row['sequence'],$row['id'],$row['digest'],self::pack($row['payload'])]);
            $delete->execute([$id,$row['id']]);
        }
        return $state;
    }
}
