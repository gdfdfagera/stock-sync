<?php

declare(strict_types=1);

namespace StockSync\Inventory;

use StockSync\Inventory\Exception\InvalidQuantityException;
use StockSync\Inventory\Exception\UnknownSkuException;
use StockSync\Queue\SyncQueue;
use StockSync\Shared\TransactionRunner;

/**
 * Every stock change goes through here. The new qty and the outbox rows for
 * all active listings are written in one transaction (transactional outbox),
 * so a change is never saved without being queued, or the other way round.
 */
final class Inventory
{
    /** Anything above this is a typo or a bad import, not real stock. */
    public const MAX_QTY = 100_000;

    public function __construct(
        private readonly ProductRepository $products,
        private readonly SyncQueue $queue,
        private readonly TransactionRunner $transaction,
    ) {
    }

    /**
     * @throws InvalidQuantityException
     * @throws UnknownSkuException
     */
    public function setStock(Sku $sku, int $qty, int $now): void
    {
        if ($qty < 0 || $qty > self::MAX_QTY) {
            throw new InvalidQuantityException("Stock for $sku is out of range: $qty");
        }

        $this->transaction->run(function () use ($sku, $qty, $now): void {
            $this->products->qty($sku); // unknown SKU -> exception
            if ($this->products->setQty($sku, $qty, $now)) {
                $this->queuePush($sku, $qty, $now);
            }
        });
    }

    /**
     * For sales and returns, $change is negative for a sale. The database does
     * qty = qty + change, so two sales at the same moment can't both read 5 and
     * both write 4. Result is clamped to 0..MAX_QTY.
     *
     * @throws InvalidQuantityException
     * @throws UnknownSkuException
     */
    public function adjust(Sku $sku, int $change, int $now): int
    {
        if ($change < -self::MAX_QTY || $change > self::MAX_QTY) {
            throw new InvalidQuantityException("Stock change for $sku is out of range: $change");
        }
        if ($change === 0) {
            return $this->products->qty($sku);
        }

        return $this->transaction->run(function () use ($sku, $change, $now): int {
            $before = $this->products->qty($sku);
            $after = $this->products->addQty($sku, $change, self::MAX_QTY, $now);
            if ($after !== $before) { // a sale at 0 stays 0, nothing to push
                $this->queuePush($sku, $after, $now);
            }

            return $after;
        });
    }

    private function queuePush(Sku $sku, int $qty, int $now): void
    {
        foreach ($this->products->activeListings($sku) as $listing) {
            $this->queue->enqueue($sku, $listing, $qty, $now);
        }
    }
}
