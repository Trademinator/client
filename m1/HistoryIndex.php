<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use PDO;

/** Disposable reporting index; original order/fill evidence remains authoritative. */
final class HistoryIndex
{
    public static function install(PDO $p):void
    {
        $p->exec('CREATE TABLE IF NOT EXISTS order_history_index(order_id TEXT PRIMARY KEY,account_id TEXT,created_ms INTEGER,last_ms INTEGER,side TEXT,market_id TEXT);
            CREATE INDEX IF NOT EXISTS order_history_created ON order_history_index(account_id,created_ms,order_id);
            CREATE INDEX IF NOT EXISTS order_history_last ON order_history_index(account_id,side,last_ms DESC,order_id DESC);
            CREATE INDEX IF NOT EXISTS order_history_market_last ON order_history_index(account_id,market_id,side,last_ms DESC,order_id DESC);
            CREATE TABLE IF NOT EXISTS order_history_fills(order_id TEXT,position TEXT,account_id TEXT,at_ms INTEGER,PRIMARY KEY(order_id,position)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS order_history_fill_time ON order_history_fills(account_id,at_ms,order_id);
            CREATE TABLE IF NOT EXISTS order_history_cursor(id INTEGER PRIMARY KEY,after_row INTEGER,complete INTEGER);
            INSERT OR IGNORE INTO order_history_cursor VALUES(1,0,0)');
        $at="CAST(round((julianday(NEW.occurred_at)-2440587.5)*86400000) AS INTEGER)";
        $body="DELETE FROM order_history_fills WHERE order_id=NEW.id;
            INSERT INTO order_history_fills SELECT NEW.id,CAST(key AS TEXT),NEW.account_id,CAST(json_extract(value,'$.timestamp') AS INTEGER)
                FROM json_each(NEW.metadata_json,'$.m3.fills');
            INSERT OR REPLACE INTO order_history_index VALUES(NEW.id,NEW.account_id,$at,
                COALESCE((SELECT MAX(at_ms) FROM order_history_fills WHERE order_id=NEW.id),$at),NEW.side,NEW.market_id);";
        foreach (['INSERT','UPDATE'] as $event) {
            $when=$event==='UPDATE'?"WHEN NEW.id IS NOT OLD.id OR NEW.account_id IS NOT OLD.account_id OR NEW.occurred_at IS NOT OLD.occurred_at OR NEW.side IS NOT OLD.side OR NEW.market_id IS NOT OLD.market_id OR json_extract(NEW.metadata_json,'$.m3.fills') IS NOT json_extract(OLD.metadata_json,'$.m3.fills')":'';
            $remove=$event==='UPDATE'?'DELETE FROM order_history_fills WHERE order_id=OLD.id; DELETE FROM order_history_index WHERE order_id=OLD.id;':'';
            $p->exec("CREATE TRIGGER IF NOT EXISTS order_history_$event AFTER $event ON orders $when BEGIN $remove $body END");
        }
        $p->exec('CREATE TRIGGER IF NOT EXISTS order_history_DELETE AFTER DELETE ON orders BEGIN
            DELETE FROM order_history_fills WHERE order_id=OLD.id; DELETE FROM order_history_index WHERE order_id=OLD.id; END');
    }
    public static function maintain(PDO $p):void
    {
        $cursor=$p->query('SELECT * FROM order_history_cursor WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if ((int)$cursor['complete']===1) { return; }
        $q=$p->prepare('SELECT rowid AS source_row,id,account_id,market_id,occurred_at,side,metadata_json FROM orders WHERE rowid>? ORDER BY rowid LIMIT 64');
        $q->execute([$cursor['after_row']]);$rows=[];$bytes=0;
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($rows && $bytes+strlen($r['metadata_json'])>4194304) { break; }
            $rows[]=$r;$bytes+=strlen($r['metadata_json']);
        }$q->closeCursor();
        foreach ($rows as $row) {
            $p->prepare('DELETE FROM order_history_fills WHERE order_id=?')->execute([$row['id']]);
            $created=\Trademinator\Client\M3\Numbers::ms($row['occurred_at']);$last=null;
            $save=$p->prepare('INSERT INTO order_history_fills VALUES(?,?,?,?)');
            foreach (json_decode($row['metadata_json'],true)['m3']['fills']??[] as $i=>$fill) {
                $save->execute([$row['id'],$i,$row['account_id'],$fill['timestamp']]);$last=$last===null?$fill['timestamp']:max($last,$fill['timestamp']);
            }
            $p->prepare('INSERT OR REPLACE INTO order_history_index VALUES(?,?,?,?,?,?)')->execute([$row['id'],$row['account_id'],$created,$last??$created,$row['side'],$row['market_id']]);
            $cursor['after_row']=$row['source_row'];
        }
        $p->prepare('UPDATE order_history_cursor SET after_row=?,complete=? WHERE id=1')->execute([$cursor['after_row'],$rows?0:1]);
    }
    public static function ready(PDO $p):bool
    {
        return (bool)$p->query("SELECT 1 FROM sqlite_master WHERE name='order_history_cursor'")->fetchColumn()
            && (int)$p->query('SELECT complete FROM order_history_cursor WHERE id=1')->fetchColumn()===1;
    }
}
