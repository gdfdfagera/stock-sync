<?php

declare(strict_types=1);

// One pass over the queue. Run from cron every minute:
// * * * * * php /path/to/stock-sync/bin/sync.php
// Exit codes: 0 ok (or another run holds the lock), 1 run failed, 2 bad config.

use StockSync\Config\Config;
use StockSync\Config\Env;
use StockSync\Infrastructure\Container;

require __DIR__ . '/../vendor/autoload.php';

Env::load(__DIR__ . '/../.env');

try {
    $config = Config::fromEnv();
} catch (Throwable $e) {
    fwrite(STDERR, 'Config error: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

$container = new Container($config);
$logger = $container->logger();

// don't let two cron runs push the same rows at the same time
$lock = fopen($config->lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    $stats = $container->syncWorker()->run(time());
    if ($stats->total() > 0) {
        $logger->info('Run finished: {stats}', ['stats' => $stats]);
    }
} catch (Throwable $e) {
    $logger->critical('Run aborted: {error}', ['error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
