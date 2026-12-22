<?php
declare(strict_types=1);

namespace StockSync;

final class Inventory
{
    public function __construct(private \PDO $db, private SyncQueue $queue) {}

    public function setStock(string $sku, int $qty, int $now): void
    {
        if ($qty < 0) {
            throw new \InvalidArgumentException("Negative stock for $sku: $qty");
        }

        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT qty FROM products WHERE sku = ?');
            $st->execute([$sku]);
            $current = $st->fetchColumn();
            if ($current === false) {
                throw new \RuntimeException("Unknown SKU $sku");
            }

            if ((int) $current !== $qty) {
                $this->db->prepare('UPDATE products SET qty = ?, updated_at = ? WHERE sku = ?')
                    ->execute([$qty, $now, $sku]);
                $this->enqueueListings($sku, $qty, $now);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** For sales/returns: qty_change is negative for a sale. */
    public function adjust(string $sku, int $change, int $now): int
    {
        $st = $this->db->prepare('SELECT qty FROM products WHERE sku = ?');
        $st->execute([$sku]);
        $current = $st->fetchColumn();
        if ($current === false) {
            throw new \RuntimeException("Unknown SKU $sku");
        }
        $new = max(0, (int) $current + $change);
        $this->setStock($sku, $new, $now);
        return $new;
    }

    private function enqueueListings(string $sku, int $qty, int $now): void
    {
        $st = $this->db->prepare('SELECT channel, external_id FROM listings WHERE sku = ? AND active = 1 ORDER BY id');
        $st->execute([$sku]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $l) {
            $this->queue->enqueue($sku, $l['channel'], (string) $l['external_id'], $qty, $now);
        }
    }
}
