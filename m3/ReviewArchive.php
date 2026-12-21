<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use PDO;
use RuntimeException;
use Trademinator\Client\M1\Database;

/** Lossless review storage. Operator exchange-event decisions always remain active. */
final class ReviewArchive
{
    public const BATCH = 32;
    public const BYTES = 4194304;
    public const TRANSFERS = "status IN ('confirmed','explained','superseded')";
    public const MOVEMENTS = "status='superseded' AND json_valid(evidence_json)
        AND json_type(evidence_json,'$.exchange_event') IS NULL
        AND (source_kind='inventory_shortfall' OR (source_kind='ledger_movement'
            AND decision='reject' AND reason='kraken_ledger_origin_requires_review'))";
    private const TABLES = [
        'transfer_labels'=>['transfer_label_archive',
            'id,account_id,exchange_operation_id,kind,currency,amount,occurred_at,financial_fingerprint,label,status,reason,evidence_json,first_observed_at,updated_at',
            'id,account_id,exchange_operation_id,status,occurred_at',self::TRANSFERS],
        'movement_reviews'=>['movement_review_archive',
            'id,account_id,source_kind,source_ref,currency,amount,at,movement_kind,direction,decision,label,status,reason,evidence_json,first_observed_at,updated_at',
            'id,account_id,source_kind,source_ref,currency,status,at',self::MOVEMENTS],
    ];

    public function __construct(private readonly Database $db) {}

    private static function definition(string $table):array
    {
        return self::TABLES[$table]??throw new RuntimeException('Unknown review table.');
    }

    /** Existing background maintenance worker only. Never migrate a running client's ledger here. */
    public static function maintain(string $dir):array
    {
        $file=$dir.'/client.sqlite';
        if (!is_file($file)) { return []; }
        foreach (['','-wal','-shm','-journal'] as $suffix) {
            if (is_link($file.$suffix)) { throw new RuntimeException('Invalid review archive database path.'); }
        }
        $read=new Database($file,true);
        unset($read);
        return (new self(new Database($file)))->compact();
    }

    /** At most 32 records / 4 MiB per table; one oversized first record moves alone.
     * Both tables commit together. No financial revision, wallet or acquisition lot changes.
     */
    public function compact(?string $account=null):array
    {
        return $this->db->transaction(function()use($account):array {
            if ($account!==null) { $this->db->revision($account); }
            $pdo=$this->db->pdo();$counts=[];
            foreach (self::TABLES as $table=>[$archive,$columns,$indexed,$eligible]) {
                $q=$pdo->prepare("SELECT $columns FROM $table WHERE $eligible"
                    .($account===null?'':' AND account_id=?').' ORDER BY account_id,id LIMIT '.self::BATCH);
                $q->execute($account===null?[]:[$account]);
                $rows=[];$bytes=0;
                while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                    $json=json_encode($row,JSON_THROW_ON_ERROR);
                    if ($rows && $bytes+strlen($json)>self::BYTES) { break; }
                    $rows[]=[$row,$json];$bytes+=strlen($json);
                    if ($bytes>=self::BYTES) { break; }
                }
                $q->closeCursor();
                $keys=explode(',',$indexed);
                $save=$pdo->prepare("INSERT INTO $archive($indexed,payload,digest) VALUES("
                    .implode(',',array_fill(0,count($keys)+2,'?')).')');
                $delete=$pdo->prepare("DELETE FROM $table WHERE account_id=? AND id=?");
                foreach ($rows as [$row,$json]) {
                    $packed=function_exists('gzdeflate')?gzdeflate($json,6):false;
                    $payload=$packed!==false && strlen($packed)<strlen($json)?'Z'.$packed:'J'.$json;
                    foreach ($keys as $i=>$key) { $save->bindValue($i+1,$row[$key]); }
                    $save->bindValue(count($keys)+1,$payload,PDO::PARAM_LOB);
                    $save->bindValue(count($keys)+2,hash('sha256',$json));$save->execute();
                    $delete->execute([$row['account_id'],$row['id']]);
                    if ($delete->rowCount()!==1) { throw new RuntimeException('Review archive source disappeared.'); }
                }
                $counts[$table]=count($rows);
            }
            return $counts;
        });
    }

    /** Read old immutable hard-point databases without migrating them. Predicates use indexed fields only. */
    private static function select(PDO $pdo,string $table,string $where,array $args,string $suffix=''):array
    {
        [$archive,$columns,$indexed]=self::definition($table);
        $sql="SELECT $columns,NULL AS archive_payload,NULL AS archive_digest FROM $table WHERE $where";
        $q=$pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$archive]);
        if ($q->fetchColumn()) {
            $keys=explode(',',$indexed);
            $projection=implode(',',array_map(static fn($key)=>in_array($key,$keys,true)?$key:'NULL',explode(',',$columns)));
            $sql.=" UNION ALL SELECT $projection,payload,digest FROM $archive WHERE $where";
            $args=[...$args,...$args];
        }
        $q->closeCursor();$q=$pdo->prepare($sql.$suffix);$q->execute($args);$rows=[];$seen=[];
        try {
            while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                if (isset($seen[$row['id']])) { throw new RuntimeException('Overlapping review history.'); }
                $seen[$row['id']]=true;
                if ($row['archive_payload']!==null) {
                    $payload=$row['archive_payload'];
                    $json=match($payload[0]??'') {
                        'J'=>substr($payload,1),
                        'Z'=>function_exists('gzinflate')?@gzinflate(substr($payload,1)):false,
                        default=>false,
                    };
                    if (!is_string($json) || !hash_equals($row['archive_digest'],hash('sha256',$json))) {
                        throw new RuntimeException('Review archive is damaged or requires PHP zlib.');
                    }
                    $saved=json_decode($json,true,512,JSON_THROW_ON_ERROR);
                    if (!is_array($saved) || array_keys($saved)!==explode(',',$columns)) {
                        throw new RuntimeException('Invalid review archive record.');
                    }
                    foreach (explode(',',$indexed) as $key) {
                        if ($saved[$key]!==$row[$key]) { throw new RuntimeException('Review archive identity mismatch.'); }
                    }
                    // An unresolved review or operator decision must never be hidden in an archive.
                    if ($table==='transfer_labels') {
                        $eligible=in_array($saved['status'],['confirmed','explained','superseded'],true);
                    } else {
                        $evidence=json_decode($saved['evidence_json'],true,512,JSON_THROW_ON_ERROR);
                        $eligible=$saved['status']==='superseded' && is_array($evidence)
                            && !array_key_exists('exchange_event',$evidence)
                            && ($saved['source_kind']==='inventory_shortfall'
                                || ($saved['source_kind']==='ledger_movement' && $saved['decision']==='reject'
                                    && $saved['reason']==='kraken_ledger_origin_requires_review'));
                    }
                    if (!$eligible) { throw new RuntimeException('Ineligible archived review.'); }
                    $row=$saved;
                } else { unset($row['archive_payload'],$row['archive_digest']); }
                $rows[]=$row;
            }
        } finally { $q->closeCursor(); }
        return $rows;
    }

    public static function history(PDO $pdo,string $table,string $account):array
    {
        return self::select($pdo,$table,'account_id=?',[$account],' ORDER BY id');
    }

    public function transfer(string $account,string $operation):array|false
    {
        return self::select($this->db->pdo(),'transfer_labels','account_id=? AND exchange_operation_id=?',[$account,$operation])[0]??false;
    }

    public function movement(string $account,string $id):array|false
    {
        return self::select($this->db->pdo(),'movement_reviews','account_id=? AND id=?',[$account,$id])[0]??false;
    }

    public function ledgerMovements(string $account,string $ref):array
    {
        return self::select($this->db->pdo(),'movement_reviews',"account_id=? AND source_kind='ledger_movement' AND source_ref=?",[$account,$ref]);
    }

    /** Caller holds the observation transaction. Unchanged archived records stay archived. */
    public function activate(string $table,array $row):void
    {
        if (!$this->db->inTransaction()) { throw new RuntimeException('Review reactivation requires a transaction.'); }
        [$archive,$columns]=self::definition($table);$pdo=$this->db->pdo();
        $q=$pdo->prepare("SELECT 1 FROM $archive WHERE account_id=? AND id=?");$q->execute([$row['account_id'],$row['id']]);
        $archived=(bool)$q->fetchColumn();$q->closeCursor();
        if (!$archived) { return; }
        $keys=explode(',',$columns);
        $pdo->prepare("INSERT INTO $table($columns) VALUES(".implode(',',array_fill(0,count($keys),'?')).')')
            ->execute(array_map(static fn($key)=>$row[$key],$keys));
        $pdo->prepare("DELETE FROM $archive WHERE account_id=? AND id=?")->execute([$row['account_id'],$row['id']]);
    }

    /** Bounded confirmed-label reporting, with counts and rows from the same snapshot. */
    public function confirmedTransfers(string $account,int $limit):array
    {
        return $this->db->transaction(function()use($account,$limit):array {
            $q=$this->db->pdo()->prepare("SELECT (SELECT COUNT(*) FROM transfer_labels WHERE account_id=? AND status='confirmed')
                +(SELECT COUNT(*) FROM transfer_label_archive WHERE account_id=? AND status='confirmed')");
            $q->execute([$account,$account]);$count=(int)$q->fetchColumn();$q->closeCursor();
            return ['count'=>$count,'rows'=>self::select($this->db->pdo(),'transfer_labels',
                "account_id=? AND status='confirmed'",[$account],' ORDER BY occurred_at,id LIMIT '.max(1,min(1000,$limit)))];
        });
    }
}
