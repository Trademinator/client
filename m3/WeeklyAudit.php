<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger};

/** The audit has no handle to the writable Client database or exchange. */
final class WeeklyAudit
{
    public function __construct(private readonly array $snapshot,public readonly int $since,public readonly int $cutoff)
    {
        if ($since<0 || $since>$cutoff) { throw new RuntimeException('Invalid historical boundary.'); }
    }

    private function index(iterable $rows,bool $trade):iterable
    {
        $fields=$trade?['id','order','symbol','side','timestamp','amount','price','cost','fees']:
            ['id','kind','currency','timestamp','amount','fees'];
        foreach ($rows as $row) {
            $at=$row['timestamp']??null;
            if (!is_int($at)) { throw new RuntimeException('Undated financial evidence.'); }
            if ($at<$this->since || $at>$this->cutoff) { continue; }
            if (array_diff($fields,array_keys($row)) || !is_array($row['fees'])) {
                throw new RuntimeException('Incomplete financial evidence.');
            }
            $key=$trade?$row['symbol'].'|'.$row['id']:$row['id'];
            // Ignore mutable routing metadata, never amounts, timestamps or fees.
            $value=array_intersect_key($row,array_flip($fields));
            ksort($value);
            foreach ($value['fees'] as &$fee) { ksort($fee); }
            unset($fee);
            sort($value['fees']);
            yield $key=>$value;
        }
    }

    private static function projection(Ledger $ledger,string $id,?\PDO $out=null,int $side=0):\PDO
    {
        if($out===null){
            $out=new \PDO('sqlite:',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
            $out->exec('PRAGMA synchronous=FULL; PRAGMA temp_store=FILE; PRAGMA cache_size=-2048;
                CREATE TABLE evidence(side INTEGER,identity TEXT,market TEXT,payload TEXT,PRIMARY KEY(side,identity))');
        }
        $put=$out->prepare('INSERT INTO evidence VALUES(?,?,?,?)');$p=$ledger->database()->pdo();
        $q=$p->prepare('SELECT id FROM markets WHERE account_id=? ORDER BY id');$q->execute([$id]);
        foreach($q as $row){$state=$ledger->marketState($row['id']);
            $put->execute([$side,'market:'.$row['id'],$row['id'],Numbers::json(['lots'=>$state['lots'],'holdings'=>$state['holdings']])]);}
        foreach(['orders','operations'] as $table){
            $q=$p->prepare('SELECT id,market_id,metadata_json FROM '.$table.' WHERE account_id=? ORDER BY id');$q->execute([$id]);
            foreach($q as $row){$meta=Numbers::decode($row['metadata_json'])['m3']??[];
                if(isset($meta['profit_accounting'])){
                    $receipts=ReceiptStore::expand($p,$meta['profit_accounting']);
                    $put->execute([$side,$table.':'.$row['id'],$row['market_id']??'',Numbers::json($receipts)]);
                }
            }
        }
        return $out;
    }

    public function compare(array $batch,?callable $yield=null):array
    {
        if (($batch['history_complete']??false)!==true || !is_int($batch['since_ms']??null) || $batch['since_ms']>$this->since
            || !is_int($batch['at_ms']??null) || $batch['at_ms']<$this->cutoff
            || !is_array($batch['trades']??null) || !is_array($batch['operations']??null)) {
            throw new RuntimeException('Weekly history is incomplete.');
        }
        $copy=Database::temporary();
        $ledger=new Ledger($copy);
        $ledger->restoreAccountSnapshot($this->snapshot);
        $id=$this->snapshot['account']['id'];
        // Only the isolated movement classifier needs a complete history envelope.
        // Its confirmations must also come from the frozen prefix.
        $batch=(new MovementDecisions($copy))->prepare($id,['complete'=>true]+$batch);
        $markets=array_column($this->snapshot['markets'],'symbol','id');
        $local=['trades'=>(function(){
        foreach ($this->snapshot['orders'] as $order) {
            if (Supplement::documented($this->snapshot['account'],$order)) { continue; }
            $fills=Numbers::decode($order['metadata_json'])['m3']['fills']??[];
            $quantity='0';$cost='0';
            foreach ($fills as $fill) {
                yield $fill;
                $quantity=Numbers::add($quantity,$fill['amount']);
                $cost=Numbers::add($cost,$fill['cost']);
            }
            if (bccomp($quantity,$order['filled_quantity'],24)!==0 || bccomp($cost,$order['cost_amount']??'0',24)!==0) {
                throw new RuntimeException('Incomplete local fill history.');
            }
        }
        })(),'operations'=>(function(){
        foreach ($this->snapshot['operations'] as $operation) {
            $meta=Numbers::decode($operation['metadata_json'])['m3']??[];
            if (($meta['origin']??null)==='user_adjustment') { continue; }
            yield $meta['evidence']??throw new RuntimeException('Unverified local funding.');
        }
        })()];
        $issues=[];$affected=[];$counts=[];
        $flag=function(string $reason,array $symbols)use(&$issues,&$affected,$markets):void {
            $issues[$reason]=1+($issues[$reason]??0);
            foreach ($symbols?:array_values($markets) as $symbol) { $affected[$symbol]=true; }
        };
        $funding=function(array $rows)use($markets):array {
            $currencies=[];
            foreach ($rows as $row) {
                $currencies[]=$row['currency'];
                foreach ($row['fees']??[] as $fee) { $currencies[]=$fee['currency']; }
            }
            return array_filter($markets,fn($s)=>array_intersect(explode('/',$s),$currencies));
        };
        foreach ($batch['unclassified_movements']??[] as $row) {
            if (!is_int($row['timestamp']??null)) { throw new RuntimeException('Undated movement.'); }
            if ($row['timestamp']>=$this->since && $row['timestamp']<=$this->cutoff) {
                $flag('unclassified_movement',$funding([$row]));
            }
        }
        foreach ($local as $kind=>$rows) {
            $trade=$kind==='trades';
            $p=$copy->pdo();
            $p->exec('CREATE TEMP TABLE IF NOT EXISTS comparison(side INTEGER,identity TEXT,payload TEXT,PRIMARY KEY(side,identity)); DELETE FROM comparison');
            $find=$p->prepare('SELECT payload FROM comparison WHERE side=? AND identity=?');
            $put=$p->prepare('INSERT OR IGNORE INTO comparison VALUES(?,?,?)');
            foreach([$rows,$batch[$kind]] as $side=>$input){
                foreach($this->index($input,$trade) as $key=>$value){
                    $payload=Numbers::json($value);$find->execute([$side,$key]);$old=$find->fetchColumn();
                    if($old!==false && $old!==$payload){throw new RuntimeException('Conflicting activity identity.');}
                    $put->execute([$side,$key,$payload]);
                }
            }
            $counts[$kind]=(int)$p->query('SELECT COUNT(*) FROM comparison WHERE side=1')->fetchColumn();
            $different=$p->query('SELECT e.payload expected,a.payload actual FROM comparison e LEFT JOIN comparison a ON a.side=1 AND e.identity=a.identity
                WHERE e.side=0 AND (a.identity IS NULL OR a.payload<>e.payload)
                UNION ALL SELECT NULL,a.payload FROM comparison a WHERE a.side=1 AND NOT EXISTS(SELECT 1 FROM comparison e WHERE e.side=0 AND e.identity=a.identity)');
            foreach($different as $row){
                $both=[];foreach(['expected','actual'] as $column){if($row[$column]!==null){$both[]=Numbers::decode($row[$column]);}}
                $problem=$row['expected']===null?'missing_local':($row['actual']===null?'missing_exchange':'changed');
                $flag($kind.'_'.$problem,$trade?array_column($both,'symbol'):$funding($both));
            }
        }
        if ($yield) { $yield(); }
        $before=self::projection($ledger,$id);
        if ($yield) { $yield(); }
        $next=hrtime(true)+10000000;
        $cooperate=$yield?static function()use(&$next,$yield):void {
            if (hrtime(true)<$next) { return; }
            $yield();
            $next=hrtime(true)+10000000;
        }:null;
        (new Accounting($copy))->rebuild($id,$cooperate);
        self::projection($ledger,$id,$before,1);
        $differences=$before->query('SELECT e.market FROM evidence e LEFT JOIN evidence a ON a.side=1 AND a.identity=e.identity
            WHERE e.side=0 AND (a.identity IS NULL OR e.payload<>a.payload OR e.market<>a.market)
            UNION SELECT a.market FROM evidence a LEFT JOIN evidence e ON e.side=0 AND e.identity=a.identity
            WHERE a.side=1 AND (e.identity IS NULL OR e.payload<>a.payload OR e.market<>a.market)');
        foreach($differences as $row){$key=$row['market'];$flag('inventory_or_profit',isset($markets[$key])?[$markets[$key]]:[]);}
        $symbols=array_keys($affected);
        sort($symbols);
        return ['since_ms'=>$this->since,'cutoff_ms'=>$this->cutoff,'counts'=>$counts,
            'reconciled'=>!$issues,'discrepancies'=>$issues,'blocked_symbols'=>$symbols];
    }
}
