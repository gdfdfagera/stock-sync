<?php

declare(strict_types=1);

namespace StockSync\Infrastructure;

use Psr\Log\LoggerInterface;
use StockSync\Channel\Channel;
use StockSync\Config\Config;
use StockSync\Infrastructure\Channel\Ebay;
use StockSync\Infrastructure\Channel\Shopify;
use StockSync\Infrastructure\Http\CurlHttpClient;
use StockSync\Infrastructure\Log\FileLogger;
use StockSync\Infrastructure\Pdo\PdoProductRepository;
use StockSync\Infrastructure\Pdo\PdoSyncQueue;
use StockSync\Infrastructure\Pdo\PdoTransactionRunner;
use StockSync\Inventory\Inventory;
use StockSync\Sync\SyncWorker;

/** Composition root: the only place that knows which implementation goes where. */
final class Container
{
    private ?\PDO $db = null;
    private ?LoggerInterface $logger = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function logger(): LoggerInterface
    {
        return $this->logger ??= new FileLogger($this->config->logFile);
    }

    public function inventory(): Inventory
    {
        return new Inventory(
            new PdoProductRepository($this->db()),
            new PdoSyncQueue($this->db()),
            new PdoTransactionRunner($this->db()),
        );
    }

    public function syncWorker(): SyncWorker
    {
        return new SyncWorker(new PdoSyncQueue($this->db()), $this->channels(), $this->logger());
    }

    /** @return list<Channel> */
    private function channels(): array
    {
        $http = new CurlHttpClient();
        $channels = [];
        if ($this->config->shopify !== null) {
            $channels[] = new Shopify($http, $this->config->shopify);
        }
        if ($this->config->ebay !== null) {
            $channels[] = new Ebay($http, $this->config->ebay);
        }

        return $channels;
    }

    private function db(): \PDO
    {
        return $this->db ??= new \PDO($this->config->dbDsn, $this->config->dbUser, $this->config->dbPass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
