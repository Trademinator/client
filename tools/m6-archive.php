<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M6\{LogArchive, Settings};

if (PHP_SAPI !== 'cli' || $argc !== 3) { exit(1); }
try {
    $settings = Settings::logging(json_decode($argv[2], true, 4, JSON_THROW_ON_ERROR));
    exit((new LogArchive($argv[1], $settings))->work());
} catch (Throwable) {
    // Leave queued sources in place. The daemon retries on its next maintenance pass.
    exit(1);
}
