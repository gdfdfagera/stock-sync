<?php

declare(strict_types=1);

namespace StockSync\Inventory;

/** A product listed on one channel under that channel's own id. */
final readonly class Listing
{
    public function __construct(
        public string $channel,
        public string $externalId,
    ) {
    }
}
