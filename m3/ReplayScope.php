<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Trademinator\Client\M1\Database;

/** Incremental replay of independent currency components. Complex funding events,
 * external writers, changed baselines and unknown evidence always use full replay. */
final class ReplayScope
{
    public function __construct(private Database $db)
    {
        $p=$db->pdo();
        if ($p->query("SELECT 1 FROM sqlite_temp_master WHERE name='replay_scope'")->fetchColumn()) { return; }
        $db->transaction(function()use($p):void {
            $p->exec('CREATE TEMP TABLE replay_scope(account_id TEXT PRIMARY KEY,version INTEGER,profit TEXT,safe INTEGER);
                CREATE TEMP TABLE replay_dirty(account_id TEXT,market_id TEXT,PRIMARY KEY(account_id,market_id)) WITHOUT ROWID');
            foreach (['orders','operations','markets','exchange_accounts','buys_vs_sells'] as $table) {
                $account=$table==='exchange_accounts'?'id':'account_id';
                $columns=array_column($p->query("PRAGMA main.table_info($table)")->fetchAll(),'name');
                if ($table==='exchange_accounts') { $columns=array_diff($columns,['revision','wallet_balances_json','reconciled_revision','reconciled_at','updated_at','label']); }
                if ($table==='markets') { $columns=array_diff($columns,['revision','activity_revision','updated_at','min_quantity','min_notional']); }
                $changed=implode(' OR ',array_map(static fn($c)=>"NEW.\"$c\" IS NOT OLD.\"$c\"",$columns));
                foreach (['INSERT','UPDATE','DELETE'] as $event) {
                    $rows=$event==='UPDATE'?['OLD','NEW']:[$event==='DELETE'?'OLD':'NEW'];$body='';
                    foreach ($rows as $row) {
                        $market=$table==='orders'?"$row.market_id":"'*'";
                        $body.="INSERT OR IGNORE INTO replay_dirty VALUES($row.$account,$market);";
                    }
                    $when=$event==='UPDATE'?"WHEN $changed":'';
                    $p->exec("CREATE TEMP TRIGGER replay_dirty_{$table}_$event AFTER $event ON main.$table $when BEGIN $body END");
                }
            }
        });
    }
    public function markets(string $account,?array $seeds=null):?array
    {
        $p=$this->db->pdo();$q=$p->prepare('SELECT * FROM replay_scope WHERE account_id=?');$q->execute([$account]);$proof=$q->fetch();
        if (!$proof || !$proof['safe'] || (int)$proof['version']!==(int)$p->query('PRAGMA main.data_version')->fetchColumn() || $proof['profit']!==Numbers::json(Profit::identity())) { return null; }
        $q=$p->prepare('SELECT market_id FROM replay_dirty WHERE account_id=?');$q->execute([$account]);$dirty=$seeds??$q->fetchAll(\PDO::FETCH_COLUMN);
        if (!$dirty || in_array('*',$dirty,true)) { return null; }
        $q=$p->prepare('SELECT id,base_currency,quote_currency FROM markets WHERE account_id=?');$q->execute([$account]);$markets=$q->fetchAll();
        $selected=array_fill_keys($dirty,true);$currencies=[];$inventory=array_fill_keys(array_column($markets,'base_currency'),true);
        do {
            $before=count($selected)+count($currencies);
            foreach ($markets as $m) {
                if (isset($selected[$m['id']]) || isset($currencies[$m['base_currency']]) || isset($currencies[$m['quote_currency']])) {
                    $selected[$m['id']]=true;$currencies[$m['base_currency']]=true;
                    // Quote-only cash has no LIFO pool. Global expected balances
                    // remain fresh, but sharing cash alone does not join inventories.
                    if (isset($inventory[$m['quote_currency']])) { $currencies[$m['quote_currency']]=true; }
                }
            }
        } while ($before!==count($selected)+count($currencies));
        if (count($selected)>=count($markets)) { return null; }
        // A newly changed order can introduce a third-currency fee. Inspect only
        // changed rows before trusting the previously certified separation.
        $q=$p->prepare('SELECT o.*,m.base_currency,m.quote_currency FROM orders o JOIN markets m ON m.id=o.market_id
            WHERE o.account_id=? AND o.market_id IN (SELECT market_id FROM replay_dirty WHERE account_id=?)');$q->execute([$account,$account]);
        foreach ($q as $row) { if (!self::ordinaryOrder($row)) { return null; } }
        return array_keys($selected);
    }
    public function previewMarkets(string $account,array $batch):?array
    {
        $q=$this->db->pdo()->prepare("SELECT 1 FROM exchange_accounts WHERE id=? AND supplementary_json<>'{}'");
        $q->execute([$account]);
        if ($q->fetchColumn()) { return null; }
        if (!empty($batch['operations']) || isset($batch['movement_input']) || !(new AccountingReplay($this->db))->rebuilt($account)) { return null; }
        $ids=[];$q=$this->db->pdo()->prepare('SELECT id,base_currency,quote_currency FROM markets WHERE account_id=? AND symbol=?');
        foreach (array_merge($batch['orders'],$batch['trades']) as $row) {
            $q->execute([$account,$row['symbol']]);$market=$q->fetch();$q->closeCursor();
            if (!$market) { return null; }
            foreach ($row['fees']??[] as $fee) { if (!in_array($fee['currency'],[$market['base_currency'],$market['quote_currency']],true)) { return null; } }
            $ids[$market['id']]=true;
        }
        return $ids?$this->markets($account,array_keys($ids)):null;
    }
    private static function ordinaryOrder(array $row):bool
    {
        $fees=Lots::fees($row);
        foreach (Numbers::decode($row['metadata_json'])['m3']['fills']??[] as $fill) { array_push($fees,...($fill['fees']??[])); }
        foreach ($fees as $fee) { if (!in_array($fee['currency'],[$row['base_currency'],$row['quote_currency']],true) && bccomp($fee['cost'],'0',24)!==0) { return false; } }
        return true;
    }
    public function remember(string $account,bool $partial=false):void
    {
        $p=$this->db->pdo();$safe=true;
        if (!$partial) {
            $q=$p->prepare('SELECT o.*,m.base_currency,m.quote_currency FROM orders o JOIN markets m ON m.id=o.market_id WHERE o.account_id=?');$q->execute([$account]);
            foreach ($q as $row) { if (!self::ordinaryOrder($row)) { $safe=false;break; } }$q->closeCursor();
            $q=$p->prepare('SELECT * FROM operations WHERE account_id=?');$q->execute([$account]);
            foreach ($q as $row) {
                $m=Numbers::decode($row['metadata_json'])['m3']??[];
                if (isset($m['evidence']['exchange_event']) || isset($m['evidence']['ndax_dust'])) { $safe=false;break; }
                foreach (Lots::fees($row) as $fee) { if ($fee['currency']!==$row['currency'] && bccomp($fee['cost'],'0',24)!==0) { $safe=false;break 2; } }
            }$q->closeCursor();
        }
        $p->prepare('INSERT OR REPLACE INTO replay_scope VALUES(?,?,?,?)')->execute([$account,(int)$p->query('PRAGMA main.data_version')->fetchColumn(),Numbers::json(Profit::identity()),(int)$safe]);
        $p->prepare('DELETE FROM replay_dirty WHERE account_id=?')->execute([$account]);
    }
}
