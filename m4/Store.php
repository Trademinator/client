<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use PDO;
use RuntimeException;
use Throwable;

/** An event and its resulting state commit together; real client.sqlite is never opened. */
final class Store
{
    public const MAX_BATCH_EVENTS = 50;
    private PDO $db;
    private mixed $writerLock;
    private bool $writing = false;
    public function __construct(private readonly string $directory)
    {
        if(!is_dir($directory) && !mkdir($directory,0700,true)) { throw new RuntimeException('Cannot create paper directory.'); }
        $path = $directory.'/writer.lock';
        if (is_link($path)) { throw new RuntimeException('Unsafe paper writer lock path.'); }
        $this->writerLock = fopen($path, 'c+b');
        if (!$this->writerLock) { throw new RuntimeException('Cannot open paper writer lock.'); }
        @chmod($path, 0600);
        $this->write(function () use ($directory): void {
            $guard=$directory.'/paper-use.lock';
            if (is_link($guard) || !($this->useLock=fopen($guard,'c+b')) || !flock($this->useLock,LOCK_SH)) {
                throw new RuntimeException('Paper storage guard unavailable.');
            }
            $path=$directory.'/paper.sqlite';
            foreach (['','-wal','-shm','-journal'] as $suffix) {
                if (is_link($path.$suffix)) { throw new RuntimeException('Unsafe paper file.'); }
            }
            try { $this->connect($directory); }
            catch (\PDOException $error) {
                // SQLITE_CORRUPT and SQLITE_NOTADB only. Busy, permissions and disk-full are never corruption.
                if (!in_array(($error->errorInfo[1]??0)&255,[11,26],true)) { throw $error; }
                unset($this->db);
                if (!flock($this->useLock,LOCK_EX|LOCK_NB)) { throw $error; }
                $archive=$directory.'/damaged-'.\Trademinator\Client\M1\Ledger::uuid();
                if (!mkdir($archive,0700)) { throw $error; }
                foreach (['-wal','-shm','-journal',''] as $suffix) {
                    if (is_file($path.$suffix) && !rename($path.$suffix,$archive.'/paper.sqlite'.$suffix)) { throw $error; }
                }
                error_log('Corrupt paper database isolated at '.$archive.'. Starting new simulations.');
                $this->connect($directory);
                if (!flock($this->useLock,LOCK_SH)) { throw $error; }
            }
        });
    }
    private mixed $useLock=null;

    private function connect(string $directory):void
    {
        $this->db=new PDO('sqlite:'.$directory.'/paper.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        chmod($directory.'/paper.sqlite',0600);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS runs(id TEXT PRIMARY KEY, config TEXT NOT NULL, state TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS events(run_id TEXT NOT NULL, sequence INTEGER NOT NULL, id TEXT NOT NULL, digest TEXT NOT NULL, payload TEXT NOT NULL, PRIMARY KEY(run_id,id), UNIQUE(run_id,sequence));');
        if (!in_array('simulation_uuid',array_column($this->db->query('PRAGMA table_info(runs)')->fetchAll(),'name'),true)) {
            $this->db->exec('ALTER TABLE runs ADD COLUMN simulation_uuid TEXT');
        }
        if (!in_array('resolved_config', array_column($this->db->query('PRAGMA table_info(runs)')->fetchAll(), 'name'), true)) {
            $this->db->exec('ALTER TABLE runs ADD COLUMN resolved_config TEXT');
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS wallet_receipts(run_id TEXT,request_id TEXT,digest TEXT,result TEXT,PRIMARY KEY(run_id,request_id)) WITHOUT ROWID');
        $this->db->exec('CREATE TABLE IF NOT EXISTS paper_wallet_flows(run_id TEXT,event_id TEXT,time_ms INTEGER,currency TEXT,amount TEXT,rates TEXT,PRIMARY KEY(run_id,event_id)) WITHOUT ROWID; CREATE INDEX IF NOT EXISTS paper_wallet_flow_time ON paper_wallet_flows(run_id,time_ms)');
        Archive::install($this->db);
        ReplayIndex::install($this->db);ReplayIndex::maintain($this->db);
        // The run state and event cursor are committed together. Bound the WAL independently.
        \Trademinator\Client\M1\SqliteMaintenance::configure($this->db,500);
    }

    public function __destruct()
    {
        unset($this->db);
        if (is_resource($this->useLock)) { fclose($this->useLock); }
        if (is_resource($this->writerLock ?? null)) { fclose($this->writerLock); }
    }
    /** Queue cooperating writers before SQLite instead of competing through its busy polling. */
    private function write(callable $operation): mixed
    {
        if ($this->writing) { return $operation(); }
        $waitStart = Timing::start();
        if (!flock($this->writerLock, LOCK_EX)) { throw new RuntimeException('Cannot acquire paper writer lock.'); }
        Timing::record('sqlite.writer_lock_wait_ms', Timing::elapsed($waitStart));
        $this->writing = true;
        $heldAt = Timing::start();
        try { return $operation(); }
        finally {
            Timing::record('sqlite.writer_lock_held_ms', Timing::elapsed($heldAt));
            $this->writing = false; flock($this->writerLock, LOCK_UN);
        }
    }
    private function transaction(callable $operation): mixed
    {
        return $this->write(function () use ($operation): mixed {
            $began = false;
            try {
                $beginAt = Timing::start();
                $this->db->exec('BEGIN IMMEDIATE'); $began = true;
                Timing::record('sqlite.begin_ms', Timing::elapsed($beginAt));
                $result = $operation();
                $commitAt = Timing::start();
                $this->db->exec('COMMIT'); $began = false;
                Timing::record('sqlite.commit_ms', Timing::elapsed($commitAt));
                return $result;
            } catch (Throwable $error) {
                if ($began) { $this->db->exec('ROLLBACK'); }
                throw $error;
            }
        });
    }
    public static function id(string $id): string
    {
        if(!preg_match('/^[A-Za-z0-9_-]{1,96}$/D',$id)) { throw new RuntimeException('Invalid run ID.'); } return $id;
    }
    public function create(string $id, array $config, bool $legacy=false): array
    {
        self::id($id); $engine=$legacy?new Engine(Settings::validate($config)):new TwoOrderEngine(Settings::validate($config));
        return $this->write(function () use ($id, $engine): array {
            $q=$this->db->prepare('INSERT INTO runs(id,config,state,simulation_uuid) VALUES(?,?,?,?)');
            $q->execute([$id,json_encode($engine->config,JSON_THROW_ON_ERROR),json_encode($engine->state,JSON_THROW_ON_ERROR),\Trademinator\Client\M1\Ledger::uuid()]);
            return $engine->state;
        });
    }
    public function ensure(string $id, array $config): string
    {
        self::id($id); $config = Settings::validate($config);
        return $this->transaction(function () use ($id, $config): string {
            $q = $this->db->prepare('SELECT config FROM runs WHERE id=?'); $q->execute([$id]); $saved = $q->fetchColumn();
            if ($saved === false) { $this->create($id, $config); $result = 'created'; }
            else {
                if (PaperConfig::fingerprint(Settings::validate(json_decode($saved, true, 512, JSON_THROW_ON_ERROR))) !== PaperConfig::fingerprint($config)) {
                    throw new RuntimeException('Paper run '.$id.' already has different settings. Restore its settings or choose a new paper_trading.run_id; existing balances are never reset.');
                }
                try {
                    $run=$this->activeRun($id);
                    $state=$run['state'];
                    foreach (['balances','orders','fills','lots','books','pending','decisions'] as $field) {
                        if (!is_array($state[$field]??null)) { throw new \UnexpectedValueException('Damaged paper state.'); }
                    }
                    if (!is_int($state['sequence']??null) || !is_int($state['time_ms']??null)) {
                        throw new \UnexpectedValueException('Damaged paper cursor.');
                    }
                } catch (\JsonException|\UnexpectedValueException $failure) {
                    $archive='damaged-'.\Trademinator\Client\M1\Ledger::uuid();
                    $this->db->prepare('UPDATE runs SET id=? WHERE id=?')->execute([$archive,$id]);
                    foreach (['events','archived_events','archived_state'] as $table) {
                        $this->db->prepare('UPDATE '.$table.' SET run_id=? WHERE run_id=?')->execute([$archive,$id]);
                    }
                    $this->create($id,$config);
                    error_log('Corrupt paper state isolated as '.$archive.'. Started a fresh simulation.');
                    return 'recovered';
                }
                if ($run['simulation_uuid']===null) {
                    $this->db->prepare('UPDATE runs SET simulation_uuid=? WHERE id=?')->execute([\Trademinator\Client\M1\Ledger::uuid(),$id]);
                }
                $result = 'resumed';
            }
            return $result;
        });
    }
    /** @return resource Held for the complete live session, including public feed startup. */
    public function acquireLiveLock(string $id)
    {
        $path = $this->directory.'/live-'.self::id($id).'.lock';
        if (is_link($path)) { throw new RuntimeException('Unsafe paper lock path.'); }
        $lock = fopen($path, 'c+b');
        if (!$lock) { throw new RuntimeException('Cannot open paper run lock.'); }
        if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); throw new RuntimeException('Paper run '.$id.' is already running.'); }
        @chmod($path, 0600); return $lock;
    }
    /** Read the event index without decoding a potentially large paper ledger. */
    public function latestSequence(string $id): int
    {
        $q=$this->db->prepare('SELECT MAX(sequence) FROM events WHERE run_id=?');
        $q->execute([self::id($id)]);
        return (int)$q->fetchColumn();
    }

    public function run(string $id): array { return $this->readRun($id,true); }
    public function activeRun(string $id): array { return $this->readRun($id,false); }
    private function readRun(string $id,bool $full): array
    {
        $at=Timing::start();
        try {
            $row=Archive::read($this->db,self::id($id),$full)??throw new RuntimeException('Unknown paper run.');
            $result=['simulation_uuid'=>$row['simulation_uuid'],'config'=>$row['config'],'state'=>$row['state']];
            if (($row['resolved_config']??null)!==null) { $result['resolved_config']=$row['resolved_config']; }
            return $result;
        } finally { Timing::record('sqlite.read_state_ms',Timing::elapsed($at)); }
    }
    /** A bounded maintenance pass, safe alongside another updated paper worker. */
    public function compact(string $id): array
    {
        return $this->transaction(function()use($id):array {
            $state=Archive::compact($this->db,$id,$this->activeRun($id)['state']);
            $this->db->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($state,JSON_THROW_ON_ERROR),$id]);
            return $state['_history'];
        });
    }
    public function resolve(string $id, callable $resolve): array
    {
        $run = $this->activeRun($id);
        if (isset($run['resolved_config'])) { return $run['resolved_config']; }
        $config = Settings::validate($resolve($run['config']));
        // Resolve may perform network I/O; only its final local update takes the writer gate.
        $this->write(function () use ($id, $config): void {
            $q = $this->db->prepare('UPDATE runs SET resolved_config=? WHERE id=? AND resolved_config IS NULL');
            $q->execute([json_encode($config, JSON_THROW_ON_ERROR), $id]);
        });
        return $this->activeRun($id)['resolved_config'];
    }
    /** Change only the resolved model pointer; original settings and ledger stay immutable. */
    public function replaceResolvedModel(string $id,string $symbol,string $expected,string $replacement): array
    {
        return $this->write(function () use ($id,$symbol,$expected,$replacement): array {
            $q=$this->db->prepare('SELECT resolved_config FROM runs WHERE id=?');
            $q->execute([self::id($id)]);$raw=$q->fetchColumn();
            if (!is_string($raw)) { throw new RuntimeException('Paper model configuration is unresolved.'); }
            $config=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if (($config['markets'][$symbol]['intelligence']['model_id']??null)!==$expected
                || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/Di',$replacement)) {
                throw new RuntimeException('Paper model selection changed during refresh.');
            }
            $config['markets'][$symbol]['intelligence']['model_id']=$replacement;
            $config=Settings::validate($config);
            $q=$this->db->prepare('UPDATE runs SET resolved_config=? WHERE id=? AND resolved_config=?');
            $q->execute([json_encode($config,JSON_THROW_ON_ERROR),$id,$raw]);
            if ($q->rowCount()!==1) { throw new RuntimeException('Paper model refresh conflicted.'); }
            return $config;
        });
    }

    public function exists(string $id): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM runs WHERE id=?'); $q->execute([self::id($id)]); return $q->fetchColumn() !== false;
    }
    public function automaticIds(): array
    {
        $path = $this->directory.'/automatic-runs.json';
        if (is_file($path)) {
            $ids = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR)['runs'] ?? [];
            if (!is_array($ids)) { throw new RuntimeException('Invalid automatic paper run list.'); }
            foreach ($ids as $id) { self::id($id); }
            return $ids;
        }
        return $this->db->query("SELECT id FROM runs WHERE id LIKE 'auto-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    }
    public function apply(string $id, array $event): array
    {
        return $this->applyBatch($id, [$event]);
    }
    /** Commit a bounded group of captured events and its final state atomically. */
    public function applyBatch(string $id, array $events): array
    {
        return $this->appendBatch($id,$events,false);
    }
    private function appendBatch(string $id,array $events,bool $historical):array
    {
        self::id($id);
        if (!array_is_list($events) || !$events || count($events) > self::MAX_BATCH_EVENTS) {
            throw new RuntimeException('Supply 1–'.self::MAX_BATCH_EVENTS.' events per paper batch.');
        }
        $captured = [];
        foreach ($events as $event) {
            if (!is_array($event) || !is_string($event['id'] ?? null) || $event['id'] === '' || strlen($event['id']) > 200) {
                throw new RuntimeException('Event needs a stable ID.');
            }
            $payload = json_encode($event, JSON_THROW_ON_ERROR);
            $captured[] = [$event, $payload, hash('sha256', $payload)];
        }
        return $this->transaction(function () use ($id, $captured, $historical): array {
            $lookup = $this->db->prepare('SELECT digest FROM events WHERE run_id=? AND id=? UNION ALL SELECT digest FROM archived_events WHERE run_id=? AND id=?');
            $insert = $this->db->prepare('INSERT INTO events VALUES(?,?,?,?,?)');
            $engine = null;
            foreach ($captured as [$event, $payload, $hash]) {
                $lookup->execute([$id, $event['id'],$id, $event['id']]); $old = $lookup->fetchColumn(); $lookup->closeCursor();
                if ($old !== false) {
                    if (!hash_equals($old, $hash)) { throw new RuntimeException('Event ID reused with different content.'); }
                    continue;
                }
                if ($engine === null) {
                    $run = $this->activeRun($id);
                    if (!$historical && !isset($run['state']['dual_price_from'])
                        && !in_array($event['type']??null,['wallet_sync','wallet_deposit'],true)) {
                        Archive::restoreLastPrices($this->db,$id,$run['state']);
                    }
                    $engine = $run['state']['version']===Engine::VERSION
                        ?new Engine($run['config'],$run['state']):new TwoOrderEngine($run['config'],$run['state']);
                }
                if (($event['engine']??null)===TwoOrderEngine::VERSION && $engine::VERSION===Engine::VERSION) {
                    $state=$engine->state;
                    $state['version']=TwoOrderEngine::VERSION;
                    $state['upgraded_from']=Engine::VERSION;
                    $engine=new TwoOrderEngine($engine->config,$state);
                }
                if ($historical) { $engine->replayHistorical($event); }
                else { $engine->apply($event); }
                $this->walletFlow($id,$event);
                $insert->execute([$id, $engine->state['sequence'], $event['id'], $hash, $payload]);
            }
            if ($engine === null) { return ['duplicate' => true]; }
            if ($engine->state['sequence']-($engine->state['_history']['last_sequence']??0)>=Archive::INTERVAL) {
                $engine->state=Archive::compact($this->db,$id,$engine->state);
            }
            $q = $this->db->prepare('UPDATE runs SET state=? WHERE id=?');
            $q->execute([json_encode($engine->state, JSON_THROW_ON_ERROR), $id]);
            return ['sequence' => $engine->state['sequence'], 'orders' => Archive::count($engine->state,'orders'), 'fills' => Archive::count($engine->state,'fills')];
        });
    }
    private function walletFlow(string $id,array $event):void
    {
        if (($event['type']??null)!=='wallet_deposit') { return; }
        $this->db->prepare('INSERT OR REPLACE INTO paper_wallet_flows VALUES(?,?,?,?,?,?)')->execute([
            $id,$event['id'],$event['deposited_at_ms'],$event['currency'],$event['amount'],json_encode($event['rates'],JSON_THROW_ON_ERROR)]);
    }
    /** Worker-owned operation; stale browser scopes and retries cannot alter a replacement run. */
    public function wallet(string $id,string $simulation,string $request,array $event):array
    {
        return $this->transaction(function()use($id,$simulation,$request,$event):array {
            $digest=hash('sha256',json_encode([$simulation,$event],JSON_THROW_ON_ERROR));
            $q=$this->db->prepare('SELECT digest,result FROM wallet_receipts WHERE run_id=? AND request_id=?');
            $q->execute([self::id($id),$request]);$receipt=$q->fetch();
            if ($receipt) {
                if (!hash_equals($receipt['digest'],$digest)) { throw new RuntimeException('Wallet request identity was reused.'); }
                return json_decode($receipt['result'],true,512,JSON_THROW_ON_ERROR);
            }
            $run=$this->activeRun($id);
            if ($run['simulation_uuid']!==$simulation) { throw new RuntimeException('Paper simulation changed. Reload Wallets.'); }
            if ($event['type']==='wallet_sync') {
                $engine=new TwoOrderEngine($run['config']);$engine->apply($event);
                foreach (['events','archived_events','archived_state','paper_history_state','paper_history_meta','paper_history_refs','paper_history_sales','paper_wallet_flows'] as $table) {
                    $this->db->prepare('DELETE FROM '.$table.' WHERE run_id=?')->execute([$id]);
                }
                $simulation=\Trademinator\Client\M1\Ledger::uuid();
                $payload=json_encode($event,JSON_THROW_ON_ERROR);
                $this->db->prepare('INSERT INTO events VALUES(?,?,?,?,?)')->execute([$id,1,$event['id'],hash('sha256',$payload),$payload]);
                $this->db->prepare('UPDATE runs SET state=?,simulation_uuid=? WHERE id=?')
                    ->execute([json_encode($engine->state,JSON_THROW_ON_ERROR),$simulation,$id]);
            } elseif ($event['type']==='wallet_deposit') {
                // applyBatch shares this transaction's writer lock; inline the single event commit.
                $engine=$run['state']['version']===Engine::VERSION?new Engine($run['config'],$run['state']):new TwoOrderEngine($run['config'],$run['state']);
                $engine->apply($event);$this->walletFlow($id,$event);$payload=json_encode($event,JSON_THROW_ON_ERROR);
                $this->db->prepare('INSERT INTO events VALUES(?,?,?,?,?)')->execute([$id,$engine->state['sequence'],$event['id'],hash('sha256',$payload),$payload]);
                $this->db->prepare('UPDATE runs SET state=? WHERE id=?')->execute([json_encode($engine->state,JSON_THROW_ON_ERROR),$id]);
            } else { throw new RuntimeException('Invalid wallet event.'); }
            $result=['complete'=>true,'simulation'=>$simulation,'at_ms'=>$event['time_ms'],
                '_scope'=>$run['simulation_uuid'],'_intent'=>$event['_intent']??null];
            $this->db->prepare('INSERT INTO wallet_receipts VALUES(?,?,?,?)')->execute([$id,$request,$digest,json_encode($result,JSON_THROW_ON_ERROR)]);
            return $result;
        });
    }
    public function events(string $id,?int $through=null): iterable
    {
        $q=$this->db->prepare('SELECT sequence,payload,digest,0 AS archived FROM events WHERE run_id=? AND sequence<=?
            UNION ALL SELECT sequence,payload,digest,1 AS archived FROM archived_events WHERE run_id=? AND sequence<=? ORDER BY sequence');
        $q->execute([self::id($id),$through??PHP_INT_MAX,$id,$through??PHP_INT_MAX]);$sequence=0;
        try {
            while($row=$q->fetch()) {
                if ((int)$row['sequence']!==++$sequence) { throw new RuntimeException('Incomplete paper event history.'); }
                $json=$row['archived']?Archive::unpack($row['payload'],$row['digest']):$row['payload'];
                if (!$row['archived'] && !hash_equals($row['digest'],hash('sha256',$json))) { throw new RuntimeException('Damaged paper event.'); }
                yield json_decode($json,true,512,JSON_THROW_ON_ERROR);
            }
            if ($through!==null && $sequence!==$through) { throw new RuntimeException('Incomplete paper event history.'); }
        } finally { $q->closeCursor(); }
    }
    /** A distinct comparison run; never replaces the original event stream or replay result. */
    public function compareCurrent(string $source,string $target):array
    {
        $run=$this->run($source);$this->create($target,$run['config']);
        foreach($this->events($source,$run['state']['sequence']) as $event){$event['engine']=TwoOrderEngine::VERSION;$this->apply($target,$event);}
        return ['source'=>$source,'source_sequence'=>$run['state']['sequence'],'source_state_sha256'=>hash('sha256',json_encode($run['state'],JSON_THROW_ON_ERROR)),
            'run'=>$target,'report'=>Report::build($this->run($target))];
    }
    public function replay(string $source, string $target): array
    {
        $run=$this->run($source);$this->create($target,$run['config'],($run['state']['upgraded_from']??$run['state']['version'])===Engine::VERSION);
        // A source worker may append meanwhile; replay exactly the state snapshot read above.
        $strictFrom=$run['state']['dual_price_from']??PHP_INT_MAX;
        $sequence=0;
        foreach($this->events($source,$run['state']['sequence']) as $event) {
            $this->appendBatch($target,[$event],++$sequence<$strictFrom);
        }
        $actual=$this->run($target)['state'];
        return ['run'=>$target,'matched'=>$actual===$run['state'],'state_sha256'=>hash('sha256',json_encode($actual,JSON_THROW_ON_ERROR))];
    }
}
