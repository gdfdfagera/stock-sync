<?php

declare(strict_types=1);

namespace StockSync\Inventory;

use StockSync\Inventory\Exception\InvalidSkuException;

/**
 * SKU as it comes from outside (admin form, CSV import, marketplace webhook).
 * Checked once here so the rest of the code can trust it.
 */
final readonly class Sku implements \Stringable
{
    public const MAX_LENGTH = 64; // products.sku is VARCHAR(64)

    // letters, digits and the separators vendors use: C9300-24T, WS-C2960X-48FPD-L, ASA5508-K9/FP
    private const PATTERN = '~^[A-Za-z0-9][A-Za-z0-9._/-]*$~';

    private function __construct(public string $value)
    {
    }

    public static function fromString(string $raw): self
    {
        $sku = trim($raw);

        if ($sku === '') {
            throw new InvalidSkuException('SKU is empty');
        }
        if (strlen($sku) > self::MAX_LENGTH) {
            throw new InvalidSkuException(sprintf('SKU is longer than %d chars', self::MAX_LENGTH));
        }
        if (preg_match(self::PATTERN, $sku) !== 1) {
            throw new InvalidSkuException('SKU has invalid characters: ' . json_encode($sku));
        }

        return new self($sku);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
