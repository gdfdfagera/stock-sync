<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Inventory;

use PHPUnit\Framework\TestCase;
use StockSync\Inventory\Exception\InvalidQuantityException;
use StockSync\Inventory\Exception\UnknownSkuException;
use StockSync\Inventory\Inventory;
use StockSync\Inventory\Sku;
use StockSync\Queue\SyncQueue;
use StockSync\Tests\Support\TestDatabase;

final class InventoryTest extends TestCase
{
    private \PDO $db;
    private Inventory $inventory;
    private Sku $sku;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->inventory = new Inventory($this->db, new SyncQueue($this->db));
        $this->sku = Sku::fromString(TestDatabase::SKU);
    }

    public function testStockChangeQueuesEveryActiveListing(): void
    {
        $this->inventory->setStock($this->sku, 4, 1000);

        $rows = TestDatabase::queue($this->db);
        self::assertSame(['shopify', 'ebay'], array_column($rows, 'channel'));
        self::assertSame([4, 4], array_map('intval', array_column($rows, 'qty')));
    }

    public function testSameQtyQueuesNothing(): void
    {
        $this->inventory->setStock($this->sku, 5, 1000);

        self::assertCount(0, TestDatabase::queue($this->db));
    }

    public function testSeveralSalesBeforeSyncGiveOneJobWithLatestQty(): void
    {
        $this->inventory->adjust($this->sku, -1, 1000);
        $this->inventory->adjust($this->sku, -1, 1001);
        $this->inventory->adjust($this->sku, -1, 1002);

        $shopify = array_values(array_filter(
            TestDatabase::queue($this->db),
            static fn(array $row): bool => $row['channel'] === 'shopify',
        ));
        self::assertCount(1, $shopify);
        self::assertSame(2, (int) $shopify[0]['qty']);
    }

    public function testSaleCannotTakeStockBelowZero(): void
    {
        self::assertSame(0, $this->inventory->adjust($this->sku, -10, 1000));
        self::assertSame(0, TestDatabase::qty($this->db));
    }

    public function testSaleAtZeroDoesNotQueueAnotherPush(): void
    {
        $this->inventory->setStock($this->sku, 0, 1000);
        $this->db->exec("UPDATE sync_queue SET status = 'done'");

        self::assertSame(0, $this->inventory->adjust($this->sku, -1, 1001));
        self::assertSame(['done', 'done'], array_column(TestDatabase::queue($this->db), 'status'));
    }

    public function testOutOfRangeQtyIsRejectedAndNothingChanges(): void
    {
        foreach ([-1, Inventory::MAX_QTY + 1] as $qty) {
            try {
                $this->inventory->setStock($this->sku, $qty, 1000);
                self::fail("qty $qty was accepted");
            } catch (InvalidQuantityException) {
            }
        }

        $this->expectException(InvalidQuantityException::class);
        try {
            $this->inventory->adjust($this->sku, PHP_INT_MIN, 1000);
        } finally {
            self::assertSame(5, TestDatabase::qty($this->db));
            self::assertCount(0, TestDatabase::queue($this->db));
        }
    }

    public function testUnknownSkuIsRejectedAndNothingQueued(): void
    {
        $this->expectException(UnknownSkuException::class);
        try {
            $this->inventory->adjust(Sku::fromString('NOPE-1'), -1, 1000);
        } finally {
            self::assertCount(0, TestDatabase::queue($this->db));
        }
    }

    public function testInactiveListingIsNotQueued(): void
    {
        $this->db->exec("UPDATE listings SET active = 0 WHERE channel = 'ebay'");
        $this->inventory->setStock($this->sku, 4, 1000);

        self::assertSame(['shopify'], array_column(TestDatabase::queue($this->db), 'channel'));
    }
}
