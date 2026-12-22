<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
use RuntimeException;
use Trademinator\Client\M1\SqliteMaintenance;
/** Disposable capture evidence, never a reconciliation or readiness certificate. */
final class HistorySpool
{
    private PDO $p;
    public function __construct(string $directory)
    {
        if(is_link($directory) || (!is_dir($directory) && !mkdir($directory,0700,true))){throw new RuntimeException('Unsafe history staging directory.');}
        $path=$directory.'/forward-history.sqlite';
        foreach(['','-wal','-shm'] as $suffix){if(is_link($path.$suffix)){throw new RuntimeException('Unsafe history staging file.');}}
        $this->p=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        chmod($path,0600);$this->p->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');SqliteMaintenance::configure($this->p);
        $this->p->exec('CREATE TABLE IF NOT EXISTS scans(id TEXT PRIMARY KEY,cursor INTEGER,params TEXT,updated INTEGER);
            CREATE TABLE IF NOT EXISTS pages(scan TEXT NOT NULL REFERENCES scans(id) ON DELETE CASCADE,identity TEXT NOT NULL,payload TEXT NOT NULL,
                PRIMARY KEY(scan,identity));
            CREATE TABLE IF NOT EXISTS capture_ranges(id TEXT PRIMARY KEY,until_ms INTEGER NOT NULL,updated INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS capture_heads(logical TEXT PRIMARY KEY,scan TEXT NOT NULL);
            CREATE INDEX IF NOT EXISTS scans_updated ON scans(updated);');
        $this->cleanup();
    }
    public function active(string $logical):string
    {
        $q=$this->p->prepare('SELECT scan FROM capture_heads WHERE logical=?');$q->execute([$logical]);$id=$q->fetchColumn();
        if($id!==false && $this->load($id)!==null){return $id;}
        $id=hash('sha256',$logical.random_bytes(32));$this->page($id,null,[],[]);
        $this->p->prepare('INSERT INTO capture_heads VALUES(?,?) ON CONFLICT(logical) DO UPDATE SET scan=excluded.scan')->execute([$logical,$id]);
        return $id;
    }
    /** Metadata only: resumed rows and duplicate checks stay on disk. */
    public function load(string $id):?array
    {
        $q=$this->p->prepare('SELECT * FROM scans WHERE id=? AND updated>=?');$q->execute([$id,time()-86400]);$scan=$q->fetch();
        if(!$scan){return null;}$scan['params']=Numbers::decode($scan['params']);return $scan;
    }
    /** Keyset batches release the read cursor before yielding to callers or writers. */
    public function rows(string $id,?int $since=null):\Generator
    {
        $after='';
        do{
            $q=$this->p->prepare('SELECT identity,payload FROM pages WHERE scan=? AND identity>? ORDER BY identity LIMIT 64');
            $q->execute([$id,$after]);$batch=[];$bytes=0;
            while($row=$q->fetch()){$batch[]=$row;$bytes+=strlen($row['payload']);if($bytes>=1048576){break;}}
            $q->closeCursor();
            foreach($batch as $row){$after=$row['identity'];$value=Numbers::decode($row['payload']);if($since===null || Normalize::timestamp($value)>=$since){yield $value;}}
        }while($batch!==[]);
    }
    public function record(string $id,string $identity):?array
    {
        $q=$this->p->prepare('SELECT payload FROM pages WHERE scan=? AND identity=?');$q->execute([$id,$identity]);$row=$q->fetchColumn();
        return $row===false?null:Numbers::decode($row);
    }
    public function page(string $id,?int $cursor,array $params,array $rows):void
    {
        $this->p->exec('BEGIN IMMEDIATE');
        try{
            $this->p->prepare('INSERT INTO scans VALUES(?,?,?,?) ON CONFLICT(id) DO UPDATE SET cursor=excluded.cursor,params=excluded.params,updated=excluded.updated')
                ->execute([$id,$cursor,Numbers::json($params),time()]);
            $q=$this->p->prepare('SELECT payload FROM pages WHERE scan=? AND identity=?');$put=$this->p->prepare('INSERT OR IGNORE INTO pages VALUES(?,?,?)');
            foreach($rows as $row){$identity=Normalize::id($row['id']??null);$payload=Numbers::json($row);$q->execute([$id,$identity]);$old=$q->fetchColumn();
                if($old!==false && $old!==$payload){throw new RuntimeException('Conflicting staged history identity.');}$put->execute([$id,$identity,$payload]);}
            $this->p->exec('COMMIT');
        }catch(\Throwable $e){$this->p->exec('ROLLBACK');throw $e;}
    }
    /** Retire atomically; row deletion is bounded, including a single huge capture. */
    public function discard(string $id):void{$this->p->prepare('UPDATE scans SET updated=0 WHERE id=?')->execute([$id]);}
    public function cleanup(int $limit=256):int
    {
        if($limit<1 || $limit>1024){throw new RuntimeException('Invalid staging cleanup budget.');}
        $this->p->exec('BEGIN IMMEDIATE');
        try{
            $q=$this->p->prepare('DELETE FROM pages WHERE rowid IN (SELECT p.rowid FROM scans s JOIN pages p ON p.scan=s.id WHERE s.updated<? LIMIT ?)');
            $q->bindValue(1,time()-86400,PDO::PARAM_INT);$q->bindValue(2,$limit,PDO::PARAM_INT);$q->execute();$removed=$q->rowCount();
            $q=$this->p->prepare('DELETE FROM scans WHERE id IN (SELECT s.id FROM scans s WHERE updated<? AND NOT EXISTS(SELECT 1 FROM pages p WHERE p.scan=s.id) LIMIT ?)');
            $q->bindValue(1,time()-86400,PDO::PARAM_INT);$q->bindValue(2,$limit,PDO::PARAM_INT);$q->execute();
            $this->p->exec('DELETE FROM capture_heads WHERE logical IN (SELECT logical FROM capture_heads h WHERE NOT EXISTS(SELECT 1 FROM scans s WHERE s.id=h.scan) LIMIT 256)');
            $this->p->prepare('DELETE FROM capture_ranges WHERE id IN (SELECT id FROM capture_ranges WHERE updated<? LIMIT 256)')->execute([time()-86400]);
            $this->p->exec('COMMIT');return $removed;
        }catch(\Throwable $e){$this->p->exec('ROLLBACK');throw $e;}
    }
    /** One immutable prefix per capture; current tail is always fetched separately. */
    public function range(string $id,int $until):int
    {
        $this->p->prepare('INSERT OR IGNORE INTO capture_ranges VALUES(?,?,?)')->execute([$id,$until,time()]);
        $q=$this->p->prepare('SELECT until_ms FROM capture_ranges WHERE id=?');$q->execute([$id]);return min($until,(int)$q->fetchColumn());
    }
    public function acceptRange(string $id):void{$this->p->prepare('DELETE FROM capture_ranges WHERE id=?')->execute([$id]);}
}
