<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
/** Disk ordering preserves the exact financial comparator and stable insertion ties. */
final class ReplayEvents
{
    private PDO $db;
    private \PDOStatement $put;
    public function __construct()
    {
        $this->db=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->sqliteCreateCollation('financial_event',static fn($a,$b)=>FinancialSemantics::event(Numbers::decode($a),Numbers::decode($b)));
        $this->db->exec('PRAGMA synchronous=FULL; PRAGMA temp_store=FILE; PRAGMA cache_size=-2048;
            CREATE TABLE events(id INTEGER PRIMARY KEY,sort_key TEXT,payload TEXT);
            CREATE INDEX event_order ON events(sort_key COLLATE financial_event,id)');
        $this->put=$this->db->prepare('INSERT INTO events(sort_key,payload) VALUES(?,?)');
    }
    public function add(array $event):void
    {
        $this->put->execute([Numbers::json(array_intersect_key($event,array_flip(['at','priority','sequence','key']))),Numbers::json($event)]);
    }
    public function groups():\Generator
    {
        $q=$this->db->query('SELECT payload FROM events ORDER BY sort_key COLLATE financial_event,id');$at=null;$group=[];
        try{
            while(($payload=$q->fetchColumn())!==false){
                $event=Numbers::decode($payload);
                if($at!==null && $at!==$event['at']){yield $at=>$group;$group=[];}
                $at=$event['at'];$key=$event['execution']??'operation:'.$event['row']['id'];$group[$key][]=$event;
            }
            if($at!==null){yield $at=>$group;}
        }finally{$q->closeCursor();}
    }
}
