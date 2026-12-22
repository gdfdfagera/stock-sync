<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StockSync\Config\Config;
use StockSync\Config\ConfigException;
use StockSync\Config\EbayConfig;
use StockSync\Config\ShopifyConfig;

final class ConfigTest extends TestCase
{
    private const VARS = [
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS',
        'SHOPIFY_API_URL', 'SHOPIFY_TOKEN', 'SHOPIFY_LOCATION_ID', 'EBAY_API_URL', 'EBAY_ACCESS_TOKEN',
    ];

    protected function setUp(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
        }
        putenv('DB_HOST=db');
        putenv('DB_NAME=shop');
        putenv('DB_USER=shop');
    }

    protected function tearDown(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
        }
    }

    public function testOnlyEbayConfigured(): void
    {
        putenv('EBAY_API_URL=https://api.sandbox.ebay.com');
        putenv('EBAY_ACCESS_TOKEN=tok');

        $config = Config::fromEnv();

        self::assertNull($config->shopify);
        self::assertNotNull($config->ebay);
        self::assertSame('mysql:host=db;port=3306;dbname=shop;charset=utf8mb4', $config->dbDsn);
    }

    public function testNoChannelsIsAnError(): void
    {
        $this->expectException(ConfigException::class);
        Config::fromEnv();
    }

    public function testHalfConfiguredShopifyIsAnErrorNotSilentlyOff(): void
    {
        putenv('SHOPIFY_TOKEN=tok');

        $this->expectException(ConfigException::class);
        Config::fromEnv();
    }

    public function testBadDbPortIsAnError(): void
    {
        putenv('DB_PORT=mysql');
        putenv('EBAY_API_URL=https://api.ebay.com');
        putenv('EBAY_ACCESS_TOKEN=tok');

        $this->expectException(ConfigException::class);
        Config::fromEnv();
    }

    public function testMissingDbVarIsAnError(): void
    {
        putenv('DB_NAME');
        putenv('EBAY_API_URL=https://api.ebay.com');
        putenv('EBAY_ACCESS_TOKEN=tok');

        $this->expectException(ConfigException::class);
        Config::fromEnv();
    }

    #[DataProvider('badShopify')]
    public function testShopifyValidation(string $url, string $token, int $location): void
    {
        $this->expectException(ConfigException::class);
        new ShopifyConfig($url, $token, $location);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function badShopify(): iterable
    {
        yield 'http' => ['http://s.myshopify.com/admin/api/2026-10', 't', 1];
        yield 'not a url' => ['s.myshopify.com', 't', 1];
        yield 'no token' => ['https://s.myshopify.com/admin/api/2026-10', '', 1];
        yield 'no location' => ['https://s.myshopify.com/admin/api/2026-10', 't', 0];
    }

    public function testEbayNeedsToken(): void
    {
        $this->expectException(ConfigException::class);
        new EbayConfig('https://api.ebay.com', '');
    }
}
