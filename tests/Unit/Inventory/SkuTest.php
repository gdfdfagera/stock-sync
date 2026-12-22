<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StockSync\Inventory\Exception\InvalidSkuException;
use StockSync\Inventory\Sku;

final class SkuTest extends TestCase
{
    public function testTrimsAndKeepsValue(): void
    {
        self::assertSame('ASA5508-K9/FP', Sku::fromString("  ASA5508-K9/FP \n")->value);
    }

    #[DataProvider('invalidSkus')]
    public function testRejectsInvalid(string $raw): void
    {
        $this->expectException(InvalidSkuException::class);
        Sku::fromString($raw);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSkus(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'sql' => ["C9300'; DROP TABLE products;--"];
        yield 'too long' => [str_repeat('A', Sku::MAX_LENGTH + 1)];
        yield 'starts with separator' => ['-C9300'];
        yield 'space inside' => ['C93 00'];
        yield 'cyrillic C' => ['С9300'];
    }
}
