<?php
declare(strict_types=1);

// Run from cron, e.g. every minute:
// * * * * * php /path/to/stock-sync/bin/sync.php

use StockSync\Channel\Ebay;
use StockSync\Channel\Shopify;
use StockSync\Http\CurlHttpClient;
use StockSync\SyncQueue;
use StockSync\SyncWorker;

require __DIR__ . '/../src/bootstrap.php';
$config = require __DIR__ . '/../config.php';

// don't let two cron runs push the same rows at the same time
$lock = fopen($config['lock_file'], 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$db = new PDO($config['db']['dsn'], $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$http = new CurlHttpClient();
$channels = [];
if ($config['shopify']['token'] !== '') {
    $channels[] = new Shopify($http, $config['shopify']['shop'], $config['shopify']['token'], (int) $config['shopify']['location_id']);
}
if ($config['ebay']['access_token'] !== '') {
    $channels[] = new Ebay($http, $config['ebay']['access_token']);
}

$log = function (string $line) use ($config): void {
    file_put_contents($config['log_file'], date('Y-m-d H:i:s') . ' ' . $line . PHP_EOL, FILE_APPEND);
};

$worker = new SyncWorker(new SyncQueue($db), $channels, $log);
$stats = $worker->run(time());

if (array_sum($stats) > 0) {
    $log(sprintf('run: %d ok, %d retry, %d failed, %d changed during push', $stats['done'], $stats['retry'], $stats['failed'], $stats['requeued']));
}
