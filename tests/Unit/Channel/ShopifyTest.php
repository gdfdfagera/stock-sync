<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Channel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StockSync\Channel\ChannelException;
use StockSync\Infrastructure\Channel\Shopify;
use StockSync\Config\ShopifyConfig;
use StockSync\Infrastructure\Http\Response;
use StockSync\Infrastructure\Http\TransportException;
use StockSync\Tests\Support\FakeHttpClient;

final class ShopifyTest extends TestCase
{
    public function testSendsInventoryLevel(): void
    {
        $http = new FakeHttpClient([new Response(200, '{"inventory_level":{}}')]);
        $this->shopify($http)->pushQuantity('808950810', 3);

        $request = $http->requests[0];
        self::assertSame('https://demo.myshopify.com/admin/api/2026-10/inventory_levels/set.json', $request['url']);
        self::assertSame(
            ['location_id' => 905684977, 'inventory_item_id' => 808950810, 'available' => 3],
            json_decode($request['body'], true),
        );
        self::assertContains('X-Shopify-Access-Token: tok', $request['headers']);
    }

    public function testRateLimitIsRetryableAndKeepsRetryAfter(): void
    {
        $e = $this->pushFails(new Response(429, '{"errors":"Exceeded 2 calls per second"}', ['Retry-After' => '2.0']));

        self::assertTrue($e->retryable);
        self::assertSame(2, $e->retryAfter);
    }

    public function testAuthErrorStopsTheChannelAndDoesNotLeakToken(): void
    {
        $e = $this->pushFails(new Response(401, '{"errors":"[API] Invalid API key or access token"}'));

        self::assertTrue($e->channelWide);
        self::assertTrue($e->retryable);
        self::assertStringNotContainsString('tok', str_replace('token', '', $e->getMessage()));
    }

    public function testTimeoutStatusIsRetryable(): void
    {
        self::assertTrue($this->pushFails(new Response(408, ''))->retryable);
    }

    public function testServerErrorIsRetryable(): void
    {
        self::assertTrue($this->pushFails(new Response(502, 'Bad Gateway'))->retryable);
    }

    public function testValidationErrorIsNotRetried(): void
    {
        self::assertFalse($this->pushFails(new Response(422, '{"errors":["tracking not enabled"]}'))->retryable);
    }

    public function testNetworkErrorIsRetryable(): void
    {
        self::assertTrue($this->pushFails(new TransportException('Operation timed out'))->retryable);
    }

    #[DataProvider('badItemIds')]
    public function testRejectsBadItemIdWithoutCallingApi(string $id): void
    {
        $http = new FakeHttpClient();
        try {
            $this->shopify($http)->pushQuantity($id, 1);
            self::fail('no exception');
        } catch (ChannelException $e) {
            self::assertFalse($e->retryable);
        }
        self::assertCount(0, $http->requests);
    }

    /** @return iterable<array{string}> */
    public static function badItemIds(): iterable
    {
        yield [''];
        yield ['0'];
        yield ['000'];
        yield ['abc'];
        yield ['12 34'];
        yield ['-5'];
    }

    private function shopify(FakeHttpClient $http): Shopify
    {
        return new Shopify($http, new ShopifyConfig('https://demo.myshopify.com/admin/api/2026-10/', 'tok', 905684977));
    }

    private function pushFails(Response|\Throwable $response): ChannelException
    {
        try {
            $this->shopify(new FakeHttpClient([$response]))->pushQuantity('1', 1);
        } catch (ChannelException $e) {
            return $e;
        }
        self::fail('expected ChannelException');
    }
}
