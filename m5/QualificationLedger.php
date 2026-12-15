<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use PDO;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Backup,Config,Control,Database,HardPoints};
use Trademinator\Client\M3\{AccountSetup,Numbers};

/** Consistent SQLite copy for qualification only; never open the live ledger as a writer. */
final class QualificationLedger
{
    private ?Database $copy=null;
    private string $directory;
    private readonly string $sourceDirectory;
    private bool $owned=false;
    private bool $archivesCopied=false;

    public function __construct(string $source)
    {
        if (!is_file($source) || is_link($source) || is_file(dirname($source).'/backups/restore-pending.json')) {
            throw new RuntimeException('An existing, healthy client.sqlite is required for qualification.');
        }
        $this->sourceDirectory=realpath(dirname($source)) ?: throw new RuntimeException('Cannot resolve qualification ledger directory.');
        $this->directory=sys_get_temp_dir().'/trademinator-m5-qualification-'.bin2hex(random_bytes(16));
        $oldMask=umask(0077);
        try {
            if (!mkdir($this->directory,0700)) { throw new RuntimeException('Cannot create private qualification directory.'); }
            $this->owned=true;
            if (PHP_OS_FAMILY==='Windows') { Control::hardenWindowsDirectory($this->directory); }
            $read=new PDO('sqlite:'.$source,null,null,[
                PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY,
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            ]);
            $read->exec('PRAGMA busy_timeout=5000');
            if (Database::schemaVersion($read)!==Database::SCHEMA_VERSION) {
                throw new RuntimeException('Qualification requires the current client ledger schema.');
            }
            $path=$this->directory.'/client.sqlite';
            // Unlike copying the main file, this includes committed WAL data.
            $read->exec('VACUUM INTO '.$read->quote($path));
            unset($read);
            if (PHP_OS_FAMILY!=='Windows' && !chmod($path,0600)) { throw new RuntimeException('Cannot secure qualification copy.'); }
            $this->copy=new Database($path);
            if (!$this->copy->integrityCheck()['ok']) { throw new RuntimeException('Qualification copy failed integrity checks.'); }
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        } finally { umask($oldMask); }
    }

    public function database():Database
    {
        return $this->copy??throw new RuntimeException('Qualification copy is closed.');
    }

    /** The only data directory supplied to financial services operating on this copy. */
    public function dataDirectory():string
    {
        $this->database();
        return $this->directory;
    }

    /**
     * Copy immutable Hard H ancestry selected by the frozen SQLite baseline.
     * Source active/candidate pointers may advance independently and are never
     * copied or changed. History's later correction writes stay in this directory.
     */
    public function copyArchives(string $sourceDataDir):void
    {
        $db=$this->database();
        if (realpath($sourceDataDir)!==$this->sourceDirectory) {
            throw new RuntimeException('Archive source does not match the copied ledger.');
        }
        if ($this->archivesCopied) { return; }
        $stage=$this->directory.'/.archives-'.bin2hex(random_bytes(8));
        Backup::ensureDirectory($stage);
        try {
            $verifier=new HardPoints($db,$stage);
            foreach ($db->pdo()->query('SELECT id,hard_t0_json FROM exchange_accounts')->fetchAll() as $row) {
                $account=$row['id'];
                $baseline=Numbers::decode($row['hard_t0_json']);
                $visited=[];
                while (($baseline['kind']??null)==='HardH0') {
                    $id=$baseline['hardpoint_id']??null;
                    if (!is_string($account) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$account)
                        || !is_string($id) || !preg_match('/^[0-9]{10,18}$/D',$id)) {
                        throw new RuntimeException('Invalid qualification archive identity.');
                    }
                    if (isset($visited[$id])) { throw new RuntimeException('Cyclic qualification archive ancestry.'); }
                    $visited[$id]=true;
                    $relative='hard-points/'.$account.'/'.$id;
                    $target=$stage.'/'.$relative;
                    Backup::ensureDirectory($target);
                    foreach (['manifest.json','hard.json','archive.sqlite'] as $file) {
                        $source=$this->sourceFile($relative.'/'.$file);
                        if (!copy($source,$target.'/'.$file)
                            || (PHP_OS_FAMILY!=='Windows' && !chmod($target.'/'.$file,0600))) {
                            throw new RuntimeException('Cannot copy private qualification archive.');
                        }
                    }
                    // This verifier can create directories and change modes;
                    // it must never be invoked against the source data directory.
                    $hard=$verifier->verify($account,$id);
                    if (($hard['kind']??null)!=='HardH0' || ($hard['snapshot']['account']['id']??null)!==$account
                        || ($baseline['account_id']??null)!==$account || ($baseline['id']??null)!==$id) {
                        throw new RuntimeException('Qualification archive does not match its baseline.');
                    }
                    foreach (['cutoff_ms','revision','parent_hardpoint'] as $key) {
                        if (!array_key_exists($key,$baseline) || !array_key_exists($key,$hard)
                            || $baseline[$key]!==$hard[$key]) {
                            throw new RuntimeException('Qualification archive does not match its baseline.');
                        }
                    }
                    $baseline=Numbers::decode($hard['snapshot']['account']['hard_t0_json']??null);
                }
            }
            if (file_exists($this->directory.'/hard-points') || is_link($this->directory.'/hard-points')
                || !rename($stage.'/hard-points',$this->directory.'/hard-points')) {
                throw new RuntimeException('Cannot publish private qualification archives.');
            }
            $this->archivesCopied=true;
        } finally {
            Backup::removeTree($stage);
        }
    }

    /** Refuse links and missing/nonregular artifacts before following a source path. */
    private function sourceFile(string $relative):string
    {
        $path=$this->sourceDirectory;
        foreach (explode('/',$relative) as $part) {
            if ($part==='' || $part==='.' || $part==='..') { throw new RuntimeException('Unsafe qualification archive path.'); }
            $path=rtrim($path,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$part;
            clearstatcache(true,$path);
            if (is_link($path)) { throw new RuntimeException('Qualification archive path contains a symbolic link.'); }
        }
        if (!is_file($path) || realpath($path)!==$path) {
            throw new RuntimeException('A required qualification archive is missing or unsafe.');
        }
        return $path;
    }

    /** Resolve automatic bindings on this copy only. Never register an account on the source. */
    public function resolveAccount(Config $config,string $exchange,?string $accountId=null,bool $allManagedAccounts=false):array
    {
        $db=$this->database();
        $rows=$db->pdo()->query('SELECT id,exchange FROM exchange_accounts')->fetchAll();
        $existing=array_column($rows,'exchange','id');
        $settings=$config->exchange;
        // Resolve using the same binding rules as M3, but only on the disposable copy.
        if (!$allManagedAccounts) {
            $settings['accounts']=array_values(array_filter($settings['accounts'],static fn($a)=>
                ($a['exchange']??$existing[$a['account_id']??'']??null)===$exchange));
        } else {
            // Shared preparation needs every configured valuation policy, but
            // may not manufacture an empty account as missing transfer context.
            foreach ($settings['accounts'] as $configured) {
                $id=$configured['account_id']??null;
                if ($id!==null ? !isset($existing[$id]) || (isset($configured['exchange']) && $configured['exchange']!==$existing[$id])
                    : !in_array($configured['exchange']??null,$existing,true)) {
                    throw new RuntimeException('Financial preparation requires existing managed ledger accounts.');
                }
            }
        }
        if ($settings['accounts']===[]) { throw new RuntimeException('No configured account for selected exchange.'); }
        $binding=$config->dataDir.'/exchange-account-bindings.json';
        $scratch=dirname($db->path());
        if (is_file($binding) || is_link($binding)) {
            if (is_link($binding) || !copy($binding,$scratch.'/exchange-account-bindings.json')) {
                throw new RuntimeException('Unable to copy existing account bindings.');
            }
            if (PHP_OS_FAMILY!=='Windows') { chmod($scratch.'/exchange-account-bindings.json',0600); }
        }
        $settings=AccountSetup::resolve($db,$settings,$scratch);
        if ($allManagedAccounts) {
            $seen=[];
            foreach ($settings['accounts'] as $configured) {
                $id=$configured['account_id'];
                if (isset($seen[$id]) || !isset($existing[$id])
                    || ($configured['exchange']??$existing[$id])!==$existing[$id]) {
                    throw new RuntimeException('Financial preparation requires unique existing managed ledger accounts.');
                }
                $seen[$id]=true;
            }
        }
        $accounts=array_values(array_filter($settings['accounts'],static fn($a)=>
            ($existing[$a['account_id']]??null)===$exchange && ($accountId===null || $a['account_id']===$accountId)));
        if (count($accounts)!==1 || ($existing[$accounts[0]['account_id']]??null)!==$exchange) {
            throw new RuntimeException('Qualification requires one existing configured account; use --account if ambiguous.');
        }
        $account=$accounts[0];$account['exchange']=$exchange;
        return [$settings,$account];
    }

    public function close():void
    {
        $this->copy=null;
        if ($this->owned && is_dir($this->directory)) {
            Backup::removeTree($this->directory);
            $this->owned=false;
        }
    }
}
