<?php

declare(strict_types=1);

namespace StockSync\Inventory;

use StockSync\Inventory\Exception\InvalidQuantityException;
use StockSync\Inventory\Exception\UnknownSkuException;
use StockSync\Queue\SyncQueue;

final class Inventory
{
    /** Anything above this is a typo or a bad import, not real stock. */
    public const MAX_QTY = 100_000;

    public function __construct(
        private readonly \PDO $db,
        private readonly SyncQueue $queue,
    ) {
    }

    public function setStock(Sku $sku, int $qty, int $now): void
    {
        if ($qty < 0 || $qty > self::MAX_QTY) {
            throw new InvalidQuantityException("Stock for $sku is out of range: $qty");
        }

        $this->transactional(function () use ($sku, $qty, $now): void {
            $this->currentQty($sku);

            // "did it change" and the write in one statement, no read-then-write gap
            $st = $this->db->prepare('UPDATE products SET qty = ?, updated_at = ? WHERE sku = ? AND qty <> ?');
            $st->execute([$qty, $now, $sku->value, $qty]);

            if ($st->rowCount() === 1) {
                $this->enqueueListings($sku, $qty, $now);
            }
        });
    }

    /**
     * For sales and returns, $change is negative for a sale. Done as
     * qty = qty + change in SQL, so two sales at the same moment can't both
     * read 5 and both write 4. Result is clamped to 0..MAX_QTY.
     */
    public function adjust(Sku $sku, int $change, int $now): int
    {
        if ($change === 0) {
            return $this->currentQty($sku);
        }
        if ($change < -self::MAX_QTY || $change > self::MAX_QTY) {
            throw new InvalidQuantityException("Stock change for $sku is out of range: $change");
        }

        return $this->transactional(function () use ($sku, $change, $now): int {
            $before = $this->currentQty($sku);

            $this->db->prepare(
                'UPDATE products
                 SET qty = CASE WHEN qty + ? < 0 THEN 0 WHEN qty + ? > ? THEN ? ELSE qty + ? END,
                     updated_at = ?
                 WHERE sku = ?'
            )->execute([$change, $change, self::MAX_QTY, self::MAX_QTY, $change, $now, $sku->value]);

            $qty = $this->currentQty($sku);
            if ($qty !== $before) { // a sale at 0 stays 0, nothing to push
                $this->enqueueListings($sku, $qty, $now);
            }

            return $qty;
        });
    }

    private function currentQty(Sku $sku): int
    {
        $st = $this->db->prepare('SELECT qty FROM products WHERE sku = ?');
        $st->execute([$sku->value]);
        $qty = $st->fetchColumn();
        if ($qty === false) {
            throw UnknownSkuException::forSku($sku->value);
        }

        return (int) $qty;
    }

    private function enqueueListings(Sku $sku, int $qty, int $now): void
    {
        $st = $this->db->prepare(
            'SELECT channel, external_id FROM listings WHERE sku = ? AND active = 1 ORDER BY id'
        );
        $st->execute([$sku->value]);

        /** @var array{channel: string, external_id: string|int} $listing */
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $listing) {
            $this->queue->enqueue($sku->value, $listing['channel'], (string) $listing['external_id'], $qty, $now);
        }
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function transactional(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
