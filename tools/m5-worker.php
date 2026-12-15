<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

// Private supervisor entrypoint. No CLI switch supplies qualification evidence or enables trading.
if ($argc !== 2 || !is_string($argv[1]) || $argv[1] === '') {
    fwrite(STDERR, "M5 worker requires one private supervisor job.\n");
    exit(2);
}
exit(\Trademinator\Client\M5\Worker::run($argv[1]));
