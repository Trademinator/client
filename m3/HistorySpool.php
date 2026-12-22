<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
use RuntimeException;
use Trademinator\Client\M1\SqliteMaintenance;
/** Restartable forward history pages. Partial captures never authorize reconciliation. */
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
                PRIMARY KEY(scan,identity));');
        $this->p->prepare('DELETE FROM scans WHERE id IN (SELECT id FROM scans WHERE updated<? LIMIT 4)')->execute([time()-86400]);
    }
    public function load(string $id):?array
    {
        $q=$this->p->prepare('SELECT * FROM scans WHERE id=?');$q->execute([$id]);$scan=$q->fetch();
        if(!$scan){return null;}$scan['params']=Numbers::decode($scan['params']);$scan['rows']=[];
        $q=$this->p->prepare('SELECT payload FROM pages WHERE scan=? ORDER BY rowid');$q->execute([$id]);
        foreach($q as $row){$scan['rows'][]=Numbers::decode($row['payload']);}return $scan;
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
    public function discard(string $id):void{$this->p->prepare('DELETE FROM scans WHERE id=?')->execute([$id]);}
}
