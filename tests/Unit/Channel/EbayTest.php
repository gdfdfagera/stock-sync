<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Channel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StockSync\Channel\ChannelException;
use StockSync\Infrastructure\Channel\Ebay;
use StockSync\Config\EbayConfig;
use StockSync\Infrastructure\Http\Response;
use StockSync\Tests\Support\FakeHttpClient;

final class EbayTest extends TestCase
{
    public function testSuccess(): void
    {
        $http = new FakeHttpClient([new Response(200, '{"responses":[{"statusCode":200,"sku":"C9300-24T"}]}')]);
        $this->ebay($http)->pushQuantity('C9300-24T', 4);

        self::assertSame(
            'https://api.sandbox.ebay.com/sell/inventory/v1/bulk_update_price_quantity',
            $http->requests[0]['url'],
        );
        $sent = json_decode($http->requests[0]['body'], true);
        self::assertSame(4, $sent['requests'][0]['shipToLocationAvailability']['quantity']);
    }

    public function testItemErrorInside200IsCaught(): void
    {
        $body = (string) json_encode(['responses' => [[
            'statusCode' => 400,
            'sku' => 'C9300-24T',
            'errors' => [['message' => 'Invalid quantity']],
        ]]]);

        $e = $this->pushFails(new Response(200, $body));
        self::assertFalse($e->retryable);
        self::assertStringContainsString('Invalid quantity', $e->getMessage());
    }

    #[DataProvider('unreadableBodies')]
    public function testUnreadable200IsNotTreatedAsSuccess(string $body): void
    {
        self::assertTrue($this->pushFails(new Response(200, $body))->retryable);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableBodies(): iterable
    {
        yield 'not json' => ['<html>gateway</html>'];
        yield 'empty object' => ['{}'];
        yield 'no status' => ['{"responses":[{"sku":"C9300-24T"}]}'];
    }

    public function testRejectsTooLongSkuWithoutCallingApi(): void
    {
        $http = new FakeHttpClient();
        $this->expectException(ChannelException::class);
        try {
            $this->ebay($http)->pushQuantity(str_repeat('A', 51), 1);
        } finally {
            self::assertCount(0, $http->requests);
        }
    }

    private function ebay(FakeHttpClient $http): Ebay
    {
        return new Ebay($http, new EbayConfig('https://api.sandbox.ebay.com', 'tok'));
    }

    private function pushFails(Response $response): ChannelException
    {
        try {
            $this->ebay(new FakeHttpClient([$response]))->pushQuantity('C9300-24T', 1);
        } catch (ChannelException $e) {
            return $e;
        }
        self::fail('expected ChannelException');
    }
}
