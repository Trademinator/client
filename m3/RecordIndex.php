<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
/** Disposable exact identity index; values are decoded one record at a time. */
final class RecordIndex implements \ArrayAccess,\Countable,\IteratorAggregate
{
    private PDO $db;
    public function __construct()
    {
        $this->db=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA synchronous=FULL; PRAGMA temp_store=FILE; PRAGMA cache_size=-2048; CREATE TABLE records(id TEXT PRIMARY KEY,payload TEXT NOT NULL)');
    }
    public function offsetExists(mixed $id):bool{$q=$this->db->prepare('SELECT 1 FROM records WHERE id=?');$q->execute([(string)$id]);return $q->fetchColumn()!==false;}
    public function offsetGet(mixed $id):mixed{$q=$this->db->prepare('SELECT payload FROM records WHERE id=?');$q->execute([(string)$id]);$value=$q->fetchColumn();return $value===false?null:json_decode($value,true,512,JSON_THROW_ON_ERROR);}
    public function offsetSet(mixed $id,mixed $value):void{$this->db->prepare('INSERT INTO records VALUES(?,?) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload')->execute([(string)$id,json_encode($value,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)]);}
    public function offsetUnset(mixed $id):void{$this->db->prepare('DELETE FROM records WHERE id=?')->execute([(string)$id]);}
    public function count():int{return (int)$this->db->query('SELECT count(*) FROM records')->fetchColumn();}
    public function reverse():\Generator
    {
        $q=$this->db->query('SELECT payload FROM records ORDER BY rowid DESC');
        try{while(($value=$q->fetchColumn())!==false){yield json_decode($value,true,512,JSON_THROW_ON_ERROR);}}finally{$q->closeCursor();}
    }
    public function getIterator():\Traversable
    {
        $q=$this->db->query('SELECT id,payload FROM records ORDER BY rowid');
        try{foreach($q as $row){yield $row['id']=>json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);}}finally{$q->closeCursor();}
    }
}
