<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use WeakMap;

/**
 * Maintenance owns the exclusive gate. Account workers share the gate and
 * reserve individual wallets. Additional commit locks never wait.
 * No SQLite transaction is held while waiting for public/private read requests.
 */
final class FinancialLease
{
    /** @var WeakMap<Database,object>|null */
    private static ?WeakMap $memoryOwners = null;
    private array $handles = [];
    private array $keys = [];
    private ?array $scope=null;
    private readonly object $owner;
    private bool $closed = false;

    private function __construct(private readonly Database $database, private readonly ?string $databasePath, ?array $accounts)
    {
        $this->owner = new \stdClass();
        try {
            if ($accounts===null) { $this->reserve('',LOCK_EX); return; }
            if (!$accounts) { throw new RuntimeException('Empty account scope.'); }
            if ($databasePath!==null) { $this->reserve('',LOCK_SH); }
            sort($accounts,SORT_STRING);
            $this->scope=$accounts;
            foreach (array_unique($accounts) as $id) {
                if (!is_string($id) || $id==='') { throw new RuntimeException('Invalid account scope.'); }
                $this->reserve('.'.hash('sha256',$id),LOCK_EX);
            }
        } catch (\Throwable $e) { $this->close(); throw $e; }
    }

    private function reserve(string $key,int $mode):void
    {
        if ($this->databasePath===null) {
            self::$memoryOwners ??= new WeakMap();
            $owners=self::$memoryOwners[$this->database]??[];
            if (isset($owners['']) || isset($owners[$key]) || ($key==='' && $owners)) { throw new FinancialPreparationBusy(); }
            $owners[$key]=$this->owner;
            self::$memoryOwners[$this->database]=$owners;
            $this->keys[]=$key;
            return;
        }
        $path = $this->databasePath.'.financial.lock'.$key;
        clearstatcache(true, $path);
        if (is_link($path)) { throw new RuntimeException('Unsafe financial preparation lock path.'); }
        $handle = fopen($path, 'c+b');
        if ($handle === false) { throw new RuntimeException('Cannot open financial preparation lock.'); }
        if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
            fclose($handle);
            throw new RuntimeException('Cannot secure financial preparation lock.');
        }
        if (!flock($handle, $mode | LOCK_NB)) {
            fclose($handle);
            throw new FinancialPreparationBusy();
        }
        $this->handles[] = $handle;
    }

    /** Canonical identity also makes independent Database handles share the same lock and generations. */
    public static function databasePath(Database $database): ?string
    {
        if ($database->path() === ':memory:') { return null; }
        $path = realpath($database->path());
        if ($path === false || !is_file($path)) { throw new RuntimeException('Financial preparation requires an existing local ledger.'); }
        return $path;
    }

    public static function acquire(Database $database, ?array $accounts=null): self
    {
        return new self($database, self::databasePath($database),$accounts);
    }

    /** Possession is explicit; there is no process-wide reentrancy shortcut for unrelated async work. */
    public function assertHeld(Database $database,?string $account=null): void
    {
        $path = self::databasePath($database);
        if ($this->closed || $path !== $this->databasePath
            || ($account!==null && $this->scope!==null && !in_array($account,$this->scope,true))
            || ($path === null && ($database !== $this->database || !$this->keys || (self::$memoryOwners[$database][$this->keys[0]]??null)!==$this->owner))
            || ($path !== null && !is_resource($this->handles[0]??null))) {
            throw new RuntimeException('Financial preparation ownership is missing or expired.');
        }
    }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        if ($this->databasePath === null) {
            $owners=self::$memoryOwners[$this->database]??[];
            foreach ($this->keys as $key) { unset($owners[$key]); }
            self::$memoryOwners[$this->database]=$owners;
        }
        foreach (array_reverse($this->handles) as $handle) {
            flock($handle,LOCK_UN);
            fclose($handle);
        }
    }

    public function __destruct() { $this->close(); }
}
