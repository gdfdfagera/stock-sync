<?php

declare(strict_types=1);

// Change stock by hand (admin fixes, imports, support):
//   php bin/stock.php set    C9300-24T 12
//   php bin/stock.php adjust C9300-24T -1
// The change is queued for every active listing, bin/sync.php sends it.
// Exit codes: 0 ok, 1 rejected (unknown SKU, bad value), 2 bad config, 64 usage.

use StockSync\Config\Config;
use StockSync\Config\Env;
use StockSync\Infrastructure\Container;
use StockSync\Inventory\Sku;

require __DIR__ . '/../vendor/autoload.php';

$usage = "Usage: php bin/stock.php set|adjust <SKU> <number>\n";
$args = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
[, $command, $rawSku, $rawNumber] = $args + [null, null, null, null];
$number = filter_var($rawNumber, FILTER_VALIDATE_INT);

if (!in_array($command, ['set', 'adjust'], true) || !is_string($rawSku) || $number === false) {
    fwrite(STDERR, $usage);
    exit(64);
}

Env::load(__DIR__ . '/../.env');

try {
    $config = Config::fromEnv();
} catch (Throwable $e) {
    fwrite(STDERR, 'Config error: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

$container = new Container($config);

try {
    $sku = Sku::fromString($rawSku);
    $inventory = $container->inventory();
    if ($command === 'set') {
        $inventory->setStock($sku, $number, time());
        $qty = $number;
    } else {
        $qty = $inventory->adjust($sku, $number, time());
    }
} catch (InvalidArgumentException | StockSync\Inventory\Exception\UnknownSkuException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

$container->logger()->info('Stock {command} {sku} {number} -> {qty}', [
    'command' => $command,
    'sku' => $sku->value,
    'number' => $number,
    'qty' => $qty,
]);
echo "{$sku->value}: $qty\n";
