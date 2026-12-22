<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
use RuntimeException;
/** Immutable, lossless receipt evidence. Row metadata keeps only content-addressed references. */
final class ReceiptStore
{
    private static function canonical(mixed $value):string
    {
        $sort=function(mixed $v)use(&$sort):mixed{if(!is_array($v)){return $v;}if(!array_is_list($v)){ksort($v,SORT_STRING);}foreach($v as &$x){$x=$sort($x);}unset($x);return $v;};
        return Numbers::json($sort($value));
    }
    public static function install(PDO $p):void
    {
        $p->exec('CREATE TABLE profit_receipts(id TEXT PRIMARY KEY,account_id TEXT NOT NULL,body TEXT NOT NULL);
            CREATE TABLE profit_lot_evidence(id TEXT PRIMARY KEY,payload TEXT NOT NULL);
            CREATE TABLE profit_receipt_lots(receipt_id TEXT NOT NULL REFERENCES profit_receipts(id),role TEXT NOT NULL,
                position INTEGER NOT NULL,evidence_id TEXT NOT NULL REFERENCES profit_lot_evidence(id),lot_id TEXT NOT NULL,
                quantity TEXT NOT NULL,cost TEXT,match_quantity TEXT,match_cost TEXT,
                PRIMARY KEY(receipt_id,role,position));
            CREATE INDEX profit_receipt_lot_lookup ON profit_receipt_lots(lot_id,role,receipt_id);
            CREATE TABLE profit_receipt_uses(source_table TEXT NOT NULL,row_id TEXT NOT NULL,account_id TEXT NOT NULL,
                event_key TEXT NOT NULL,receipt_id TEXT NOT NULL REFERENCES profit_receipts(id),
                PRIMARY KEY(source_table,row_id,event_key));
            CREATE INDEX profit_receipt_use_account ON profit_receipt_uses(account_id,receipt_id);');
        foreach(['profit_receipts','profit_lot_evidence','profit_receipt_lots'] as $table){
            foreach(['UPDATE','DELETE'] as $event){$p->exec("CREATE TRIGGER receipt_invalidation_{$table}_$event AFTER $event ON $table BEGIN UPDATE accounting_replay SET nonce=hex(randomblob(16)); END");}
        }
        foreach(['orders','operations'] as $table){
            $p->exec("CREATE INDEX receipt_legacy_$table ON $table(account_id,id) WHERE json_type(metadata_json,'$.m3.profit_accounting') IS NOT NULL AND json_extract(metadata_json,'$.m3.receipt_storage') IS NULL");
            $insert="SELECT CASE WHEN EXISTS(SELECT 1 FROM json_each(NEW.metadata_json,'$.m3.profit_accounting') j LEFT JOIN profit_receipts r ON r.id=json_extract(j.value,'$.receipt_ref') WHERE json_type(j.value,'$.receipt_ref')='text' AND (r.id IS NULL OR r.account_id<>NEW.account_id)) THEN RAISE(ABORT,'Profit receipt scope mismatch') END; INSERT INTO profit_receipt_uses SELECT '$table',NEW.id,NEW.account_id,j.key,json_extract(j.value,'$.receipt_ref')
                FROM json_each(NEW.metadata_json,'$.m3.profit_accounting') j WHERE json_type(j.value,'$.receipt_ref')='text';";
            foreach(['INSERT','UPDATE','DELETE'] as $event){
                $body=$event==='INSERT'?'':"DELETE FROM profit_receipt_uses WHERE source_table='$table' AND row_id=OLD.id;";
                if($event!=='DELETE'){$body.=$insert;}
                $p->exec("CREATE TRIGGER receipt_uses_{$table}_$event AFTER $event ON $table ".
                    ($event==='UPDATE'?'WHEN NEW.metadata_json IS NOT OLD.metadata_json OR NEW.id IS NOT OLD.id ':'')."BEGIN $body END");
            }
        }
    }
    public static function store(PDO $p,string $account,array $receipt):array
    {
        if(isset($receipt['receipt_ref'])){self::read($p,$receipt);return $receipt;}
        $id=hash('sha256',self::canonical([$account,$receipt]));
        $q=$p->prepare('SELECT 1 FROM profit_receipts WHERE id=?');$q->execute([$id]);if($q->fetchColumn()){self::read($p,['receipt_ref'=>$id]);return ['receipt_ref'=>$id];}
        $body=$receipt;$inputs=$body['inputs']['lots']??[];$remaining=$body['remaining_lots']??[];
        // Remember whether the field existed; some package receipts have no inventory.
        if(isset($body['inputs']['lots'])){$body['inputs']['lots']=[];}
        if(isset($body['remaining_lots'])){$body['remaining_lots']=[];}
        $p->prepare('INSERT INTO profit_receipts VALUES(?,?,?)')->execute([$id,$account,Numbers::json($body)]);
        $matches=array_column($receipt['matches']??[],null,'lot_id');
        $put=$p->prepare('INSERT OR IGNORE INTO profit_lot_evidence VALUES(?,?)');
        $link=$p->prepare('INSERT INTO profit_receipt_lots VALUES(?,?,?,?,?,?,?,?,?)');
        foreach(['input'=>$inputs,'remaining'=>$remaining] as $role=>$lots){foreach($lots as $position=>$lot){
            $quantity=$lot['remaining_quantity'];$cost=$lot['remaining_cost'];
            unset($lot['remaining_quantity'],$lot['remaining_cost']);
            $payload=Numbers::json($lot);$evidence=hash('sha256',$payload);$put->execute([$evidence,$payload]);
            $match=$role==='input'?($matches[$lot['lot_id']]??null):null;
            $link->execute([$id,$role,$position,$evidence,$lot['lot_id'],$quantity,$cost,$match['quantity']??null,$match['cost']??null]);
        }}
        return ['receipt_ref'=>$id];
    }
    public static function read(PDO $p,array $reference):array
    {
        if(!isset($reference['receipt_ref'])){return $reference;}
        if(array_keys($reference)!==['receipt_ref']){throw new RuntimeException('Malformed profit receipt reference.');}
        $q=$p->prepare('SELECT * FROM profit_receipts WHERE id=?');$q->execute([$reference['receipt_ref']]);$row=$q->fetch();
        if(!$row){throw new RuntimeException('Missing immutable profit receipt.');}
        $receipt=Numbers::decode($row['body']);
        $q=$p->prepare('SELECT l.*,e.payload FROM profit_receipt_lots l JOIN profit_lot_evidence e ON e.id=l.evidence_id WHERE receipt_id=? ORDER BY role,position');
        $q->execute([$row['id']]);
        foreach($q as $lot){
            if(!hash_equals($lot['evidence_id'],hash('sha256',$lot['payload']))){throw new RuntimeException('Profit lot evidence digest mismatch.');}
            $value=Numbers::decode($lot['payload']);$value['remaining_quantity']=$lot['quantity'];$value['remaining_cost']=$lot['cost'];
            if($lot['role']==='input'){$receipt['inputs']['lots'][]=$value;}else{$receipt['remaining_lots'][]=$value;}
        }
        if(!hash_equals($row['id'],hash('sha256',self::canonical([$row['account_id'],$receipt])))){throw new RuntimeException('Profit receipt digest mismatch.');}
        return $receipt;
    }
    public static function expand(PDO $p,array $receipts):array
    {
        foreach($receipts as &$receipt){$receipt=self::read($p,$receipt);}unset($receipt);return $receipts;
    }
    public static function hydrateRows(PDO $p,array $rows):array
    {
        foreach($rows as &$row){$meta=Numbers::decode($row['metadata_json']);
            if(isset($meta['m3']['profit_accounting'])){$meta['m3']['profit_accounting']=self::expand($p,$meta['m3']['profit_accounting']);unset($meta['m3']['receipt_storage']);$row['metadata_json']=Numbers::json($meta);}}
        unset($row);return $rows;
    }
    /** Only this market's lot identities, never other markets' receipt bodies. */
    public static function matches(PDO $p,string $account,array $lotIds):iterable
    {
        foreach(array_chunk($lotIds,200) as $ids){
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $q=$p->prepare('SELECT l.lot_id,l.match_quantity quantity,l.match_cost cost,e.payload FROM profit_receipt_lots l
                JOIN profit_receipt_uses u ON u.receipt_id=l.receipt_id JOIN profit_lot_evidence e ON e.id=l.evidence_id
                WHERE u.account_id=? AND l.role=\'input\' AND l.match_quantity IS NOT NULL AND l.lot_id IN ('.$marks.')');
            $q->execute([$account,...$ids]);foreach($q as $row){$row['input']=Numbers::decode($row['payload']);yield $row;}$q->closeCursor();
        }
    }
    /** Bounded migration; each source row and its references commit together. */
    public static function compact(\Trademinator\Client\M1\Database $db,int $limit=50):int
    {
        return $db->transaction(function()use($db,$limit):int{
            $p=$db->pdo();$done=0;
            foreach(['orders','operations'] as $table){
                $q=$p->query("SELECT id,account_id,metadata_json FROM $table WHERE json_type(metadata_json,'$.m3.profit_accounting') IS NOT NULL AND json_extract(metadata_json,'$.m3.receipt_storage') IS NULL LIMIT ".max(0,$limit-$done));
                $rows=$q->fetchAll();$q->closeCursor();
                foreach($rows as $row){$meta=Numbers::decode($row['metadata_json']);foreach($meta['m3']['profit_accounting'] as &$receipt){$receipt=self::store($p,$row['account_id'],$receipt);}unset($receipt);$meta['m3']['receipt_storage']=1;
                    $p->prepare("UPDATE $table SET metadata_json=? WHERE id=?")->execute([Numbers::json($meta),$row['id']]);++$done;}
            }return $done;
        });
    }
}
