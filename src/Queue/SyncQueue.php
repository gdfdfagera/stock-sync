<?php

declare(strict_types=1);

namespace StockSync\Queue;

use StockSync\Inventory\Listing;
use StockSync\Inventory\Sku;

/**
 * Outbox of stock pushes. One pending job per (sku, channel): a newer qty
 * overwrites the pending one, so a channel only gets the latest number.
 */
interface SyncQueue
{
    public function enqueue(Sku $sku, Listing $listing, int $qty, int $now): void;

    /**
     * Pending jobs that are due, only for the given channels.
     *
     * @param list<string> $channels
     * @return list<SyncJob>
     */
    public function due(int $now, array $channels, int $limit): array;

    /** @return bool false if qty changed while pushing, the job then stays pending */
    public function markDone(SyncJob $job, int $now): bool;

    /** Next attempt after $delay seconds, counts an attempt. */
    public function retryLater(SyncJob $job, string $error, int $delay, int $now): void;

    /** Next attempt after $delay seconds without counting an attempt (channel problem). */
    public function postpone(SyncJob $job, string $error, int $delay, int $now): void;

    public function fail(SyncJob $job, string $error, int $now): void;
}
