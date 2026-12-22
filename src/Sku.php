<?php
declare(strict_types=1);

namespace StockSync;

/**
 * SKU as it comes from outside (admin form, CSV import, marketplace webhook).
 * Checked once here so the rest of the code can trust it.
 */
final class Sku
{
    public const MAX_LENGTH = 64; // products.sku is VARCHAR(64)

    private function __construct(public readonly string $value) {}

    public static function fromString(string $raw): self
    {
        $sku = trim($raw);

        if ($sku === '') {
            throw new \InvalidArgumentException('SKU is empty');
        }
        if (strlen($sku) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf('SKU is longer than %d chars', self::MAX_LENGTH));
        }
        // letters, digits and the separators vendors actually use: C9300-24T, WS-C2960X-48FPD-L, ASA5508-K9/FP
        if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', $sku)) {
            throw new \InvalidArgumentException('SKU has invalid characters: ' . json_encode($sku));
        }

        return new self($sku);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
