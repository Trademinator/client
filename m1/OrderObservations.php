<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use PDO;

/** Immutable accepted observations; legacy rows remain readable in old hard points. */
final class OrderObservations
{
    private static function decode(?string $json):array { return $json===null?[]:json_decode($json,true,512,JSON_THROW_ON_ERROR); }
    private static function json(mixed $value):string { return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION); }
    public static function install(PDO $db):void
    {
        $db->exec('CREATE TABLE order_observations(order_id TEXT NOT NULL,account_id TEXT NOT NULL,sequence INTEGER NOT NULL,payload TEXT NOT NULL,
            PRIMARY KEY(order_id,sequence),FOREIGN KEY(order_id,account_id) REFERENCES orders(id,account_id) ON DELETE CASCADE) WITHOUT ROWID;
            CREATE INDEX order_observations_account ON order_observations(account_id,order_id,sequence)');
    }
    /** Caller owns the financial transaction. Migrate an old blob only once, then append one row. */
    public static function append(PDO $db,array $row,array $observation):void
    {
        $q=$db->prepare('SELECT COALESCE(MAX(sequence),-1)+1 FROM order_observations WHERE order_id=?');$q->execute([$row['id']]);$seq=(int)$q->fetchColumn();$q->closeCursor();
        $save=$db->prepare('INSERT INTO order_observations VALUES(?,?,?,?)');
        $legacy=self::decode($row['observations_json']);
        if ($legacy && $seq!==0) { throw new \RuntimeException('Overlapping order observation history.'); }
        foreach($legacy as $event) { $save->execute([$row['id'],$row['account_id'],$seq++,self::json($event)]); }
        $save->execute([$row['id'],$row['account_id'],$seq,self::json($observation)]);
    }
    public static function all(PDO $db,array $row):array
    {
        $events=self::decode($row['observations_json']);
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='order_observations'")->fetchColumn()) { return $events; }
        $q=$db->prepare('SELECT sequence,payload FROM order_observations WHERE order_id=? AND account_id=? ORDER BY sequence');$q->execute([$row['id'],$row['account_id']]);$n=0;
        try { while($event=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($events && $n===0 || (int)$event['sequence']!==$n++) { throw new \RuntimeException('Invalid order observation sequence.'); }
            $events[]=self::decode($event['payload']);
        } } finally { $q->closeCursor(); }
        return $events;
    }
    public static function hydrate(PDO $db,array $rows):array
    {
        foreach($rows as &$row) { $events=self::all($db,$row);if($row['observations_json']==='[]' && $events!==[]){$row['observations_json']=self::json($events);} }return $rows;
    }
}
