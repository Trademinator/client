<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use PDO;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Backup,Config,Control,Database};
use Trademinator\Client\M3\AccountSetup;

/** Consistent SQLite copy for qualification only; never open the live ledger as a writer. */
final class QualificationLedger
{
    private ?Database $copy=null;
    private string $directory;
    private bool $owned=false;

    public function __construct(string $source)
    {
        if (!is_file($source) || is_link($source) || is_file(dirname($source).'/backups/restore-pending.json')) {
            throw new RuntimeException('An existing, healthy client.sqlite is required for qualification.');
        }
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

    /** Resolve automatic bindings on this copy only. Never register an account on the source. */
    public function resolveAccount(Config $config,string $exchange,?string $accountId=null):array
    {
        $db=$this->database();
        $rows=$db->pdo()->query('SELECT id,exchange FROM exchange_accounts')->fetchAll();
        $existing=array_column($rows,'exchange','id');
        $settings=$config->exchange;
        // Resolve using the same binding rules as M3, but only on the disposable copy.
        $settings['accounts']=array_values(array_filter($settings['accounts'],static fn($a)=>
            ($a['exchange']??$existing[$a['account_id']??'']??null)===$exchange));
        if ($settings['accounts']===[]) { throw new RuntimeException('No configured account for selected exchange.'); }
        $binding=$config->dataDir.'/exchange-account-bindings.json';
        $scratch=dirname($db->path());
        if (is_file($binding)) {
            if (is_link($binding) || !copy($binding,$scratch.'/exchange-account-bindings.json')) {
                throw new RuntimeException('Unable to copy existing account bindings.');
            }
            if (PHP_OS_FAMILY!=='Windows') { chmod($scratch.'/exchange-account-bindings.json',0600); }
        }
        $settings=AccountSetup::resolve($db,$settings,$scratch);
        $accounts=array_values(array_filter($settings['accounts'],static fn($a)=>
            $accountId===null || $a['account_id']===$accountId));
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
