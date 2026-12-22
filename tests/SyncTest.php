<?php
declare(strict_types=1);

use StockSync\Tests\Support\Assert;
use StockSync\Tests\Support\TestDatabase;
use StockSync\Tests\Support\FakeChannel;
use StockSync\Channel\ChannelError;
use StockSync\Inventory;
use StockSync\SyncQueue;
use StockSync\SyncWorker;

function test_stock_change_queues_every_listing(): void
{
    $db = TestDatabase::create();
    (new Inventory($db, new SyncQueue($db)))->setStock('C9300-24T', 4, 1000);

    $rows = TestDatabase::queue($db);
    Assert::same(2, count($rows));
    Assert::same(['shopify', 'ebay'], array_column($rows, 'channel'));
}

function test_same_qty_does_not_queue_anything(): void
{
    $db = TestDatabase::create();
    (new Inventory($db, new SyncQueue($db)))->setStock('C9300-24T', 5, 1000);

    Assert::same(0, count(TestDatabase::queue($db)));
}

function test_several_sales_before_sync_give_one_job_with_latest_qty(): void
{
    $db = TestDatabase::create();
    $inv = new Inventory($db, new SyncQueue($db));
    $inv->adjust('C9300-24T', -1, 1000);
    $inv->adjust('C9300-24T', -1, 1001);
    $inv->adjust('C9300-24T', -1, 1002);

    $shopify = array_values(array_filter(TestDatabase::queue($db), fn($r) => $r['channel'] === 'shopify'));
    Assert::same(1, count($shopify));
    Assert::same(2, (int) $shopify[0]['qty']);
}

function test_stock_never_goes_negative(): void
{
    $db = TestDatabase::create();
    $new = (new Inventory($db, new SyncQueue($db)))->adjust('C9300-24T', -10, 1000);

    Assert::same(0, $new);
}

function test_worker_pushes_and_marks_done(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify');
    $ebay = new FakeChannel('ebay');
    $stats = (new SyncWorker($queue, [$shopify, $ebay]))->run(1000);

    Assert::same(2, $stats['done']);
    Assert::same([['808950810', 4]], $shopify->pushed);
    Assert::same(['done', 'done'], array_column(TestDatabase::queue($db), 'status'));
}

function test_retryable_error_waits_with_backoff(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('shopify HTTP 503', true)]);
    $worker = new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]);
    $worker->run(1000);

    $row = TestDatabase::queue($db)[0];
    Assert::same('pending', $row['status']);
    Assert::same(1060, (int) $row['next_attempt_at']);

    // not due yet
    $worker->run(1030);
    Assert::same(1, count($shopify->pushed));

    $worker->run(1060);
    Assert::same('done', TestDatabase::queue($db)[0]['status']);
}

function test_retry_after_from_api_wins_over_backoff(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('429', true, 5)]);
    (new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

    Assert::same(1005, (int) TestDatabase::queue($db)[0]['next_attempt_at']);
}

function test_gives_up_after_max_attempts(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $errors = array_fill(0, 3, new ChannelError('shopify HTTP 500', true));
    $worker = new SyncWorker($queue, [new FakeChannel('shopify', $errors), new FakeChannel('ebay')], null, 3);
    foreach ([1000, 2000, 3000] as $t) {
        $worker->run($t);
    }

    $row = TestDatabase::queue($db)[0];
    Assert::same('failed', $row['status']);
    Assert::same(3, (int) $row['attempts']);
}

function test_permanent_error_fails_right_away(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('shopify HTTP 404', false)]);
    (new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

    Assert::same('failed', TestDatabase::queue($db)[0]['status']);
}

function test_sale_during_push_is_not_lost(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    $inv = new Inventory($db, $queue);
    $inv->setStock('C9300-24T', 4, 1000);

    // someone buys one while we're talking to Shopify
    $sold = false;
    $shopify = new FakeChannel('shopify', [], function () use ($inv, &$sold) {
        if (!$sold) {
            $sold = true;
            $inv->adjust('C9300-24T', -1, 1000);
        }
    });
    $worker = new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]);

    // both rows were read before the sale, so both get pushed again
    $stats = $worker->run(1000);
    Assert::same(2, $stats['requeued']);

    $worker->run(1001);
    Assert::same([['808950810', 4], ['808950810', 3]], $shopify->pushed);
    Assert::same(['done', 'done'], array_column(TestDatabase::queue($db), 'status'));
}

function test_switched_off_channel_keeps_its_rows_waiting(): void
{
    $db = TestDatabase::create();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    // only shopify configured, e.g. eBay token missing in .env
    $stats = (new SyncWorker($queue, [new FakeChannel('shopify')]))->run(1000);

    Assert::same(1, $stats['done']);
    Assert::same(['done', 'pending'], array_column(TestDatabase::queue($db), 'status'));
}

function test_invalid_sku_is_rejected(): void
{
    $inv = new Inventory(TestDatabase::create(), new SyncQueue(TestDatabase::create()));
    foreach (['', '   ', "C9300'; DROP TABLE products;--", str_repeat('A', 65), '-C9300', 'C93 00', 'С9300'] as $bad) {
        Assert::throws(InvalidArgumentException::class, fn() => $inv->setStock($bad, 1, 1000));
    }
}

function test_sku_is_trimmed(): void
{
    $db = TestDatabase::create();
    (new Inventory($db, new SyncQueue($db)))->setStock("  C9300-24T ", 4, 1000);

    Assert::same(4, TestDatabase::qty($db));
}

function test_out_of_range_qty_is_rejected(): void
{
    $db = TestDatabase::create();
    $inv = new Inventory($db, new SyncQueue($db));

    Assert::throws(InvalidArgumentException::class, fn() => $inv->setStock('C9300-24T', -1, 1000));
    Assert::throws(InvalidArgumentException::class, fn() => $inv->setStock('C9300-24T', Inventory::MAX_QTY + 1, 1000));
    Assert::throws(InvalidArgumentException::class, fn() => $inv->adjust('C9300-24T', PHP_INT_MIN, 1000));
    Assert::same(5, TestDatabase::qty($db));
}

function test_unknown_sku_is_rejected_and_nothing_queued(): void
{
    $db = TestDatabase::create();
    Assert::throws(RuntimeException::class, fn() => (new Inventory($db, new SyncQueue($db)))->adjust('NOPE-1', -1, 1000));
    Assert::same(0, count(TestDatabase::queue($db)));
}
