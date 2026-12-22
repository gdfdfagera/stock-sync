<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Pdo;

use StockSync\Inventory\Exception\UnknownSkuException;
use StockSync\Inventory\Listing;
use StockSync\Inventory\ProductRepository;
use StockSync\Inventory\Sku;

final class PdoProductRepository implements ProductRepository
{
    public function __construct(private readonly \PDO $db)
    {
    }

    public function qty(Sku $sku): int
    {
        $st = $this->db->prepare('SELECT qty FROM products WHERE sku = ?');
        $st->execute([$sku->value]);
        $qty = $st->fetchColumn();
        if ($qty === false) {
            throw UnknownSkuException::forSku($sku->value);
        }

        return (int) $qty;
    }

    public function setQty(Sku $sku, int $qty, int $now): bool
    {
        $st = $this->db->prepare('UPDATE products SET qty = ?, updated_at = ? WHERE sku = ? AND qty <> ?');
        $st->execute([$qty, $now, $sku->value, $qty]);

        return $st->rowCount() === 1;
    }

    public function addQty(Sku $sku, int $change, int $max, int $now): int
    {
        $this->db->prepare(
            'UPDATE products
             SET qty = CASE WHEN qty + ? < 0 THEN 0 WHEN qty + ? > ? THEN ? ELSE qty + ? END,
                 updated_at = ?
             WHERE sku = ?'
        )->execute([$change, $change, $max, $max, $change, $now, $sku->value]);

        return $this->qty($sku);
    }

    public function activeListings(Sku $sku): array
    {
        $st = $this->db->prepare(
            'SELECT channel, external_id FROM listings WHERE sku = ? AND active = 1 ORDER BY id'
        );
        $st->execute([$sku->value]);

        $listings = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $listings[] = new Listing((string) $row['channel'], (string) $row['external_id']);
        }

        return $listings;
    }
}
