<?php
declare(strict_types=1);

use StockSync\Channel\ChannelError;
use StockSync\Inventory;
use StockSync\SyncQueue;
use StockSync\SyncWorker;

function test_stock_change_queues_every_listing(): void
{
    $db = make_db();
    (new Inventory($db, new SyncQueue($db)))->setStock('C9300-24T', 4, 1000);

    $rows = queue_rows($db);
    assert_same(2, count($rows));
    assert_same(['shopify', 'ebay'], array_column($rows, 'channel'));
}

function test_same_qty_does_not_queue_anything(): void
{
    $db = make_db();
    (new Inventory($db, new SyncQueue($db)))->setStock('C9300-24T', 5, 1000);

    assert_same(0, count(queue_rows($db)));
}

function test_several_sales_before_sync_give_one_job_with_latest_qty(): void
{
    $db = make_db();
    $inv = new Inventory($db, new SyncQueue($db));
    $inv->adjust('C9300-24T', -1, 1000);
    $inv->adjust('C9300-24T', -1, 1001);
    $inv->adjust('C9300-24T', -1, 1002);

    $shopify = array_values(array_filter(queue_rows($db), fn($r) => $r['channel'] === 'shopify'));
    assert_same(1, count($shopify));
    assert_same(2, (int) $shopify[0]['qty']);
}

function test_stock_never_goes_negative(): void
{
    $db = make_db();
    $new = (new Inventory($db, new SyncQueue($db)))->adjust('C9300-24T', -10, 1000);

    assert_same(0, $new);
}

function test_worker_pushes_and_marks_done(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify');
    $ebay = new FakeChannel('ebay');
    $stats = (new SyncWorker($queue, [$shopify, $ebay]))->run(1000);

    assert_same(2, $stats['done']);
    assert_same([['808950810', 4]], $shopify->pushed);
    assert_same(['done', 'done'], array_column(queue_rows($db), 'status'));
}

function test_retryable_error_waits_with_backoff(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('shopify HTTP 503', true)]);
    $worker = new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]);
    $worker->run(1000);

    $row = queue_rows($db)[0];
    assert_same('pending', $row['status']);
    assert_same(1060, (int) $row['next_attempt_at']);

    // not due yet
    $worker->run(1030);
    assert_same(1, count($shopify->pushed));

    $worker->run(1060);
    assert_same('done', queue_rows($db)[0]['status']);
}

function test_retry_after_from_api_wins_over_backoff(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('429', true, 5)]);
    (new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

    assert_same(1005, (int) queue_rows($db)[0]['next_attempt_at']);
}

function test_gives_up_after_max_attempts(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $errors = array_fill(0, 3, new ChannelError('shopify HTTP 500', true));
    $worker = new SyncWorker($queue, [new FakeChannel('shopify', $errors), new FakeChannel('ebay')], null, 3);
    foreach ([1000, 2000, 3000] as $t) {
        $worker->run($t);
    }

    $row = queue_rows($db)[0];
    assert_same('failed', $row['status']);
    assert_same(3, (int) $row['attempts']);
}

function test_permanent_error_fails_right_away(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $shopify = new FakeChannel('shopify', [new ChannelError('shopify HTTP 404', false)]);
    (new SyncWorker($queue, [$shopify, new FakeChannel('ebay')]))->run(1000);

    assert_same('failed', queue_rows($db)[0]['status']);
}

function test_sale_during_push_is_not_lost(): void
{
    $db = make_db();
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
    assert_same(2, $stats['requeued']);

    $worker->run(1001);
    assert_same([['808950810', 4], ['808950810', 3]], $shopify->pushed);
    assert_same(['done', 'done'], array_column(queue_rows($db), 'status'));
}

function test_unknown_channel_fails_the_job(): void
{
    $db = make_db();
    $queue = new SyncQueue($db);
    (new Inventory($db, $queue))->setStock('C9300-24T', 4, 1000);

    $stats = (new SyncWorker($queue, [new FakeChannel('shopify')]))->run(1000);
    assert_same(1, $stats['failed']);
}
