<?php
declare(strict_types=1);

namespace StockSync;

final class Inventory
{
    /** Anything above this is a typo or a bad import, not real stock. */
    public const MAX_QTY = 100000;

    public function __construct(private \PDO $db, private SyncQueue $queue) {}

    public function setStock(string $sku, int $qty, int $now): void
    {
        $sku = Sku::fromString($sku)->value;
        if ($qty < 0 || $qty > self::MAX_QTY) {
            throw new \InvalidArgumentException("Stock for $sku is out of range: $qty");
        }

        $this->inTransaction(function () use ($sku, $qty, $now): void {
            $this->assertExists($sku);

            // the WHERE qty <> ? part makes "did it change" and the write one atomic step
            $st = $this->db->prepare('UPDATE products SET qty = ?, updated_at = ? WHERE sku = ? AND qty <> ?');
            $st->execute([$qty, $now, $sku, $qty]);

            if ($st->rowCount() === 1) {
                $this->enqueueListings($sku, $qty, $now);
            }
        });
    }

    /**
     * For sales and returns, $change is negative for a sale.
     * Done as qty = qty + change in SQL, so two sales at the same moment
     * can't both read 5 and both write 4.
     */
    public function adjust(string $sku, int $change, int $now): int
    {
        $sku = Sku::fromString($sku)->value;
        if ($change === 0) {
            return $this->currentQty($sku);
        }
        if (abs($change) > self::MAX_QTY) {
            throw new \InvalidArgumentException("Stock change for $sku is out of range: $change");
        }

        return $this->inTransaction(function () use ($sku, $change, $now): int {
            $this->assertExists($sku);

            $this->db->prepare(
                'UPDATE products
                 SET qty = CASE WHEN qty + ? < 0 THEN 0 WHEN qty + ? > ? THEN ? ELSE qty + ? END,
                     updated_at = ?
                 WHERE sku = ?'
            )->execute([$change, $change, self::MAX_QTY, self::MAX_QTY, $change, $now, $sku]);

            $qty = $this->currentQty($sku);
            $this->enqueueListings($sku, $qty, $now);
            return $qty;
        });
    }

    private function currentQty(string $sku): int
    {
        $st = $this->db->prepare('SELECT qty FROM products WHERE sku = ?');
        $st->execute([$sku]);
        $qty = $st->fetchColumn();
        if ($qty === false) {
            throw new \RuntimeException("Unknown SKU $sku");
        }
        return (int) $qty;
    }

    private function assertExists(string $sku): void
    {
        $this->currentQty($sku);
    }

    private function enqueueListings(string $sku, int $qty, int $now): void
    {
        $st = $this->db->prepare('SELECT channel, external_id FROM listings WHERE sku = ? AND active = 1 ORDER BY id');
        $st->execute([$sku]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $l) {
            $this->queue->enqueue($sku, $l['channel'], (string) $l['external_id'], $qty, $now);
        }
    }

    private function inTransaction(callable $fn): mixed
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
