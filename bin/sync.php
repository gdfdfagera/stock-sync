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

$log = function (string $line) use ($config): void {
    file_put_contents($config['log_file'], date('Y-m-d H:i:s') . ' ' . $line . PHP_EOL, FILE_APPEND);
};

$http = new CurlHttpClient();
$channels = [];

$shopify = $config['shopify'];
if ($shopify['api_url'] !== '' && $shopify['token'] !== '') {
    $channels[] = new Shopify($http, $shopify['api_url'], $shopify['token'], $shopify['location_id']);
} elseif ($shopify['api_url'] !== '' || $shopify['token'] !== '') {
    $log('shopify is off: set both SHOPIFY_API_URL and SHOPIFY_TOKEN');
}

$ebay = $config['ebay'];
if ($ebay['api_url'] !== '' && $ebay['access_token'] !== '') {
    $channels[] = new Ebay($http, $ebay['api_url'], $ebay['access_token']);
} elseif ($ebay['api_url'] !== '' || $ebay['access_token'] !== '') {
    $log('ebay is off: set both EBAY_API_URL and EBAY_ACCESS_TOKEN');
}

if ($channels === []) {
    $log('no channels configured, check .env');
    exit(1);
}

$worker = new SyncWorker(new SyncQueue($db), $channels, $log);
$stats = $worker->run(time());

if (array_sum($stats) > 0) {
    $log(sprintf('run: %d ok, %d retry, %d failed, %d changed during push', $stats['done'], $stats['retry'], $stats['failed'], $stats['requeued']));
}
