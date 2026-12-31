<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use PDO;

/** Indexed archive selection. Legacy archives stream until bounded backfill completes. */
final class HistoryReader
{
    private bool $indexed;
    public function __construct(private PDO $db,private string $run,private array $state)
    {
        $exists=$db->query("SELECT 1 FROM sqlite_master WHERE name='paper_history_state'")->fetchColumn();
        $q=$exists?$db->prepare('SELECT complete FROM paper_history_state WHERE run_id=?'):null;
        if ($q) { $q->execute([$run]); }
        $this->indexed=($q && (int)$q->fetchColumn()===1) || !isset($state['_history']);
    }
    public static function install(PDO $db):void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS paper_history_state(run_id TEXT PRIMARY KEY,kind TEXT,position INTEGER,complete INTEGER);
            CREATE TABLE IF NOT EXISTS paper_history_meta(run_id TEXT,kind TEXT,position INTEGER,symbol TEXT,item_id TEXT,time_ms INTEGER,
            PRIMARY KEY(run_id,kind,position)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS paper_history_symbol ON paper_history_meta(run_id,kind,symbol,position);
            CREATE INDEX IF NOT EXISTS paper_history_time ON paper_history_meta(run_id,kind,time_ms,position);
            CREATE INDEX IF NOT EXISTS paper_history_newest ON paper_history_meta(run_id,kind,time_ms DESC,item_id DESC);
            CREATE INDEX IF NOT EXISTS paper_history_item ON paper_history_meta(run_id,kind,item_id);
            CREATE TABLE IF NOT EXISTS paper_history_sales(run_id TEXT,order_id TEXT,symbol TEXT,last_ms INTEGER,PRIMARY KEY(run_id,order_id)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS paper_history_recent_sales ON paper_history_sales(run_id,symbol,last_ms DESC,order_id DESC);
            CREATE TABLE IF NOT EXISTS paper_history_refs(run_id TEXT,kind TEXT,ref TEXT,position INTEGER,
                PRIMARY KEY(run_id,kind,ref,position)) WITHOUT ROWID');
    }
    public static function index(PDO $db,string $run,string $kind,int $position,array $item):void
    {
        $db->prepare('INSERT OR REPLACE INTO paper_history_meta VALUES(?,?,?,?,?,?)')
            ->execute([$run,$kind,$position,$item['symbol']??'',(string)($item['id']??''),$item['time_ms']??$item['created_at_ms']??0]);
        $refs=match($kind) { 'fills'=>[$item['order_id']], 'decisions'=>$item['orders']??[], 'lots'=>[$item['id']], default=>[] };
        $q=$db->prepare('INSERT OR IGNORE INTO paper_history_refs VALUES(?,?,?,?)');
        foreach ($refs as $ref) { $q->execute([$run,$kind,(string)$ref,$position]); }
        if ($kind==='fills' && self::sale($item)) {
            $db->prepare('INSERT INTO paper_history_sales VALUES(?,?,?,?) ON CONFLICT(run_id,order_id) DO UPDATE SET last_ms=MAX(last_ms,excluded.last_ms)')
                ->execute([$run,$item['order_id'],$item['symbol'],$item['time_ms']]);
        }
    }
    private static function sale(array $fill):bool
    {
        if (($fill['side']??'')!=='sell' || !isset($fill['realized_profit']) || empty($fill['allocations'])) { return false; }
        $quantity='0';
        foreach ($fill['allocations'] as $match) {
            if (!isset($match['lot_id'],$match['quantity'],$match['cost'])) { return false; }
            $quantity=Decimal::add($quantity,$match['quantity']);
        }
        return Decimal::cmp($quantity,'0')>0;
    }
    public function recent(string $symbol):?array
    {
        if (!$this->indexed) { return null; }
        $times=[];
        if (isset($this->state['_history'])) {
            $q=$this->db->prepare('SELECT order_id,last_ms FROM paper_history_sales WHERE run_id=? AND symbol=? ORDER BY last_ms DESC,order_id DESC LIMIT 5');
            $q->execute([$this->run,$symbol]);$times=$q->fetchAll(PDO::FETCH_KEY_PAIR);$q->closeCursor();
        }
        foreach ($this->state['fills'] as $fill) {
            if (($fill['symbol']??$this->state['orders'][$fill['order_id']]['symbol']??'')===$symbol && self::sale($fill)) { $times[$fill['order_id']]=max($times[$fill['order_id']]??0,$fill['time_ms']); }
        }
        $ids=array_keys($times);usort($ids,static fn($a,$b)=>[$times[$b],$b]<=>[$times[$a],$a]);
        return array_slice($ids,0,5);
    }
    public static function backfill(PDO $db,string $run):void
    {
        $q=$db->prepare('SELECT * FROM paper_history_state WHERE run_id=?');$q->execute([$run]);$cursor=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if ($cursor && (int)$cursor['complete']===1) { return; }
        $q=$db->prepare('SELECT * FROM archived_state WHERE run_id=? AND (kind,position)>(?,?) ORDER BY kind,position LIMIT 64');
        $q->execute([$run,$cursor['kind']??'',(int)($cursor['position']??-1)]);$rows=[];$bytes=0;
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($rows && $bytes+strlen($r['payload'])>4194304) { break; }
            $rows[]=$r;$bytes+=strlen($r['payload']);
        }$q->closeCursor();
        foreach ($rows as $r) { self::index($db,$run,$r['kind'],(int)$r['position'],json_decode(Archive::unpack($r['payload'],$r['digest']),true,512,JSON_THROW_ON_ERROR)); }
        $last=$rows?end($rows):$cursor;
        $db->prepare('INSERT OR REPLACE INTO paper_history_state VALUES(?,?,?,?)')->execute([$run,$last['kind']??'',(int)($last['position']??-1),$rows?0:1]);
    }
    /** Keyset list reads: only unpack archived orders reached by this page. */
    public function newestOrders(?string $symbol,?array $range,?array $before):iterable
    {
        $key=static fn(array $o):array=>[(int)$o['created_at_ms'],(string)$o['id']];
        $compare=static fn(array $a,array $b):int=>($a[0]<=>$b[0])?:strcmp($a[1],$b[1]);
        $active=[];
        if (!$this->indexed) {
            // Legacy archives lack time metadata until normal maintenance backfills it.
            // Sort on temporary disk, preserving the worker memory bound for old runs.
            $sort=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $sort->exec('PRAGMA temp_store=FILE; CREATE TABLE pending(at INTEGER,id TEXT,payload TEXT,PRIMARY KEY(at,id)) WITHOUT ROWID');
            $insert=$sort->prepare('INSERT INTO pending VALUES(?,?,?)');
            foreach ($this->items('orders',null,$symbol) as $o) {
                if ($before===null || $compare($key($o),$before)<0) { $insert->execute([...$key($o),json_encode($o,JSON_THROW_ON_ERROR)]); }
            }
            $query=$sort->query('SELECT payload FROM pending ORDER BY at DESC,id DESC');
            while (($json=$query->fetchColumn())!==false) { $o=json_decode($json,true,512,JSON_THROW_ON_ERROR);yield [$key($o),$o]; }
            return;
        }
        foreach ($this->state['orders'] as $o) {
            if (($symbol===null || $o['symbol']===$symbol) && ($before===null || $compare($key($o),$before)<0)) { $active[]=$o; }
        }
        usort($active,static fn($a,$b)=>$compare($key($b),$key($a)));$offset=0;
        if (isset($this->state['_history'])) {
            $sql="SELECT a.*,m.time_ms,m.item_id FROM paper_history_meta m LEFT JOIN archived_state a
                ON a.run_id=m.run_id AND a.kind=m.kind AND a.position=m.position
                WHERE m.run_id=? AND m.kind='orders'";$params=[$this->run];
            if ($symbol!==null) { $sql.=' AND m.symbol=?';$params[]=$symbol; }
            if ($before!==null) { $sql.=' AND (m.time_ms,m.item_id)<(CAST(? AS INTEGER),?)';array_push($params,...$before); }
            if ($range!==null) {
                $sql.=" AND (m.time_ms>=? AND m.time_ms<? OR m.item_id IN (
                    SELECT r.ref FROM paper_history_meta f JOIN paper_history_refs r
                    ON r.run_id=f.run_id AND r.kind=f.kind AND r.position=f.position
                    WHERE f.run_id=? AND f.kind='fills' AND f.time_ms>=? AND f.time_ms<?)";
                array_push($params,$range[0],$range[1],$this->run,$range[0],$range[1]);
                $tail=[];foreach ($this->state['fills'] as $f) { if ($f['time_ms']>=$range[0] && $f['time_ms']<$range[1]) { $tail[$f['order_id']]=true; } }
                if ($tail) { $sql.=' OR m.item_id IN ('.implode(',',array_fill(0,count($tail),'?')).')';array_push($params,...array_keys($tail)); }
                $sql.=')';
            }
            $q=$this->db->prepare($sql.' ORDER BY m.time_ms DESC,m.item_id DESC');$q->execute($params);
            try {
                while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                    if ($r['payload']===null) { throw new \RuntimeException('Missing indexed paper history.'); }
                    if (isset($this->state['orders'][$r['item_key']])) { throw new \RuntimeException('Overlapping paper history.'); }
                    $orderKey=[(int)$r['time_ms'],(string)$r['item_id']];
                    while (isset($active[$offset]) && $compare($key($active[$offset]),$orderKey)>0) {
                        $o=$active[$offset++];yield [$key($o),$o];
                    }
                    if (isset($active[$offset]) && $key($active[$offset])===$orderKey) { throw new \RuntimeException('Overlapping paper history.'); }
                    $o=json_decode(Archive::unpack($r['payload'],$r['digest']),true,512,JSON_THROW_ON_ERROR);
                    if ($key($o)!==$orderKey || ($symbol!==null && $o['symbol']!==$symbol)) { throw new \RuntimeException('Invalid indexed paper history.'); }
                    yield [$orderKey,$o];
                }
            } finally { $q->closeCursor(); }
        }
        while (isset($active[$offset])) { $o=$active[$offset++];yield [$key($o),$o]; }
    }

    public function items(string $kind,?string $ref=null,?string $symbol=null,?string $id=null,bool $descending=false,?array $range=null):iterable
    {
        $matches=static function(array $item)use($kind,$ref,$symbol,$id):bool {
            if ($symbol!==null && ($item['symbol']??'')!==$symbol) { return false; }
            if ($id!==null && (string)($item['id']??'')!==$id) { return false; }
            return $ref===null || match($kind) {
                'fills'=>(string)$item['order_id']===$ref,
                'decisions'=>in_array($ref,$item['orders']??[],true),
                'lots'=>(string)$item['id']===$ref, default=>true,
            };
        };
        $active=[];$positions=$kind==='orders'?($this->state['_history']['order_positions']??array_flip(array_keys($this->state[$kind]))):[];
        foreach ($this->state[$kind] as $key=>$item) {
            if (!$matches($item)) { continue; }
            $position=$kind==='orders'?$positions[$key]:(int)$key;
            $active[$position]=[$key,$item];
        }
        $descending?krsort($active,SORT_NUMERIC):ksort($active,SORT_NUMERIC);
        if (!isset($this->state['_history'])) { foreach ($active as [$key,$item]) { yield $key=>$item; }return; }
        $sql='SELECT a.* FROM archived_state a';$params=[$this->run,$kind];$where='a.run_id=? AND a.kind=?';
        if ($this->indexed) {
            $sql='SELECT a.*,m.position AS expected_position FROM paper_history_meta m LEFT JOIN archived_state a
                ON a.run_id=m.run_id AND a.kind=m.kind AND a.position=m.position';
            $where='m.run_id=? AND m.kind=?';
            if ($ref!==null) { $sql.=' JOIN paper_history_refs r ON r.run_id=m.run_id AND r.kind=m.kind AND r.position=m.position';$where.=' AND r.ref=?';$params[]=$ref; }
            if ($symbol!==null || $id!==null || $range!==null) {
                if ($symbol!==null) { $where.=' AND m.symbol=?';$params[]=$symbol; }
                if ($id!==null) { $where.=' AND m.item_id=?';$params[]=$id; }
                if ($range!==null && $kind==='orders') {
                    $where.=" AND ((m.time_ms>=? AND m.time_ms<?) OR a.item_key IN (
                        SELECT r.ref FROM paper_history_meta f JOIN paper_history_refs r
                        ON r.run_id=f.run_id AND r.kind=f.kind AND r.position=f.position
                        WHERE f.run_id=? AND f.kind='fills' AND f.time_ms>=? AND f.time_ms<?))";
                    array_push($params,$range[0],$range[1],$this->run,$range[0],$range[1]);
                    // Archived orders can still have recent fills in the active tail.
                    $tail=[];foreach ($this->state['fills'] as $f) { if ($f['time_ms']>=$range[0] && $f['time_ms']<$range[1]) { $tail[$f['order_id']]=true; } }
                    if ($tail) {
                        $where=substr($where,0,-1).' OR a.item_key IN ('.implode(',',array_fill(0,count($tail),'?')).'))';
                        array_push($params,...array_keys($tail));
                    }
                }
            }
        }
        $q=$this->db->prepare($sql.' WHERE '.$where.' ORDER BY '.($this->indexed?'m.position':'a.position').' '.($descending?'DESC':'ASC'));$q->execute($params);
        try {
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                if ($r['payload']===null) { throw new \RuntimeException('Missing indexed paper history.'); }
                $position=(int)$r['position'];
                if (isset($active[$position])) { throw new \RuntimeException('Overlapping paper history.'); }
                while ($active && ($descending?array_key_first($active)>$position:array_key_first($active)<$position)) {
                    $first=array_key_first($active);[$key,$item]=$active[$first];unset($active[$first]);yield $key=>$item;
                }
                $item=json_decode(Archive::unpack($r['payload'],$r['digest']),true,512,JSON_THROW_ON_ERROR);
                if ($matches($item)) { yield ($kind==='orders'?$r['item_key']:(int)$r['item_key'])=>$item; }
            }
            foreach ($active as [$key,$item]) { yield $key=>$item; }
        } finally { $q->closeCursor(); }
    }
}
