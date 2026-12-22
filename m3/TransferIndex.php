<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
/** Transactionally maintained matching fields; never a substitute for original operation evidence. */
final class TransferIndex
{
    public static function install(PDO $p):void
    {
        $p->exec('CREATE TABLE transfer_link_proofs(withdrawal TEXT PRIMARY KEY REFERENCES operations(id) ON DELETE CASCADE,source_key TEXT NOT NULL,destination_key TEXT NOT NULL);
            CREATE TABLE transfer_match_index(id TEXT PRIMARY KEY REFERENCES operations(id) ON DELETE CASCADE,
            account_id TEXT NOT NULL,kind TEXT NOT NULL,currency TEXT NOT NULL,occurred_at TEXT NOT NULL,
            amount TEXT NOT NULL,txid TEXT,address TEXT,network TEXT,tag TEXT,eligible INTEGER NOT NULL);
            CREATE INDEX transfer_match_time ON transfer_match_index(kind,currency,eligible,occurred_at);
            CREATE INDEX transfer_match_tx ON transfer_match_index(kind,currency,eligible,txid,occurred_at);
            CREATE INDEX transfer_match_address ON transfer_match_index(kind,currency,eligible,address,occurred_at);');
        $p->exec('CREATE TABLE transfer_match_dirty(id TEXT PRIMARY KEY);
            CREATE TABLE transfer_match_pairs(withdrawal TEXT NOT NULL REFERENCES operations(id) ON DELETE CASCADE,
                deposit TEXT NOT NULL REFERENCES operations(id) ON DELETE CASCADE,score INTEGER NOT NULL,PRIMARY KEY(withdrawal,deposit));
            CREATE INDEX transfer_pair_deposit ON transfer_match_pairs(deposit,withdrawal);
            CREATE TABLE transfer_match_policy(id INTEGER PRIMARY KEY CHECK(id=1),policy TEXT NOT NULL);');
        foreach(['INSERT','UPDATE','DELETE'] as $event){$row=$event==='DELETE'?'OLD':'NEW';
            $p->exec("CREATE TRIGGER transfer_dirty_$event AFTER $event ON transfer_match_index BEGIN INSERT OR IGNORE INTO transfer_match_dirty VALUES($row.id); END");}
        $fields=static fn($row)=>"$row.id,$row.account_id,$row.kind,$row.currency,$row.occurred_at,$row.amount,".
            implode(',',array_map(static fn($key)=>"CASE WHEN json_type($row.metadata_json,'$.m3.evidence.$key')='text' THEN json_extract($row.metadata_json,'$.m3.evidence.$key') END",['txid','address','network','tag'])).','.
            implode(' AND ',array_map(static fn($path)=>"(json_type($row.metadata_json,'$.m3.$path') IS NULL OR json_type($row.metadata_json,'$.m3.$path')='null')",
                ['transfer','rounding_adjustment','evidence.ndax_dust','evidence.ndax_transfer','evidence.exchange_event']));
        // Income deposits cannot be a transfer counterpart; withdrawal policy remains unchanged.
        $values=$fields('NEW')." AND (NEW.kind<>'deposit' OR json_type(NEW.metadata_json,'$.m3.evidence.income') IS NULL OR json_type(NEW.metadata_json,'$.m3.evidence.income')='null')";
        $changed=[];
        foreach(['id','account_id','kind','currency','occurred_at','amount'] as $column){$changed[]="NEW.$column IS NOT OLD.$column";}
        foreach(['transfer','rounding_adjustment','evidence.ndax_dust','evidence.ndax_transfer','evidence.exchange_event','evidence.income','evidence.txid','evidence.address','evidence.network','evidence.tag'] as $path){
            $changed[]="json_extract(NEW.metadata_json,'$.m3.$path') IS NOT json_extract(OLD.metadata_json,'$.m3.$path')";
        }
        foreach(['INSERT','UPDATE'] as $event){
            $p->exec("CREATE TRIGGER transfer_index_$event AFTER $event ON operations ".($event==='UPDATE'?'WHEN '.implode(' OR ',$changed):'')." BEGIN
                INSERT OR REPLACE INTO transfer_match_index VALUES($values); END");
        }
        $p->exec('INSERT INTO transfer_match_index SELECT '.$fields('o')." AND (o.kind<>'deposit' OR json_type(o.metadata_json,'$.m3.evidence.income') IS NULL OR json_type(o.metadata_json,'$.m3.evidence.income')='null') FROM operations o");
    }
    /** Recompute only changed windows; confidence still counts every surviving contender. */
    public static function candidates(PDO $p,array $settings,callable $score):array
    {
        $policy=Numbers::json(['transfer-index-v1',$settings,Profit::identity(),FinancialSemantics::VERSION]);
        if($p->query('SELECT policy FROM transfer_match_policy WHERE id=1')->fetchColumn()!==$policy){
            $p->exec('DELETE FROM transfer_match_pairs;INSERT OR IGNORE INTO transfer_match_dirty SELECT id FROM transfer_match_index');
            $p->prepare('INSERT OR REPLACE INTO transfer_match_policy VALUES(1,?)')->execute([$policy]);
        }
        $get=$p->prepare('SELECT * FROM transfer_match_index WHERE id=?');
        $counterparts=$p->prepare("SELECT * FROM transfer_match_index WHERE kind=? AND eligible=1 AND currency=?
            AND occurred_at>=? AND occurred_at<=? AND account_id<>? AND ((txid IS NOT NULL AND txid=?) OR (address IS NOT NULL AND address=?)) ORDER BY occurred_at,id");
        $clear=$p->prepare('DELETE FROM transfer_match_pairs WHERE withdrawal=? OR deposit=?');
        $put=$p->prepare('INSERT OR REPLACE INTO transfer_match_pairs VALUES(?,?,?)');
        $done=$p->prepare('DELETE FROM transfer_match_dirty WHERE id=?');
        while($ids=$p->query('SELECT id FROM transfer_match_dirty ORDER BY id LIMIT 256')->fetchAll(PDO::FETCH_COLUMN)){
            foreach($ids as $id){
                $clear->execute([$id,$id]);$get->execute([$id]);$row=$get->fetch();$get->closeCursor();
                if($row && $row['eligible']){
                    $at=Numbers::ms($row['occurred_at']);$window=$settings['transfer_window_ms'];
                    $counterparts->execute([$row['kind']==='withdrawal'?'deposit':'withdrawal',$row['currency'],Numbers::iso(max(0,$at-$window-1)),Numbers::iso($at+$window+1),$row['account_id'],$row['txid'],$row['address']]);
                    foreach($counterparts as $other){
                        [$w,$d]=$row['kind']==='withdrawal'?[$row,$other]:[$other,$row];$value=$score($w,$d);
                        if($value>=$settings['transfer_medium_score']){$put->execute([$w['id'],$d['id'],$value]);}
                    }$counterparts->closeCursor();
                }$done->execute([$id]);
            }
        }
        $pairs=$p->query('SELECT withdrawal,deposit,score FROM transfer_match_pairs ORDER BY withdrawal,deposit')->fetchAll(PDO::FETCH_ASSOC);$counts=[];
        foreach($pairs as $pair){$counts[$pair['withdrawal']]=($counts[$pair['withdrawal']]??0)+1;$counts[$pair['deposit']]=($counts[$pair['deposit']]??0)+1;}
        foreach($pairs as &$pair){$pair['confidence']=$pair['score']>=$settings['transfer_high_score'] && $counts[$pair['withdrawal']]===1 && $counts[$pair['deposit']]===1?'high':'medium';}unset($pair);
        return $pairs;
    }

}
