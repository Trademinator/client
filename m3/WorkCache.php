<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Trademinator\Client\M1\Database;

/** Bounded connection-local results. SQL owns both invalidation and cached values,
 * so rollback cannot publish a result for abandoned evidence. Never caches readiness. */
final class WorkCache
{
    public function __construct(private Database $db,private string $name,private array $tables)
    {
        if (!preg_match('/^[a-z_]+$/D',$name)) { throw new \InvalidArgumentException('Invalid cache name.'); }
        $p=$db->pdo();$t=$this->table();
        if ($p->query("SELECT 1 FROM sqlite_temp_master WHERE name='$t'")->fetchColumn()) { return; }
        $db->transaction(function()use($p,$t):void {
            $p->exec("CREATE TEMP TABLE $t(id INTEGER PRIMARY KEY,nonce TEXT NOT NULL);
                INSERT INTO $t VALUES(1,hex(randomblob(16)));
                CREATE TEMP TABLE {$t}_values(scope TEXT PRIMARY KEY,token TEXT,payload TEXT)");
            foreach ($this->tables as $table) {
                if (!in_array($table,['operations','orders','markets','exchange_accounts','movement_reviews'],true)) { throw new \InvalidArgumentException('Invalid cache dependency.'); }
                $columns=array_column($p->query("PRAGMA main.table_info($table)")->fetchAll(),'name');
                if ($table==='exchange_accounts') { $columns=array_diff($columns,['wallet_balances_json','reconciled_revision','reconciled_at','updated_at','label']); }
                $changed=implode(' OR ',array_map(static fn($c)=>"NEW.\"$c\" IS NOT OLD.\"$c\"",$columns));
                foreach (['INSERT','UPDATE','DELETE'] as $event) {
                    $when=$event==='UPDATE'?"WHEN $changed":'';
                    $p->exec("CREATE TEMP TRIGGER {$t}_{$table}_$event AFTER $event ON main.$table $when
                        BEGIN UPDATE $t SET nonce=hex(randomblob(16)); END");
                }
            }
        });
    }
    private function table():string { return 'work_cache_'.$this->name; }
    public function token(mixed $context=[]):string
    {
        $p=$this->db->pdo();
        return hash('sha256',Numbers::json([$p->query('SELECT nonce FROM '.$this->table())->fetchColumn(),
            (int)$p->query('PRAGMA main.data_version')->fetchColumn(),$context]));
    }
    public function get(string $scope,string $token):?array
    {
        $q=$this->db->pdo()->prepare('SELECT payload FROM '.$this->table().'_values WHERE scope=? AND token=?');
        $q->execute([$scope,$token]);$value=$q->fetchColumn();$q->closeCursor();
        return $value===false?null:Numbers::decode($value);
    }
    public function put(string $scope,string $token,array $value):void
    {
        $json=Numbers::json($value);$p=$this->db->pdo();$t=$this->table().'_values';
        // At most eight 2 MiB results. Oversized results are computed normally.
        $p->prepare("DELETE FROM $t WHERE scope=?")->execute([$scope]);
        if (strlen($json)>2097152) { return; }
        $p->exec("DELETE FROM $t WHERE scope IN (SELECT scope FROM $t ORDER BY rowid DESC LIMIT -1 OFFSET 7)");
        $p->prepare("INSERT INTO $t VALUES(?,?,?)")->execute([$scope,$token,$json]);
    }
}
