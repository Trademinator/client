<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use PDO;
use RuntimeException;

/** Immutable content-defined tree: shared bytes, independent roots, no checkpoint delta chain. */
final class CheckpointTree
{
    public static function install(PDO $db):void
    {
        $db->exec('CREATE TABLE checkpoint_nodes(account_id TEXT NOT NULL REFERENCES exchange_accounts(id) ON DELETE CASCADE,digest TEXT NOT NULL,payload BLOB NOT NULL,PRIMARY KEY(account_id,digest)) WITHOUT ROWID');
    }

    public static function save(PDO $db,string $json,string $account):string
    {
        $put=$db->prepare('INSERT OR IGNORE INTO checkpoint_nodes VALUES(?,?,?)');
        $node=static function(string $bytes)use($put,$account):string {
            $hash=hash('sha256',$bytes);
            $packed=gzdeflate($bytes,1);
            $put->bindValue(1,$account);$put->bindValue(2,$hash);$put->bindValue(3,'Z'.$packed,PDO::PARAM_LOB);$put->execute();
            return $hash;
        };
        $nodes=[];$start=0;$rolling=0;$length=strlen($json);
        for ($i=0;$i<$length;++$i) {
            // Low bits forget old input after 12 bytes; insertions resynchronise boundaries.
            $rolling=(($rolling<<1)+ord($json[$i])*2654435761)&0xfff;
            $size=$i-$start+1;
            if (($size>=512 && $rolling===0) || $size>=8192) {
                $nodes[]=$node('L'.substr($json,$start,$size));$start=$i+1;
            }
        }
        if ($start<$length || !$nodes) { $nodes[]=$node('L'.substr($json,$start)); }
        for ($depth=0;count($nodes)>1;++$depth) {
            if ($depth>=15) { throw new RuntimeException('Checkpoint tree too deep.'); }
            $next=[];$group=[];
            foreach ($nodes as $hash) {
                $group[]=$hash;
                if (count($group)>=64 || (count($group)>=8 && (hexdec(substr($hash,0,2))&15)===0)) {
                    $next[]=$node('I'.implode('',$group));$group=[];
                }
            }
            if ($group) { $next[]=$node('I'.implode('',$group)); }
            $nodes=$next;
        }
        return 'T'.$nodes[0];
    }

    public static function read(PDO $db,string $root,string $account):string
    {
        $query=$db->prepare('SELECT payload FROM checkpoint_nodes WHERE account_id=? AND digest=?');
        $visit=function(string $hash,int $depth)use(&$visit,$query,$account):string {
            if ($depth>16 || !preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new RuntimeException('Invalid checkpoint tree.'); }
            $query->execute([$account,$hash]);$packed=$query->fetchColumn();$query->closeCursor();
            $bytes=is_string($packed) && $packed[0]==='Z'?@gzinflate(substr($packed,1),8193):false;
            if (!is_string($bytes) || !hash_equals($hash,hash('sha256',$bytes))) { throw new RuntimeException('Missing or damaged checkpoint node.'); }
            if ($bytes[0]==='L') { return substr($bytes,1); }
            if ($bytes[0]!=='I' || strlen($bytes)<65 || (strlen($bytes)-1)%64!==0 || strlen($bytes)>4097) { throw new RuntimeException('Invalid checkpoint branch.'); }
            $out='';foreach (str_split(substr($bytes,1),64) as $child) { $out.=$visit($child,$depth+1); }
            return $out;
        };
        return $visit(substr($root,1),0);
    }
}
