<?php

declare(strict_types=1);

namespace StockSync\Tests\Integration;

use PHPUnit\Framework\TestCase;
use StockSync\Inventory\Sku;
use StockSync\Infrastructure\Pdo\PdoSyncQueue;
use StockSync\Sync\SyncWorker;
use StockSync\Tests\Support\FakeChannel;
use StockSync\Tests\Support\TestDatabase;

/**
 * Runs against a real MySQL with sql/schema.mysql.sql loaded (CI does this).
 * Skipped locally unless MYSQL_TEST_DSN is set.
 */
final class MySqlTest extends TestCase
{
    private \PDO $db;

    protected function setUp(): void
    {
        $dsn = getenv('MYSQL_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('MYSQL_TEST_DSN is not set');
        }

        // same options as bin/sync.php
        $this->db = new \PDO($dsn, (string) getenv('MYSQL_TEST_USER'), (string) getenv('MYSQL_TEST_PASS'), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db->exec('DELETE FROM sync_queue');
        $this->db->exec('DELETE FROM listings');
        $this->db->exec('DELETE FROM products');
        $this->db->exec("INSERT INTO products (sku, title, qty) VALUES ('C9300-24T', 'Catalyst 9300', 5)");
        $this->db->exec(
            "INSERT INTO listings (sku, channel, external_id) VALUES
             ('C9300-24T', 'shopify', '808950810'), ('C9300-24T', 'ebay', 'C9300-24T')"
        );
    }

    public function testFullFlowOnMySql(): void
    {
        $queue = new PdoSyncQueue($this->db);
        $inventory = TestDatabase::inventory($this->db);
        $sku = Sku::fromString('C9300-24T');

        $inventory->adjust($sku, -1, 1000);
        $inventory->adjust($sku, -1, 1001);
        $inventory->adjust($sku, -10, 1002);

        $shopify = new FakeChannel('shopify');
        $stats = (new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]))->run(1002);

        self::assertSame(2, $stats->done);
        self::assertSame([['808950810', 0]], $shopify->pushed);
    }

    public function testDatabaseAllowsOnlyOnePendingRowPerSkuAndChannel(): void
    {
        $insert = $this->db->prepare(
            "INSERT INTO sync_queue (sku, channel, external_id, qty, status, next_attempt_at, created_at, updated_at)
             VALUES ('C9300-24T', 'ebay', 'C9300-24T', ?, ?, 0, 0, 0)"
        );
        $insert->execute([1, 'pending']);
        $insert->execute([2, 'done']);
        $insert->execute([3, 'done']);

        try {
            $insert->execute([4, 'pending']);
            self::fail('second pending row was accepted');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
    }
}
