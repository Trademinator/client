<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use WeakMap;

/**
 * One explicit owner for the whole client ledger. Transfer matching can change
 * several accounts, so an exchange-account lock alone cannot protect preparation.
 * No SQLite transaction is held while waiting for public/private read requests.
 */
final class FinancialLease
{
    /** @var WeakMap<Database,object>|null */
    private static ?WeakMap $memoryOwners = null;
    private mixed $handle = null;
    private readonly object $owner;
    private bool $closed = false;

    private function __construct(private readonly Database $database, private readonly ?string $databasePath)
    {
        $this->owner = new \stdClass();
        if ($databasePath === null) {
            self::$memoryOwners ??= new WeakMap();
            if (isset(self::$memoryOwners[$database])) { throw new FinancialPreparationBusy(); }
            self::$memoryOwners[$database] = $this->owner;
            return;
        }
        $path = $databasePath.'.financial.lock';
        clearstatcache(true, $path);
        if (is_link($path)) { throw new RuntimeException('Unsafe financial preparation lock path.'); }
        $handle = fopen($path, 'c+b');
        if ($handle === false) { throw new RuntimeException('Cannot open financial preparation lock.'); }
        if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
            fclose($handle);
            throw new RuntimeException('Cannot secure financial preparation lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new FinancialPreparationBusy();
        }
        $this->handle = $handle;
    }

    /** Canonical identity also makes independent Database handles share the same lock and generations. */
    public static function databasePath(Database $database): ?string
    {
        if ($database->path() === ':memory:') { return null; }
        $path = realpath($database->path());
        if ($path === false || !is_file($path)) { throw new RuntimeException('Financial preparation requires an existing local ledger.'); }
        return $path;
    }

    public static function acquire(Database $database): self
    {
        return new self($database, self::databasePath($database));
    }

    /** Possession is explicit; there is no process-wide reentrancy shortcut for unrelated async work. */
    public function assertHeld(Database $database): void
    {
        $path = self::databasePath($database);
        if ($this->closed || $path !== $this->databasePath
            || ($path === null && ($database !== $this->database || (self::$memoryOwners[$database] ?? null) !== $this->owner))
            || ($path !== null && !is_resource($this->handle))) {
            throw new RuntimeException('Financial preparation ownership is missing or expired.');
        }
    }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        if ($this->databasePath === null) {
            if ((self::$memoryOwners[$this->database] ?? null) === $this->owner) { unset(self::$memoryOwners[$this->database]); }
        } elseif (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct() { $this->close(); }
}
