<?php

declare(strict_types=1);

namespace StockSync\Inventory;

use StockSync\Inventory\Exception\UnknownSkuException;

interface ProductRepository
{
    /** @throws UnknownSkuException */
    public function qty(Sku $sku): int;

    /**
     * Writes the new qty only if it differs from the stored one, in one atomic step.
     *
     * @return bool true if the stored qty changed
     */
    public function setQty(Sku $sku, int $qty, int $now): bool;

    /**
     * qty = qty + change, clamped to 0..$max, atomic in the database.
     *
     * @return int the new qty
     */
    public function addQty(Sku $sku, int $change, int $max, int $now): int;

    /** @return list<Listing> */
    public function activeListings(Sku $sku): array;
}
