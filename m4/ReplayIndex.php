<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;
use PDO;
/** Additive scope projection. Original configs and replay events remain authoritative. */
final class ReplayIndex
{
    public static function install(PDO $db):void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS replay_scopes(run_id TEXT,symbol TEXT,source TEXT,execution TEXT,position INTEGER,PRIMARY KEY(run_id,symbol)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS replay_scope_lookup ON replay_scopes(source,execution,symbol,position DESC);
            CREATE TABLE IF NOT EXISTS replay_indexed(run_id TEXT PRIMARY KEY) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS replay_cursor(id INTEGER PRIMARY KEY,last_row INTEGER NOT NULL,complete INTEGER NOT NULL);
            INSERT OR IGNORE INTO replay_cursor VALUES(1,0,0)');
        $config="CASE WHEN json_valid(COALESCE(NEW.resolved_config,NEW.config)) THEN COALESCE(NEW.resolved_config,NEW.config) ELSE '{}' END";
        $insert="INSERT OR REPLACE INTO replay_scopes SELECT NEW.id,m.key,json_extract($config,'$.source_exchange'),json_extract($config,'$.execution_exchange'),NEW.rowid FROM json_each($config,'$.markets') m;
            INSERT OR IGNORE INTO replay_indexed VALUES(NEW.id);";
        $db->exec("CREATE TRIGGER IF NOT EXISTS replay_insert AFTER INSERT ON runs BEGIN $insert END;
            CREATE TRIGGER IF NOT EXISTS replay_update AFTER UPDATE OF id,config,resolved_config ON runs BEGIN
            DELETE FROM replay_scopes WHERE run_id=OLD.id;DELETE FROM replay_indexed WHERE run_id=OLD.id;$insert END;
            CREATE TRIGGER IF NOT EXISTS replay_delete AFTER DELETE ON runs BEGIN DELETE FROM replay_scopes WHERE run_id=OLD.id;DELETE FROM replay_indexed WHERE run_id=OLD.id;END;");
    }
    public static function maintain(PDO $db):void
    {
        $state=$db->query('SELECT last_row,complete FROM replay_cursor WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if($state['complete']){return;}
        $own=!$db->inTransaction();if($own){$db->beginTransaction();}
        try {
            $q=$db->prepare('SELECT rowid,id,COALESCE(resolved_config,config) AS config FROM runs WHERE rowid>? ORDER BY rowid LIMIT 32');$q->execute([$state['last_row']]);
            $rows=[];$bytes=0;$exhausted=false;
            while($row=$q->fetch(PDO::FETCH_ASSOC)){if($rows && $bytes+strlen($row['config'])>4194304){break;}$rows[]=$row;$bytes+=strlen($row['config']);}
            $exhausted=$row===false;$q->closeCursor();$last=$state['last_row'];
            $insert=$db->prepare("INSERT OR REPLACE INTO replay_scopes SELECT ?,m.key,json_extract(?,'$.source_exchange'),json_extract(?,'$.execution_exchange'),? FROM json_each(?,'$.markets') m");
            foreach($rows as $row){
                $last=$row['rowid'];$valid=$db->prepare('SELECT json_valid(?)');$valid->execute([$row['config']]);
                if($valid->fetchColumn()){$insert->execute([$row['id'],$row['config'],$row['config'],$last,$row['config']]);}
                $db->prepare('INSERT OR IGNORE INTO replay_indexed VALUES(?)')->execute([$row['id']]);
            }
            $db->prepare('UPDATE replay_cursor SET last_row=?,complete=? WHERE id=1')->execute([$last,(int)($exhausted && count($rows)<32)]);
            if($own){$db->commit();}
        }catch(\Throwable $e){if($own && $db->inTransaction()){$db->rollBack();}throw $e;}
    }
    public static function candidates(PDO $db,string $venue,string $symbol):\PDOStatement
    {
        $indexed=(bool)$db->query("SELECT 1 FROM sqlite_master WHERE name='replay_cursor' AND type='table'")->fetchColumn();
        $complete=$indexed && (bool)$db->query('SELECT complete FROM replay_cursor WHERE id=1')->fetchColumn();
        $parts=[];$args=[];
        if($indexed){$parts[]='SELECT r.rowid AS position,r.id,COALESCE(r.resolved_config,r.config) AS config FROM replay_scopes s JOIN runs r ON r.id=s.run_id WHERE s.source=? AND s.execution=? AND s.symbol=?';$args=[$venue,$venue,$symbol];}
        if(!$complete){
            $config="CASE WHEN json_valid(COALESCE(r.resolved_config,r.config)) THEN COALESCE(r.resolved_config,r.config) ELSE '{}' END";
            $parts[]="SELECT r.rowid AS position,r.id,COALESCE(r.resolved_config,r.config) AS config FROM runs r WHERE ".($indexed?'NOT EXISTS(SELECT 1 FROM replay_indexed i WHERE i.run_id=r.id) AND ':'')."json_extract($config,'$.source_exchange')=? AND json_extract($config,'$.execution_exchange')=? AND EXISTS(SELECT 1 FROM json_each($config,'$.markets') WHERE key=?)";
            array_push($args,$venue,$venue,$symbol);
        }
        $q=$db->prepare('SELECT id,config FROM ('.implode(' UNION ALL ',$parts).") WHERE id NOT GLOB 'damaged-*' ORDER BY position DESC");$q->execute($args);return $q;
    }
}
