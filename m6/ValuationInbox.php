<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use PDO;
use Trademinator\Client\M1\SqliteMaintenance;

/** Durable capture queue. A failed worker cannot discard accepted wallet-change evidence. */
final class ValuationInbox
{
    private PDO $db;
    public function __construct(private readonly string $dir)
    {
        foreach(['','-wal','-shm'] as $suffix){if(is_link($dir.'/valuation-inbox.sqlite'.$suffix)){throw new \RuntimeException('Unsafe valuation inbox.');}}
        $this->db=new PDO('sqlite:'.$dir.'/valuation-inbox.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        chmod($dir.'/valuation-inbox.sqlite',0600);$this->db->exec('PRAGMA journal_mode=WAL;PRAGMA busy_timeout=0');SqliteMaintenance::configure($this->db);
        $this->db->exec('CREATE TABLE IF NOT EXISTS captures(sequence INTEGER PRIMARY KEY AUTOINCREMENT,digest TEXT NOT NULL UNIQUE,payload TEXT NOT NULL)');
    }
    public function push(array $ops):void
    {
        // Store exactly the fields consumed by Performance::observe, not unrelated UI histories.
        $rows=[];
        foreach($ops['accounts']??[] as $account){
            $a=array_intersect_key($account,array_flip(['mode','id','simulation','wallet','markets']));
            $a['wallet']=array_map(static fn($w)=>array_intersect_key($w,array_flip(['currency','total','free','used'])),$a['wallet']??[]);
            $a['markets']=array_map(static fn($m)=>array_intersect_key($m,array_flip(['symbol','current','at','observed_at_ms','period_ms','period'])),$a['markets']??[]);$rows[]=$a;
        }
        $json=json_encode(['accounts'=>$rows,'time'=>$ops['time'],'warnings'=>$ops['warnings']??[]],JSON_THROW_ON_ERROR);
        $this->db->prepare('INSERT OR IGNORE INTO captures(digest,payload) VALUES(?,?)')->execute([hash('sha256',$json),$json]);
    }
    public function pending():bool{return (bool)$this->db->query('SELECT 1 FROM captures LIMIT 1')->fetchColumn();}
    /** Delete only after durable destination commit. Re-delivery is safe by scope/time. */
    public function drain(int $limit=64):int
    {
        $q=$this->db->query('SELECT sequence,digest,payload FROM captures ORDER BY sequence LIMIT '.max(1,min(64,$limit)));$rows=[];$bytes=0;
        while($r=$q->fetch()){if($rows && $bytes+strlen($r['payload'])>4194304){break;}$rows[]=$r;$bytes+=strlen($r['payload']);if($bytes>=4194304){break;}}$q->closeCursor();$n=0;
        foreach($rows as $r){
            if(!hash_equals($r['digest'],hash('sha256',$r['payload']))){throw new \RuntimeException('Damaged valuation capture.');}
            if(!Performance::observe($this->dir,json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR))){break;}
            $this->db->prepare('DELETE FROM captures WHERE sequence=? AND digest=?')->execute([$r['sequence'],$r['digest']]);++$n;
        }
        return $n;
    }
}
