<?php
declare(strict_types=1);

require dirname(__DIR__) . '/m1/bootstrap.php';

use Trademinator\Client\M1\Backup;

try {
    if (count($argv) !== 2 || !str_starts_with($argv[1], '--data-dir=') || substr($argv[1], 11) === '') {
        throw new RuntimeException('Usage: php tools/verify-backups.php --data-dir=/path/to/client-data');
    }
    $directory = realpath(substr($argv[1], 11));
    if ($directory === false || !is_dir($directory)) { throw new RuntimeException('Existing Client data directory required.'); }
    if (function_exists('proc_nice')) { @proc_nice(10); }
    $result = Backup::verifyRetained($directory);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(($result['failed'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
}
