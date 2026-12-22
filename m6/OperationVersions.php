<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use PDO;
/** Request-local disk index; no operation-ID set or archive handles retained in PHP. */
final class OperationVersions
{
    private PDO $db;
    private string $path;
    public function __construct()
    {
        $this->path=tempnam(sys_get_temp_dir(),'tm-versions-');chmod($this->path,0600);
        $this->db=new PDO('sqlite:'.$this->path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA synchronous=FULL; PRAGMA cache_size=-2048; PRAGMA temp_store=FILE; CREATE TABLE seen(id TEXT PRIMARY KEY) WITHOUT ROWID');
    }
    public function unseen(array $rows):array
    {
        $q=$this->db->prepare('SELECT id FROM seen WHERE id IN (SELECT value FROM json_each(?))');
        $q->execute([json_encode(array_column($rows,'exchange_operation_id'),JSON_THROW_ON_ERROR)]);
        $seen=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
        return array_filter($rows,static fn($row)=>!isset($seen[$row['exchange_operation_id']]));
    }
    public function remember(PDO $source,string $account):void
    {
        // Account-wide identities are required: newer corrections can move outside the date range.
        $read=$source->prepare('SELECT exchange_operation_id FROM operations WHERE account_id=?');$read->execute([$account]);
        $write=$this->db->prepare('INSERT OR IGNORE INTO seen VALUES(?)');$n=0;
        try {
            while(($id=$read->fetchColumn())!==false){
                if($n===0){$this->db->beginTransaction();}$write->execute([$id]);
                if(++$n===1000){$this->db->commit();$n=0;}
            }
            if($n){$this->db->commit();}
        } catch(\Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}throw $e;}
        finally{$read->closeCursor();}
    }
    public function __destruct(){unset($this->db);@unlink($this->path);@unlink($this->path.'-journal');}
}
