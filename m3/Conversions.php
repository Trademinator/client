<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;

/** Reserved document keys cannot be supplied by CSV (SHA-256 keys only). */
final class Conversions
{
    public function __construct(private Database $db) {}

    public function account(string $id):array
    {
        $a=new Accounting($this->db);
        $row=$a->rows('SELECT exchange,supplementary_json FROM exchange_accounts WHERE id=?',[$id])[0];
        return [Numbers::decode($row['supplementary_json']),$row['exchange']];
    }

    public function save(string $id,array $docs):void
    {
        $a=new Accounting($this->db);
        $a->execute('UPDATE exchange_accounts SET supplementary_json=? WHERE id=?',[Numbers::json($docs),$id]);
        $a->execute('DELETE FROM history_watermarks WHERE account_id=?',[$id]);
        $a->touch($id);
    }

    public function infer(string $id,array $event):void
    {
        [$docs,$exchange]=$this->account($id);
        $event['account']=$id;
        $key=hash('sha256',Numbers::json($event));
        $docs['@'.$key]=Numbers::json($event);
        Supplement::events($docs,$exchange);
        $this->save($id,$docs);
    }

    public static function merge(array $docs,array $events):array
    {
        $receipts=$events;
        foreach ($docs as $digest=>$raw) {
            if (!str_starts_with($digest,'@')) { continue; }
            $e=Numbers::decode($raw);
            $key=substr($digest,1);
            $immutable=array_diff_key($e,['confirmed_ms'=>1,'superseded'=>1]);
            if (!hash_equals($key,hash('sha256',Numbers::json($immutable))) || ($e['kind']??null)!=='CONVERSION'
                || empty($e['inferred']) || empty($e['proof']['quotes']) || $e['proof']['checks']<2
                || $e['proof']['verified_ms']-$e['at']<300000) { throw new RuntimeException('conversion_invalid'); }
            $matches=[];
            foreach ($receipts as $k=>$csv) {
                if ($csv['at']+($csv['seconds']?999:0)<$e['start'] || $csv['at']>$e['at']
                    || $csv['from']!==$e['from'] || $csv['to']!==$e['to']) { continue; }
                $matches[$k]=$csv;
            }
            if ($matches) {
                $out=$in='0';
                foreach ($matches as $csv) {
                    $out=Numbers::add($out,$csv['out']);
                    $in=Numbers::add($in,$csv['in']);
                }
                if ($out!==$e['out'] || $in!==$e['in']) { throw new RuntimeException('csv_conflict'); }
                // API fills may use different seconds than the receipt. Match the
                // complete original interval once against the aggregate net legs.
                foreach ($matches as $k=>$csv) { $events[$k]['window']=$e; }
                $e['retired']=true;
            }
            $events[$key]=$e;
        }
        return $events;
    }

    public static function held(Database $db,string $id,string ...$currencies):bool
    {
        return self::pending($db,$id,$currencies,PHP_INT_MAX);
    }

    public static function heldSince(Database $db,string $id,string $currency,int $when):bool
    {
        return self::pending($db,$id,[$currency],$when);
    }

    private static function pending(Database $db,string $id,array $currencies,int $when):bool
    {
        $q=$db->pdo()->prepare("SELECT supplementary_json FROM exchange_accounts WHERE id=? AND instr(supplementary_json,'\"@')>0");
        $q->execute([$id]);
        $json=$q->fetchColumn();
        if (!$json) { return false; }
        foreach (Numbers::decode($json) as $digest=>$raw) {
            if (!str_starts_with($digest,'@')) { continue; }
            $e=Numbers::decode($raw);
            if (!isset($e['confirmed_ms']) && empty($e['superseded'])
                && $e['start']<=$when && in_array($e['to'],$currencies,true)) { return true; }
        }
        return false;
    }
}
