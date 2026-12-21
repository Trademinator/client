<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use PDO;
use RuntimeException;

/**
 * Durable market-cycle fence. Only actual exchange order IDs are stored.
 * Neither the M3 accounting database nor the M4 paper database is opened here.
 */
final class Journal
{
    private PDO $db;
    public function __construct(private readonly string $directory)
    {
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory))) {
            throw new RuntimeException('Cannot create safe live execution directory.');
        }
        $path=$directory.'/live-orders.sqlite';
        if (is_link($path)) { throw new RuntimeException('Unsafe live journal path.'); }
        $this->db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        chmod($path,0600);
        $this->db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL');
        \Trademinator\Client\M1\SqliteMaintenance::configure($this->db);
        // M5.1 was never connected to real trading. Do not silently discard any experimental rows.
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='live_orders'")->fetchColumn()
            && (int)$this->db->query('SELECT COUNT(*) FROM live_orders')->fetchColumn()>0) {
            throw new RuntimeException('Nonempty M5.1 journal requires explicit review; no automatic migration.');
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS managed_orders (
            account_id TEXT NOT NULL, exchange TEXT NOT NULL, symbol TEXT NOT NULL,
            order_id TEXT NOT NULL, client_id TEXT, role TEXT NOT NULL, parent_id TEXT,
            side TEXT NOT NULL, price TEXT NOT NULL, expires_at_ms INTEGER NOT NULL,
            PRIMARY KEY(account_id,exchange,symbol,order_id));
            CREATE TABLE IF NOT EXISTS clustered_backups (
                account_id TEXT NOT NULL, exchange TEXT NOT NULL, symbol TEXT NOT NULL, order_id TEXT NOT NULL,
                PRIMARY KEY(account_id,exchange,symbol,order_id));
            CREATE TABLE IF NOT EXISTS market_cycles (
            account_id TEXT NOT NULL, exchange TEXT NOT NULL, symbol TEXT NOT NULL,
            slot INTEGER NOT NULL, phase TEXT NOT NULL, exchange_ids TEXT NOT NULL,
            updated_at_ms INTEGER NOT NULL, PRIMARY KEY(account_id,exchange,symbol));
            CREATE TABLE IF NOT EXISTS market_cycle_events (
            sequence INTEGER PRIMARY KEY AUTOINCREMENT, account_id TEXT NOT NULL, exchange TEXT NOT NULL,
            symbol TEXT NOT NULL, slot INTEGER NOT NULL, phase TEXT NOT NULL, exchange_ids TEXT NOT NULL,
            updated_at_ms INTEGER NOT NULL)');
        CycleArchive::install($this->db);
        ManagedArchive::install($this->db);
    }

    public function remember(array $market,string $id,array $order,?string $parent,?string $clientId,int $expiry):void
    {
        if (($order['role']==='backup')!==($parent!==null) || $id===$parent) {
            throw new RuntimeException('Invalid order relationship.');
        }
        $this->mutate(function()use($market,$id,$order,$parent,$clientId,$expiry):void {
            if ($parent!==null) { ManagedArchive::restore($this->db,$market,$parent); }
            $q=$this->db->prepare('INSERT INTO managed_orders VALUES (?,?,?,?,?,?,?,?,?,?)');
            $q->execute([...self::key($market),$id,$clientId,$order['role'],$parent,$order['side'],$order['price'],$expiry]);
        });
    }

    public function cluster(array $market,string $id,bool $record=false):bool
    {
        self::key($market);
        if ($record) {
            $this->mutate(function()use($market,$id):void {
                ManagedArchive::restore($this->db,$market,$id);
                $this->db->prepare('INSERT OR IGNORE INTO clustered_backups VALUES(?,?,?,?)')->execute([...self::key($market),$id]);
            });
            return true;
        }
        return ManagedArchive::clustered($this->db,$market,$id);
    }

    public function reparent(array $market,string $backup,string $main):void
    {
        $this->mutate(function()use($market,$backup,$main):void {
            ManagedArchive::restore($this->db,$market,$main);
            ManagedArchive::restore($this->db,$market,$backup);
            $row=$this->identity($market,$main);
            if (($row['role']??null)!=='main') { throw new RuntimeException('Missing replacement Main.'); }
            $q=$this->db->prepare("UPDATE managed_orders SET parent_id=? WHERE account_id=? AND exchange=? AND symbol=? AND order_id=? AND role='backup' AND side=?");
            $q->execute([$main,...self::key($market),$backup,$row['side']]);
            if ($q->rowCount()!==1) { throw new RuntimeException('Missing retained Backup.'); }
        });
    }

    public function renew(array $market,string $id,int $expiry):void
    {
        $this->mutate(function()use($market,$id,$expiry):void {
            ManagedArchive::restore($this->db,$market,$id);
            $this->db->prepare('UPDATE managed_orders SET expires_at_ms=? WHERE account_id=? AND exchange=? AND symbol=? AND order_id=?')
                ->execute([$expiry,...self::key($market),$id]);
        });
    }

    public function identity(array $market,string $id):?array
    {
        self::key($market);return (ManagedArchive::reader($this->db))($market,$id);
    }

    private function mutate(callable $work):mixed
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec('UPDATE cycle_archive_state SET indexed_through=indexed_through WHERE id=1');
            $result=$work();$this->db->commit();return $result;
        } catch (\Throwable $error) { $this->db->rollBack();throw $error; }
    }

    public function closureCandidates(array $market):array
    {
        self::key($market);return ManagedArchive::candidates($this->db,$market);
    }

    public function recordClosures(array $market,array $scan,array $terminal,int $at,array $generation,callable $assertCurrent):void
    {
        self::key($market);
        $this->mutate(function()use($market,$scan,$terminal,$at,$generation,$assertCurrent):void {
            $assertCurrent();
            ManagedArchive::certify($this->db,$market,$scan,$terminal,$at,$generation);
            $assertCurrent();
        });
    }

    /** Offline, account-locked maintenance consumes receipts; it never invents terminal evidence. */
    public function compactManaged(array $market):array
    {
        return $this->locked($market,fn():array=>$this->mutate(fn():array=>['archived'=>ManagedArchive::maintain($this->db,$market)]));
    }

    public static function market(array $m): array
    {
        if (!is_string($m['account_id']??null) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$m['account_id'])
            || !is_string($m['exchange']??null) || !preg_match('/^[a-z][a-z0-9]{1,40}$/D',$m['exchange'])
            || !is_string($m['symbol']??null) || !preg_match('/^[A-Z0-9._-]{1,32}\/[A-Z0-9._-]{1,32}$/D',$m['symbol'])) {
            throw new RuntimeException('Invalid live account or spot market identity.');
        }
        return array_intersect_key($m,array_flip(['account_id','exchange','symbol']));
    }

    private static function key(array $m): array
    {
        $m=self::market($m);
        return [$m['account_id'],$m['exchange'],$m['symbol']];
    }

    /** Serialize all currency reservations and writes for this exchange account, including across processes. */
    public function locked(array $m, callable $work): mixed
    {
        [$account,$exchange]=self::key($m);
        $path=$this->directory.'/account-'.hash('sha256',$exchange."\0".$account).'.lock';
        if (is_link($path)) { throw new RuntimeException('Unsafe live account lock path.'); }
        $lock=fopen($path,'c+b');
        if ($lock===false) { throw new RuntimeException('Cannot open account lock.'); }
        chmod($path,0600);
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) { throw new RuntimeException('Another live evaluation owns this account.'); }
            return $work();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public function state(array $m): ?array
    {
        $q=$this->db->prepare('SELECT * FROM market_cycles WHERE account_id=? AND exchange=? AND symbol=?');
        $q->execute(self::key($m));$row=$q->fetch();
        if (!$row) { return null; }
        $row['exchange_ids']=json_decode($row['exchange_ids'],true,32,JSON_THROW_ON_ERROR);
        return $row;
    }

    public function backupInterrupted(array $market,int $slot):bool
    {
        $q=$this->db->prepare("SELECT phase FROM market_cycle_events WHERE account_id=? AND exchange=? AND symbol=? AND slot=? AND phase!='uncertain' ORDER BY sequence DESC LIMIT 1");
        $q->execute([...self::key($market),$slot]);
        return $q->fetchColumn()==='submitting_backup';
    }

    /** Bounded maintenance for an idle journal; the same database transaction protects all moves. */
    public function compact():array
    {
        $this->db->beginTransaction();
        try {
            // Acquire the writer lock before selecting candidates, including across processes.
            $this->db->exec('UPDATE cycle_archive_state SET indexed_through=indexed_through WHERE id=1');
            $result=CycleArchive::maintain($this->db);
            $this->db->commit();return $result;
        } catch (\Throwable $error) { $this->db->rollBack();throw $error; }
    }

    /** Unknown cross-market writes may still consume a shared wallet currency. */
    public function assertNoSharedUncertain(array $m): void
    {
        [$account,$exchange,$symbol]=self::key($m);
        $q=$this->db->prepare("SELECT symbol FROM market_cycles WHERE account_id=? AND exchange=? AND symbol<>?
            AND phase IN ('reconciling','submitting_main','submitting_backup','uncertain')");
        $q->execute([$account,$exchange,$symbol]);
        $currencies=explode('/',$symbol);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $other) {
            if (array_intersect($currencies,explode('/',$other))!==[]) {
                throw new RuntimeException('Unresolved exchange write affects a shared wallet currency.');
            }
        }
    }

    /** Called only while owning the account lock. The durable phase is committed before network I/O. */
    public function mark(array $m,int $slot,string $phase,array $ids,int $now): void
    {
        if ($slot<0 || $now<0 || !in_array($phase,['reconciling','reconciled','submitting_main','submitting_backup','awaiting_evaluation','uncertain','complete'],true)) {
            throw new RuntimeException('Invalid market execution phase.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || $id==='' || strlen($id)>200) { throw new RuntimeException('Invalid exchange order ID.'); }
        }
        $ids=array_values(array_unique($ids));sort($ids,SORT_STRING);
        $args=[...self::key($m),$slot,$phase,json_encode($ids,JSON_THROW_ON_ERROR),$now];
        $this->db->beginTransaction();
        try {
            $this->db->exec('UPDATE cycle_archive_state SET indexed_through=indexed_through WHERE id=1');
            $old=$this->state($m);
            if ($old!==null && $slot<(int)$old['slot']) { throw new RuntimeException('Cannot rewind market evaluation slot.'); }
            foreach ($ids as $id) { ManagedArchive::restore($this->db,$m,$id); }
            $q=$this->db->prepare('INSERT INTO market_cycles(account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms)
                VALUES(?,?,?,?,?,?,?) ON CONFLICT(account_id,exchange,symbol) DO UPDATE SET
                slot=excluded.slot,phase=excluded.phase,exchange_ids=excluded.exchange_ids,updated_at_ms=excluded.updated_at_ms');
            $q->execute($args);
            $q=$this->db->prepare('INSERT INTO market_cycle_events(account_id,exchange,symbol,slot,phase,exchange_ids,updated_at_ms) VALUES(?,?,?,?,?,?,?)');
            $q->execute($args);
            CycleArchive::index($this->db,['sequence'=>(int)$this->db->lastInsertId(),
                'account_id'=>$m['account_id'],'exchange'=>$m['exchange'],'symbol'=>$m['symbol'],
                'phase'=>$phase,'exchange_ids'=>json_encode($ids,JSON_THROW_ON_ERROR),'updated_at_ms'=>$now]);
            CycleArchive::maintain($this->db,$m);
            ManagedArchive::maintain($this->db,$m);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
    }
}
