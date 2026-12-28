<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\Database;

/** Disposable ledger on disk; never a checkpoint or a source for live recovery. */
final class InventoryPreview
{
    public readonly string $path;
    private string $directory;
    private mixed $lock = null;
    private ?Database $copy = null;
    private bool $ephemeral;
    private ?string $prior=null;

    public function __construct(Database $live, string $account)
    {
        $this->ephemeral = in_array($live->path(),[':memory:',''],true);
        $this->directory = $this->ephemeral
            ? sys_get_temp_dir().'/trademinator-inventory-'.bin2hex(random_bytes(12))
            : (realpath(dirname($live->path())) ?: dirname($live->path())).'/reconciliation';
        $name = preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $account)
            ? $account : hash('sha256', $account);
        $this->path = $this->directory.'/inventory-'.$name.'.sqlite';
        try {
            if (is_link($this->directory) || (!is_dir($this->directory)
                && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory))) {
                throw new RuntimeException('Cannot create inventory validation directory.');
            }
            self::secure($this->directory, 0700);
            $lockPath = $this->path.'.lock';
            if (is_link($lockPath) || ($this->lock = @fopen($lockPath, 'c+b')) === false) {
                throw new RuntimeException('Cannot lock inventory validation database.');
            }
            self::secure($lockPath, 0600);
            if (!flock($this->lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Inventory validation is already running for this account.');
            }
            // Keep the previous disposable result opaque until Soft H authenticates it.
            // No database with pending recovery sidecars is eligible.
            $prior=$this->path.'.prior';
            if (!$this->ephemeral && !is_link($this->path) && is_file($this->path)
                && is_file($this->path.'.soft-h.jsonl') && !is_link($prior)
                && !file_exists($this->path.'-wal') && !file_exists($this->path.'-shm')
                && !file_exists($this->path.'-journal') && @rename($this->path,$prior)) {
                $this->prior=$prior;
            }
            // Only this account's preview is replaced. Never unlink a live SQLite file.
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $file = $this->path.$suffix;
                if (is_link($file) || (file_exists($file) && (!is_file($file) || !@unlink($file)))) {
                    throw new RuntimeException('Cannot reset inventory validation database.');
                }
            }
            $file = @fopen($this->path, 'x+b');
            if ($file === false) { throw new RuntimeException('Cannot create inventory validation database.'); }
            fclose($file);
            self::secure($this->path, 0600);
            $this->copy = new Database($this->path);
            // A single inspectable file, bounded page cache and disk-backed SQLite spills.
            $this->copy->pdo()->exec('PRAGMA journal_mode=DELETE');
            $this->copy->pdo()->exec('PRAGMA cache_size=-8192');
            $this->copy->pdo()->exec('PRAGMA temp_store=FILE');
            $this->copy->pdo()->exec('PRAGMA mmap_size=0');
            // Preserve FULL durability policy even for disposable validation.
            $this->copy->pdo()->exec('PRAGMA synchronous=FULL');
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /** Bounded row copy under one consistent source snapshot. Recovery exports remain complete. */
    public function copyFrom(Database $live,string $account,?array $markets=null):void
    {
        $live->transaction(function()use($live,$account,$markets):void{
            $this->database()->transaction(function()use($live,$account,$markets):void{
                $source=$live->pdo();$target=$this->database()->pdo();
                $ids=$markets===null?null:implode(',',array_map($source->quote(...),$markets));
                foreach(['exchange_accounts','markets','orders','operations','buys_vs_sells','transfer_labels','movement_reviews','transfer_label_archive','movement_review_archive'] as $table){
                    $scope=$table==='exchange_accounts'?'id':'account_id';$filter='';
                    if($ids!==null){
                        if($table==='markets'){$filter=' AND id IN ('.$ids.')';}
                        elseif(in_array($table,['orders','buys_vs_sells'],true)){$filter=' AND market_id IN ('.$ids.')';}
                        elseif($table==='operations'){$filter=' AND currency IN (SELECT base_currency FROM markets WHERE id IN ('.$ids.') UNION SELECT quote_currency FROM markets WHERE id IN ('.$ids.'))';}
                    }
                    $q=$source->prepare('SELECT * FROM '.$table.' WHERE '.$scope.'=?'.$filter.' ORDER BY id');$q->execute([$account]);$insert=null;
                    foreach($q as $row){
                        if(in_array($table,['orders','operations'],true)){
                            $meta=Numbers::decode($row['metadata_json']);unset($meta['m3']['profit_accounting']);$row['metadata_json']=Numbers::json($meta);
                            if($table==='orders'){$row['observations_json']='[]';}
                        }
                        $insert??=$target->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')');
                        $insert->execute(array_values($row));
                    }$q->closeCursor();
                }
            });
        });
    }

    /** Live rows retain their original IDs. Temporary additions must have stable
     * IDs so a retry of the same unresolved exchange history can reuse its prefix. */
    public function rowId(string $account,string $kind,string $key):string
    {
        $hex=hash('sha256',Numbers::json(['preview-v1',$account,$kind,$key]));
        return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);
    }

    public function database(): Database
    {
        return $this->copy ?? throw new RuntimeException('Inventory validation database is closed.');
    }

    /** An authenticated result is retained for inspection only, never opened
     * as the live database. Call after dropping all other preview handles. */
    public function restore(string $digest):bool
    {
        if (!$this->prior || is_link($this->prior) || !is_file($this->prior)
            || !hash_equals($digest,(string)@hash_file('sha256',$this->prior))) { return false; }
        $this->copy=null;
        if (@rename($this->prior,$this->path)) {
            $this->prior=null;
            return true;
        }
        $this->copy=new Database($this->path);
        $this->copy->pdo()->exec('PRAGMA journal_mode=DELETE; PRAGMA synchronous=FULL; PRAGMA cache_size=-8192; PRAGMA temp_store=FILE; PRAGMA mmap_size=0');
        return false;
    }

    public function close(): void
    {
        $this->copy = null;
        if ($this->prior!==null) { @unlink($this->prior); $this->prior=null; }
        if (is_resource($this->lock)) { flock($this->lock, LOCK_UN); fclose($this->lock); }
        $this->lock = null;
        // In-memory live databases are fixtures/embedded use: no durable data directory.
        if ($this->ephemeral) {
            foreach (['', '-wal', '-shm', '-journal', '.lock'] as $suffix) { @unlink($this->path.$suffix); }
            @rmdir($this->directory);
        }
    }

    public function __destruct() { $this->close(); }

    private static function secure(string $path, int $mode): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($path, $mode)) {
            throw new RuntimeException('Cannot secure inventory validation database.');
        }
    }
}
