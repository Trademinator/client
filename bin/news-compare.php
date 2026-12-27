<?php
declare(strict_types=1);

use Trademinator\Client\M4\{NewsComparison,Settings};

require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

try {
    if ($argc!==3 || $argv[2]==='' || !is_file($argv[1])) {
        throw new RuntimeException('Usage: php bin/news-compare.php capture.json fixed-seed');
    }
    $input=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);
    $report=NewsComparison::run(Settings::validate($input['config']),$input['events'],$argv[2]);
    echo json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
