<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use StockSync\Channel\ChannelException;
use StockSync\Inventory\Inventory;
use StockSync\Inventory\Sku;
use StockSync\Infrastructure\Pdo\PdoSyncQueue;
use StockSync\Sync\SyncWorker;
use StockSync\Tests\Support\FakeChannel;
use StockSync\Tests\Support\TestDatabase;

final class SyncWorkerTest extends TestCase
{
    private \PDO $db;
    private PdoSyncQueue $queue;
    private Inventory $inventory;
    private Sku $sku;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->queue = new PdoSyncQueue($this->db);
        $this->inventory = TestDatabase::inventory($this->db);
        $this->sku = Sku::fromString(TestDatabase::SKU);
        $this->inventory->setStock($this->sku, 4, 1000);
    }

    public function testPushesAndMarksDone(): void
    {
        $shopify = new FakeChannel('shopify');
        $stats = (new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

        self::assertSame(2, $stats->done);
        self::assertSame([[TestDatabase::SHOPIFY_ITEM_ID, 4]], $shopify->pushed);
        self::assertSame(['done', 'done'], $this->statuses());
    }

    public function testRetryableErrorWaitsWithBackoff(): void
    {
        $shopify = new FakeChannel('shopify', [ChannelException::temporary('shopify HTTP 503')]);
        $worker = new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]);

        $worker->run(1000);
        self::assertSame('pending', $this->statuses()[0]);
        self::assertSame(1060, (int) TestDatabase::queue($this->db)[0]['next_attempt_at']);

        $worker->run(1030); // not due yet
        self::assertCount(1, $shopify->pushed);

        $worker->run(1060);
        self::assertSame('done', $this->statuses()[0]);
    }

    public function testRetryAfterFromApiWinsOverBackoff(): void
    {
        $shopify = new FakeChannel('shopify', [new ChannelException('429', true, 5)]);
        (new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

        self::assertSame(1005, (int) TestDatabase::queue($this->db)[0]['next_attempt_at']);
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        $errors = array_fill(0, 3, ChannelException::temporary('shopify HTTP 500'));
        $channels = [new FakeChannel('shopify', $errors), new FakeChannel('ebay')];
        $worker = new SyncWorker($this->queue, $channels, maxAttempts: 3);
        foreach ([1000, 2000, 3000] as $now) {
            $worker->run($now);
        }

        $row = TestDatabase::queue($this->db)[0];
        self::assertSame('failed', $row['status']);
        self::assertSame(3, (int) $row['attempts']);
    }

    public function testPermanentErrorFailsRightAway(): void
    {
        $shopify = new FakeChannel('shopify', [ChannelException::permanent('shopify HTTP 404')]);
        (new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

        self::assertSame('failed', $this->statuses()[0]);
    }

    public function testUnexpectedExceptionDoesNotBlockTheQueue(): void
    {
        $shopify = new FakeChannel('shopify', [new \TypeError('bug')]);
        $ebay = new FakeChannel('ebay');
        $stats = (new SyncWorker($this->queue, [$shopify, $ebay]))->run(1000);

        self::assertSame(1, $stats->failed);
        self::assertSame(1, $stats->done);
        self::assertSame(['failed', 'done'], $this->statuses());
        self::assertStringContainsString('TypeError: bug', (string) TestDatabase::queue($this->db)[0]['last_error']);
    }

    public function testSaleDuringPushIsNotLost(): void
    {
        $sold = false;
        $shopify = new FakeChannel('shopify', [], function () use (&$sold): void {
            if (!$sold) {
                $sold = true;
                $this->inventory->adjust($this->sku, -1, 1000);
            }
        });
        $worker = new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]);

        // both rows were read before the sale, so both go out again
        self::assertSame(2, $worker->run(1000)->requeued);

        $worker->run(1001);
        self::assertSame([[TestDatabase::SHOPIFY_ITEM_ID, 4], [TestDatabase::SHOPIFY_ITEM_ID, 3]], $shopify->pushed);
        self::assertSame(['done', 'done'], $this->statuses());
    }

    public function testSwitchedOffChannelKeepsItsRowsWaiting(): void
    {
        $stats = (new SyncWorker($this->queue, [new FakeChannel('shopify')]))->run(1000);

        self::assertSame(1, $stats->done);
        self::assertSame(['done', 'pending'], $this->statuses());
    }

    public function testExpiredTokenPausesChannelWithoutBurningRows(): void
    {
        $this->db->exec("INSERT INTO products (sku, qty) VALUES ('WS-C2960X', 3)");
        $this->db->exec("INSERT INTO listings (sku, channel, external_id) VALUES ('WS-C2960X', 'ebay', 'WS-C2960X')");
        $this->inventory->setStock(Sku::fromString('WS-C2960X'), 2, 1000);

        $unauthorized = ChannelException::fromStatus('ebay', 401, 'Invalid access token', null);
        $ebay = new FakeChannel('ebay', [$unauthorized]);
        $stats = (new SyncWorker($this->queue, [new FakeChannel('shopify'), $ebay]))->run(1000);

        self::assertCount(1, $ebay->pushed, 'second eBay row must not be tried after a 401');
        self::assertSame(1, $stats->postponed);
        $ebayRows = array_values(array_filter(
            TestDatabase::queue($this->db),
            static fn(array $row): bool => $row['channel'] === 'ebay',
        ));
        self::assertSame(['pending', 'pending'], array_column($ebayRows, 'status'));
        self::assertSame([0, 0], array_map('intval', array_column($ebayRows, 'attempts')));
        self::assertSame(1300, (int) $ebayRows[0]['next_attempt_at']);
    }

    public function testRateLimitPausesChannelForRetryAfter(): void
    {
        $limited = ChannelException::fromStatus('shopify', 429, 'slow down', '7');
        (new SyncWorker($this->queue, [new FakeChannel('shopify', [$limited]), new FakeChannel('ebay')]))->run(1000);

        $row = TestDatabase::queue($this->db)[0];
        self::assertSame('pending', $row['status']);
        self::assertSame(0, (int) $row['attempts']);
        self::assertSame(1007, (int) $row['next_attempt_at']);
    }

    public function testHugeRetryAfterIsCapped(): void
    {
        $shopify = new FakeChannel('shopify', [new ChannelException('503', true, 86400 * 7)]);
        (new SyncWorker($this->queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

        self::assertSame(1000 + 3600, (int) TestDatabase::queue($this->db)[0]['next_attempt_at']);
    }

    public function testBackoffIsCapped(): void
    {
        self::assertSame(60, SyncWorker::backoff(0));
        self::assertSame(480, SyncWorker::backoff(3));
        self::assertSame(3600, SyncWorker::backoff(50));
    }

    /** @return list<string> */
    private function statuses(): array
    {
        return array_map('strval', array_column(TestDatabase::queue($this->db), 'status'));
    }
}
