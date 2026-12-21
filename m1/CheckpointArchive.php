<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;

use PDO;
use RuntimeException;

/** Lossless checkpoint history; the latest checkpoint per market always remains active. */
final class CheckpointArchive
{
    public const BATCH = 32;
    private const BYTES = 4194304;
    private const COLUMNS = 'id,account_id,market_id,activity_revision,account_revision,state_json,wallet_balances_json,reconstruction_refs_json,created_at';

    public function __construct(private readonly Database $db) {}

    /** One bounded pass. An oversized first record moves alone, never gets discarded. */
    public function compact(string $account,?string $market=null):int
    {
        return $this->db->transaction(function()use($account,$market):int {
            $pdo=$this->db->pdo();
            $accountQuery=$pdo->prepare('SELECT 1 FROM exchange_accounts WHERE id=?');$accountQuery->execute([$account]);
            if (!$accountQuery->fetchColumn()) { throw new RuntimeException('Unknown account.'); }
            $accountQuery->closeCursor();
            $query=$pdo->prepare('SELECT c.* FROM checkpoints c WHERE c.account_id=?'
                .($market===null?'':' AND c.market_id=?')
                .' AND EXISTS (SELECT 1 FROM checkpoints newer WHERE newer.market_id=c.market_id
                    AND newer.activity_revision>c.activity_revision) ORDER BY c.market_id,c.activity_revision LIMIT '.self::BATCH);
            $query->execute($market===null?[$account]:[$account,$market]);
            $rows=[];$bytes=0;
            while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
                $json=json_encode($row,JSON_THROW_ON_ERROR);
                if ($rows && $bytes+strlen($json)>self::BYTES) { break; }
                $rows[]=[$row,$json];$bytes+=strlen($json);
                if ($bytes>=self::BYTES) { break; }
            }
            $query->closeCursor();
            $save=$pdo->prepare('INSERT INTO checkpoint_archive(id,account_id,market_id,activity_revision,payload,digest) VALUES(?,?,?,?,?,?)');
            $delete=$pdo->prepare('DELETE FROM checkpoints WHERE id=? AND account_id=?');
            foreach ($rows as [$row,$json]) {
                $payload=function_exists('gzdeflate')?CheckpointTree::save($pdo,$json,$row['account_id']):'J'.$json;
                foreach ([$row['id'],$account,$row['market_id'],$row['activity_revision']] as $i=>$value) { $save->bindValue($i+1,$value); }
                $save->bindValue(5,$payload,PDO::PARAM_LOB);$save->bindValue(6,hash('sha256',$json));$save->execute();
                $delete->execute([$row['id'],$account]);
            }
            return count($rows);
        });
    }

    public function repack(int $limit=32):int
    {
        if (!function_exists('gzdeflate')) { return 0; }
        return $this->db->transaction(function()use($limit):int {
            $db=$this->db->pdo();$limit=max(1,min(32,$limit));
            $q=$db->query("SELECT id,account_id,payload,digest FROM checkpoint_archive WHERE substr(payload,1,1)<>CAST('T' AS BLOB) ORDER BY id LIMIT ".$limit);
            $rows=[];$bytes=0;
            while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                $json=$row['payload'][0]==='J'?substr($row['payload'],1):@gzinflate(substr($row['payload'],1));
                if (!is_string($json) || !hash_equals($row['digest'],hash('sha256',$json))) { throw new RuntimeException('Damaged legacy checkpoint.'); }
                if ($rows && $bytes+strlen($json)>self::BYTES) { break; }
                $rows[]=[$row['id'],$json,$row['account_id']];$bytes+=strlen($json);
                if ($bytes>=self::BYTES) { break; }
            }
            $q->closeCursor();$update=$db->prepare('UPDATE checkpoint_archive SET payload=? WHERE id=?');
            foreach ($rows as [$id,$json,$account]) {
                $update->bindValue(1,CheckpointTree::save($db,$json,$account),PDO::PARAM_LOB);$update->bindValue(2,$id);$update->execute();
            }
            return count($rows);
        });
    }

    /** One SQL statement supplies a consistent read snapshot, also for immutable schema-7 archives. */
    public static function history(PDO $pdo,string $account):array
    {
        $sql='SELECT '.self::COLUMNS.',NULL AS archive_payload,NULL AS archive_digest FROM checkpoints WHERE account_id=?';
        $parameters=[$account];
        if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='checkpoint_archive'")->fetchColumn()) {
            $sql.=' UNION ALL SELECT id,account_id,market_id,activity_revision,NULL,NULL,NULL,NULL,NULL,payload,digest
                FROM checkpoint_archive WHERE account_id=?';$parameters[]=$account;
        }
        $query=$pdo->prepare($sql.' ORDER BY id');$query->execute($parameters);$rows=[];$previous=null;
        try {
            while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
                if ($row['id']===$previous) { throw new RuntimeException('Overlapping checkpoint history.'); }
                $previous=$row['id'];
                if ($row['archive_payload']!==null) {
                    $payload=$row['archive_payload'];
                    $json=match($payload[0]??'') {
                        'T'=>CheckpointTree::read($pdo,$payload,$account),
                        'J'=>substr($payload,1),
                        'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1)):false,
                        default=>false,
                    };
                    if (!is_string($json) || !hash_equals($row['archive_digest'],hash('sha256',$json))) {
                        throw new RuntimeException('Checkpoint archive is damaged or requires PHP zlib.');
                    }
                    $saved=json_decode($json,true,512,JSON_THROW_ON_ERROR);
                    if (!is_array($saved) || array_keys($saved)!==explode(',',self::COLUMNS)) {
                        throw new RuntimeException('Invalid checkpoint archive record.');
                    }
                    foreach (['id','account_id','market_id','activity_revision'] as $key) {
                        if ($saved[$key]!==$row[$key]) { throw new RuntimeException('Checkpoint archive identity mismatch.'); }
                    }
                    $row=$saved;
                } else { unset($row['archive_payload'],$row['archive_digest']); }
                $rows[]=$row;
            }
        } finally { $query->closeCursor(); }
        return $rows;
    }
}
