<?php

declare(strict_types=1);

// One pass over the queue. Run from cron every minute:
// * * * * * php /path/to/stock-sync/bin/sync.php

use StockSync\Channel\Ebay;
use StockSync\Channel\Shopify;
use StockSync\Config\Config;
use StockSync\Config\Env;
use StockSync\Http\CurlHttpClient;
use StockSync\Log\FileLogger;
use StockSync\Queue\SyncQueue;
use StockSync\Sync\SyncWorker;

require __DIR__ . '/../vendor/autoload.php';

Env::load(__DIR__ . '/../.env');

try {
    $config = Config::fromEnv();
} catch (Throwable $e) {
    fwrite(STDERR, 'Config error: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

$logger = new FileLogger($config->logFile);

// don't let two cron runs push the same rows at the same time
$lock = fopen($config->lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    $db = new PDO($config->dbDsn, $config->dbUser, $config->dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $http = new CurlHttpClient();
    $channels = [];
    if ($config->shopify !== null) {
        $channels[] = new Shopify($http, $config->shopify);
    }
    if ($config->ebay !== null) {
        $channels[] = new Ebay($http, $config->ebay);
    }

    $stats = (new SyncWorker(new SyncQueue($db), $channels, $logger))->run(time());

    if ($stats->total() > 0) {
        $logger->info('Run finished: {stats}', ['stats' => $stats]);
    }
} catch (Throwable $e) {
    $logger->critical('Run aborted: {error}', ['error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
