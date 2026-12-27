<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger,Backup};

/** Reconstruct archived cost provenance without ever rewriting a published hard point. */
final class History
{
    public function __construct(private Database $db, private string $dataDir)
    {
    }
    public function hasArchives(): bool
    {
        foreach ($this->db->pdo()->query('SELECT hard_t0_json FROM exchange_accounts') as $row) {
            if (in_array(Numbers::decode($row['hard_t0_json'])['kind']??null,['HardH0','HardT1'],true)) {
                return true;
            }
        }return false;
    }
    /** Matching needs operations, not hydrated orders, checkpoints or a replay of every wallet. */
    public function operationSource():Database
    {
        $out=Database::temporary();$p=$out->pdo();
        $copy=static function(string $table,iterable $rows)use($p):void{
            $insert=null;
            foreach($rows as $row){
                if($table==='operations'){$meta=Numbers::decode($row['metadata_json']);unset($meta['m3']['profit_accounting'],$meta['m3']['receipt_storage']);$row['metadata_json']=Numbers::json($meta);}
                $insert??=$p->prepare('INSERT OR IGNORE INTO '.$table.'('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')');
                $insert->execute(array_values($row));
            }
        };
        $this->db->transaction(function()use($out,$copy):void{
            $out->transaction(function()use($copy):void{
                foreach(['exchange_accounts','markets','operations'] as $table){$copy($table,$this->db->pdo()->query('SELECT * FROM '.$table));}
                foreach($this->db->pdo()->query('SELECT id,hard_t0_json FROM exchange_accounts') as $account){
                    $point=Numbers::decode($account['hard_t0_json']);$visited=[];
                    while(in_array($point['kind']??null,['HardH0','HardT1'],true)){
                        $id=$point['hardpoint_id'];
                        if(isset($visited[$id])){throw new RuntimeException('Cyclic hard-point ancestry.');}$visited[$id]=true;
                        $hard=(new \Trademinator\Client\M1\HardPoints($this->db,$this->dataDir))->verify($account['id'],$id);
                        $snapshot=$hard['snapshot'];
                        $copy('markets',$snapshot['markets']);$copy('operations',$snapshot['operations']);
                        $point=Numbers::decode($snapshot['account']['hard_t0_json']);
                        unset($hard,$snapshot);
                    }
                }
            });
        });
        return $out;
    }
    public function expand(bool $rebuild = true): Database
    {
        $out = Database::temporary();
        $target = new Ledger($out);
        $ledger = new Ledger($this->db);
        foreach ($this->db->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $account) {
            $current = $ledger->accountSnapshot($account);
            $chainDb=new \PDO('sqlite:',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
            $chainDb->exec('PRAGMA synchronous=FULL; PRAGMA temp_store=FILE; PRAGMA cache_size=-2048; CREATE TABLE snapshots(position INTEGER PRIMARY KEY,payload TEXT NOT NULL)');
            $put=$chainDb->prepare('INSERT INTO snapshots(payload) VALUES(?)');$put->execute([Numbers::json($current)]);
            $baseline = Numbers::decode($current['account']['hard_t0_json']);
            $visited = [];
            while (in_array($baseline['kind']??null,['HardH0','HardT1'],true)) {
                $id = $baseline['hardpoint_id'];
                if (isset($visited[$id])) {
                    throw new RuntimeException('Cyclic hard-point ancestry.');
                }$visited[$id] = true;
                $hard = (new \Trademinator\Client\M1\HardPoints($this->db, $this->dataDir))->verify($account, $id);
                $put->execute([Numbers::json($hard['snapshot'])]);
                $baseline = Numbers::decode($hard['snapshot']['account']['hard_t0_json']);
            }
            unset($current,$hard);
            $chain=static function()use($chainDb):\Generator{
                $q=$chainDb->query('SELECT payload FROM snapshots ORDER BY position DESC');
                try{while(($json=$q->fetchColumn())!==false){yield Numbers::decode($json);}}finally{$q->closeCursor();}
            };
            $merged=Numbers::decode($chainDb->query('SELECT payload FROM snapshots ORDER BY position DESC LIMIT 1')->fetchColumn());
            $originalOpening = Numbers::decode($merged['account']['opening_balances_json']);
            $cashSeeds = [];
            foreach ($chain() as $snapshot) {
                $merged['account']['supplementary_json']=$snapshot['account']['supplementary_json']??'{}';
                $point = Numbers::decode($snapshot['account']['hard_t0_json']);
                foreach ($point['cash_inventory_seeds'] ?? [] as $marketId => $seed) {
                    $cashSeeds[$marketId] ??= $seed;
                }
                foreach ($point['cost_corrections'] ?? [] as $correction) {
                    foreach ($correction['cash_inventory_seeds'] ?? [] as $marketId => $seed) {
                        $cashSeeds[$marketId] ??= $seed;
                    }
                }
                foreach ($snapshot['markets'] as $market) {
                    foreach (Numbers::decode($market['baseline_lots_json']) as $lot) {
                        if (($lot['origin']['kind'] ?? null) === 'hard_point_cash') {
                            $cashSeeds[$market['id']] ??= $lot;
                        }
                    }
                }
            }
            $maps = [];
            foreach (['markets','orders','operations','signal_decisions'] as $table) {
                $maps[$table] = [];
            }
            foreach ($chain() as $snapshot) {
                foreach (['markets','orders','operations','signal_decisions'] as $table) {
                    foreach ($snapshot[$table] as $row) {
                        if ($table === 'markets' && isset($maps[$table][$row['id']])) {
                            $row['baseline_lots_json'] = $maps[$table][$row['id']]['baseline_lots_json'];
                        } elseif ($table === 'markets' && isset($cashSeeds[$row['id']])) {
                            // A currency first tracked after H0 was seeded from that
                            // point's cash. Replaying the original financial history
                            // must start from the original opening wallet instead.
                            $seed = $cashSeeds[$row['id']];
                            $origin = $seed['origin'] ?? [];
                            if (($origin['kind'] ?? null) !== 'hard_point_cash' || ($origin['account_id'] ?? null) !== $account || !isset($visited[$origin['hardpoint_id'] ?? ''])) {
                                throw new RuntimeException('Cash inventory baseline is not part of the verified hard-point ancestry.');
                            }
                            $quantity = $originalOpening[$row['base_currency']] ?? '0';
                            $lots = bccomp($quantity, '0', 24) === 0 ? [] : [['id' => $seed['id'],'quantity' => $quantity,'unit_cost' => null,
                                'cost_amount' => null,'acquisition_quantity' => $quantity,'acquisition_cost' => null,
                                'acquired_at' => $merged['account']['created_at'],'available_at' => $merged['account']['created_at'],
                                'origin' => ['kind' => 'initial_wallet','account_id' => $account,'reconstructed_from' => $origin]]];
                            $row['baseline_lots_json'] = Numbers::json($lots);
                        }
                        $maps[$table][$row['id']] = $row;
                    }
                }
            }
            foreach ($maps as $table => $rows) {
                $merged[$table] = array_values($rows);
            }
            $merged['buys_vs_sells'] = [];
            $merged['checkpoints'] = [];
            $merged['account']['hard_t0_json'] = null;
            $merged['account']['reconciled_revision'] = null;
            foreach ($merged['operations'] as &$op) {
                $op['lot_consumptions_json'] = '{}';
            }unset($op);
            foreach (['orders','operations'] as $table) {
                foreach ($merged[$table] as &$row) {
                    $meta = Numbers::decode($row['metadata_json']);
                    unset($meta['m3']['inventory_debits']);
                    $row['metadata_json'] = Numbers::json($meta);
                }unset($row);
            }
            $corrections = [];
            foreach ($chain() as $snapshot) {
                $point = Numbers::decode($snapshot['account']['hard_t0_json']);
                foreach ($point['cost_corrections'] ?? [] as $correction) {
                    $corrections[] = $correction;
                }
            }
            foreach ($corrections as $correction) {
                foreach ($merged['operations'] as &$op) {
                    if (isset($correction['operations'][$op['id']])) {
                        $op['metadata_json'] = $correction['operations'][$op['id']];
                    }
                }unset($op);
                foreach ($merged['operations'] as &$op) {
                    if (array_key_exists($op['id'], $correction['price_bases'] ?? [])) { $op['price_basis']=$correction['price_bases'][$op['id']]; }
                }unset($op);
                foreach ($merged['orders'] as &$order) {
                    if (isset($correction['orders'][$order['id']])) { $order['metadata_json']=$correction['orders'][$order['id']]; }
                }unset($order);
            }
            $target->restoreAccountSnapshot($merged);
            if ($rebuild) { (new Accounting($out))->rebuild($account); }
        }
        return $out;
    }
    /** Apply cost-only reconstruction. Wallet amounts and immutable archive hashes must remain identical. */
    public function apply(Database $expanded, string $reason, bool $financialCorrection=false): void
    {
        $source = new Ledger($expanded);
        $real = new Ledger($this->db);
        $math = new Accounting($this->db);
        $this->db->transaction(function () use ($source, $real, $math, $reason, $financialCorrection): void {
            foreach ($this->db->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $account) {
                $current = $real->accountSnapshot($account);
                $full = $source->accountSnapshot($account);
                $baseline = Numbers::decode($current['account']['hard_t0_json']);
                $wallet = $real->expectedBalances($account);
                $fullOps = array_column($full['operations'], null, 'id');
                $changes = [];
                if (in_array($baseline['kind']??null,['HardH0','HardT1'],true)) {
                    $cashSeeds = [];
                    foreach ($current['markets'] as $market) {
                        foreach (Numbers::decode($market['baseline_lots_json']) as $lot) {
                            if (($lot['origin']['kind'] ?? null) === 'hard_point_cash') {
                                $cashSeeds[$market['id']] = $lot;
                            }
                        }
                    }
                    $cutoff = $baseline['cutoff_ms']??$baseline['created_at_ms'];
                    $prefix = $full;
                    foreach (['orders','operations','signal_decisions'] as $table) {
                        $prefix[$table] = array_values(array_filter($prefix[$table], static fn ($row) => Numbers::ms($row['occurred_at']) <= $cutoff));
                    }
                    $prefix['buys_vs_sells'] = [];
                    $prefix['checkpoints'] = [];
                    foreach ($prefix['operations'] as &$op) {
                        $op['lot_consumptions_json'] = '{}';
                    }unset($op);
                    foreach (['orders','operations'] as $table) {
                        foreach ($prefix[$table] as &$row) {
                            $meta = Numbers::decode($row['metadata_json']);
                            unset($meta['m3']['inventory_debits']);
                            $row['metadata_json'] = Numbers::json($meta);
                        }unset($row);
                    }
                    $temp = new Database(':memory:');
                    $prefixLedger = new Ledger($temp);
                    $prefixLedger->restoreAccountSnapshot($prefix);
                    (new Accounting($temp))->rebuild($account);
                    if ($prefixLedger->expectedBalances($account) !== Numbers::decode($current['account']['opening_balances_json'])) {
                        throw new RuntimeException('Cost correction changed archived wallet arithmetic.');
                    }
                    foreach ($prefix['markets'] as $market) {
                        $carry = [];
                        foreach ($prefixLedger->marketLots($market['id']) as $lot) {
                            $key = $lot['source_key'];
                            $lot['id'] = hash('sha256', $baseline['hardpoint_id'].'|'.$key);
                            $lot['origin'] = ['kind' => 'hard_point','source_key' => $key,'account_id' => $account,'hardpoint_id' => $baseline['hardpoint_id'],'acquisition' => $lot['origin']];
                            unset($lot['source_key'],$lot['source_type'],$lot['source_id']);
                            $carry[] = $lot;
                        }
                        $math->execute('UPDATE markets SET baseline_lots_json=? WHERE id=?', [Numbers::json($carry),$market['id']]);
                    }
                    foreach ($prefix['operations'] as $op) {
                        $changes[$op['id']] = $op['metadata_json'];
                    }
                    $baseline['profit']=Profit::identity();
                    $baseline['cost_corrections'][] = ['at' => gmdate('c'),'reason' => $reason,'archive_unchanged' => true,'operations' => $changes]
                        + ($financialCorrection ? ['price_bases'=>array_column($prefix['operations'],'price_basis','id'), 'orders'=>array_column($prefix['orders'],'metadata_json','id')] : [])
                        + ($cashSeeds === [] ? [] : ['cash_inventory_seeds' => $cashSeeds]);
                    $math->execute('UPDATE exchange_accounts SET hard_t0_json=? WHERE id=?', [Numbers::json($baseline),$account]);
                }
                foreach ($current['operations'] as $op) {
                    if (isset($fullOps[$op['id']])) {
                        $math->execute('UPDATE operations SET metadata_json=? WHERE id=?', [$fullOps[$op['id']]['metadata_json'],$op['id']]);
                    }
                }
                if ($financialCorrection) {
                    $baseline['financial_semantics']=FinancialSemantics::VERSION;
                    $math->execute('UPDATE exchange_accounts SET hard_t0_json=?,reconciled_revision=NULL WHERE id=?',[Numbers::json($baseline),$account]);
                    foreach ($current['operations'] as $op) {
                        if (isset($fullOps[$op['id']])) { $math->execute('UPDATE operations SET price_basis=? WHERE id=?',[$fullOps[$op['id']]['price_basis'],$op['id']]); }
                    }
                    $fullOrders=array_column($full['orders'],null,'id');
                    foreach ($current['orders'] as $order) {
                        if(isset($fullOrders[$order['id']])) { $math->execute('UPDATE orders SET metadata_json=? WHERE id=?',[$fullOrders[$order['id']]['metadata_json'],$order['id']]); }
                    }
                }
                foreach ($current['markets'] as $market) {
                    $math->touch($account, $market['id']);
                }
                $math->rebuild($account);
                if ($real->expectedBalances($account) !== $wallet) {
                    throw new RuntimeException('Late transfer correction changed live wallet amounts.');
                }
            }
        });
        foreach ($this->db->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $account) {
            $candidate = $this->dataDir.'/hard-points/'.$account.'/h-candidate.json';
            if (is_file($candidate)) {
                unlink($candidate);
            } // Financial correction requires fresh H1 verification.
        }
    }
}
