<?php

declare(strict_types=1);

namespace StockSync\Inventory\Exception;

final class UnknownSkuException extends \RuntimeException
{
    public static function forSku(string $sku): self
    {
        return new self("Unknown SKU $sku");
    }
}
