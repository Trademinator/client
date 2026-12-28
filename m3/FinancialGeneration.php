<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Paths;
use WeakMap;

/**
 * Invalidation is significant even when no financial revision changes. A fresh
 * nonce distinguishes a private exchange event from an evaluation's own write
 * invalidation. Sidecars contain no financial data and do not change the schema.
 */
final class FinancialGeneration
{
    /** @var WeakMap<Database,array<string,string>>|null */
    private static ?WeakMap $memory = null;

    private static function path(Database $database, string $account): ?string
    {
        if ($account === '' || strlen($account) > 128 || str_contains($account, "\0")) {
            throw new RuntimeException('Invalid financial generation account.');
        }
        $path = FinancialLease::databasePath($database);
        return $path === null ? null : $path.'.financial-generation-'.hash('sha256', $account);
    }

    public static function current(Database $database, string $account): string
    {
        $path = self::path($database, $account);
        if ($path === null) { return self::$memory[$database][$account] ?? ''; }
        clearstatcache(true, $path);
        if (is_link($path)) { throw new RuntimeException('Unsafe financial generation path.'); }
        if (!file_exists($path)) { return ''; }
        $contents = file_get_contents($path, false, null, 0, 66);
        if (!is_string($contents) || !preg_match('/^[a-f0-9]{64}\n$/D', $contents)) {
            throw new RuntimeException('Invalid financial generation evidence.');
        }
        return substr($contents, 0, 64);
    }

    /** Return this invalidation's token; compare-and-advance prevents adopting an intervening event. */
    public static function advance(Database $database, string $account, ?string $expected = null, ?string &$previous = null): string
    {
        $path = self::path($database, $account);
        $token = bin2hex(random_bytes(32));
        if ($path === null) {
            self::$memory ??= new WeakMap();
            $tokens = self::$memory[$database] ?? [];
            if ($expected !== null && !hash_equals($expected, $tokens[$account] ?? '')) {
                throw new RuntimeException('Financial evidence changed before invalidation.');
            }
            $previous = $tokens[$account] ?? '';
            $tokens[$account] = $token;
            self::$memory[$database] = $tokens;
        } else {
            // This short critical section contains no exchange/public read or
            // SQL operation. Wait for a competing nonce writer so an external
            // invalidation is never dropped merely because its mutex is busy.
            $lockPath = $path.'.lock';
            clearstatcache(true, $lockPath);
            if (is_link($lockPath)) { throw new RuntimeException('Unsafe financial generation lock path.'); }
            $handle = fopen($lockPath, 'c+b');
            if ($handle === false) { throw new RuntimeException('Cannot open financial generation lock.'); }
            try {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod($lockPath, 0600)) {
                    throw new RuntimeException('Cannot secure financial generation lock.');
                }
                if (!flock($handle, LOCK_EX)) {
                    throw new RuntimeException('Cannot lock financial generation.');
                }
                $current = self::current($database, $account);
                if ($expected !== null && !hash_equals($expected, $current)) {
                    throw new RuntimeException('Financial evidence changed before invalidation.');
                }
                // Capture the predecessor under the same lock as the write.
                $previous = $current;
                Paths::atomicWrite($path, $token."\n");
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
        return $token;
    }

    /** Capture every account: transfer attribution can propagate through a chain of managed wallets. */
    public static function snapshot(Database $database): array
    {
        $state = [];
        foreach ($database->pdo()->query('SELECT id,revision FROM exchange_accounts ORDER BY id')->fetchAll() as $row) {
            $state[$row['id']] = ['revision' => (int)$row['revision'], 'generation' => self::current($database, $row['id'])];
        }
        return $state;
    }
}
