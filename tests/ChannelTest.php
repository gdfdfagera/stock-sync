<?php
declare(strict_types=1);

use StockSync\Tests\Support\Assert;
use StockSync\Tests\Support\FakeHttpClient;
use StockSync\Channel\ChannelError;
use StockSync\Channel\Ebay;
use StockSync\Channel\Shopify;
use StockSync\Http\Response;

function test_shopify_sends_inventory_level(): void
{
    $http = new FakeHttpClient([new Response(200, '{"inventory_level":{}}')]);
    (new Shopify($http, 'https://demo.myshopify.com/admin/api/2024-10/', 'tok', 905684977))->pushQuantity('808950810', 3);

    $req = $http->requests[0];
    Assert::same('https://demo.myshopify.com/admin/api/2024-10/inventory_levels/set.json', $req['url']);
    Assert::same(['location_id' => 905684977, 'inventory_item_id' => 808950810, 'available' => 3], json_decode($req['body'], true));
    Assert::same(true, in_array('X-Shopify-Access-Token: tok', $req['headers'], true));
}

function test_shopify_rate_limit_is_retryable_and_keeps_retry_after(): void
{
    $http = new FakeHttpClient([new Response(429, '{"errors":"Exceeded 2 calls per second"}', ['Retry-After' => '2.0'])]);
    $e = Assert::throws(ChannelError::class, fn() => (new Shopify($http, 'https://s.myshopify.com/admin/api/2024-10', 't', 1))->pushQuantity('1', 1));

    Assert::same(true, $e instanceof ChannelError && $e->retryable);
    Assert::same(2, $e->retryAfter);
}

function test_shopify_validation_error_is_not_retried(): void
{
    $http = new FakeHttpClient([new Response(422, '{"errors":["Inventory item does not have inventory tracking enabled"]}')]);
    $e = Assert::throws(ChannelError::class, fn() => (new Shopify($http, 'https://s.myshopify.com/admin/api/2024-10', 't', 1))->pushQuantity('1', 1));

    Assert::same(false, $e->retryable);
}

function test_network_error_is_retryable(): void
{
    $http = new FakeHttpClient([new RuntimeException('Operation timed out')]);
    $e = Assert::throws(ChannelError::class, fn() => (new Shopify($http, 'https://s.myshopify.com/admin/api/2024-10', 't', 1))->pushQuantity('1', 1));

    Assert::same(true, $e->retryable);
}

function test_ebay_item_error_inside_200_is_caught(): void
{
    $body = json_encode(['responses' => [[
        'statusCode' => 400,
        'sku' => 'C9300-24T',
        'errors' => [['message' => 'Invalid quantity']],
    ]]]);
    $http = new FakeHttpClient([new Response(200, $body)]);
    $e = Assert::throws(ChannelError::class, fn() => (new Ebay($http, 'https://api.sandbox.ebay.com', 'tok'))->pushQuantity('C9300-24T', -1));

    Assert::same(false, $e->retryable);
    Assert::same(true, str_contains($e->getMessage(), 'Invalid quantity'));
}

function test_ebay_success(): void
{
    $http = new FakeHttpClient([new Response(200, '{"responses":[{"statusCode":200,"sku":"C9300-24T"}]}')]);
    (new Ebay($http, 'https://api.sandbox.ebay.com', 'tok'))->pushQuantity('C9300-24T', 4);

    Assert::same('https://api.sandbox.ebay.com/sell/inventory/v1/bulk_update_price_quantity', $http->requests[0]['url']);
    $sent = json_decode($http->requests[0]['body'], true);
    Assert::same(4, $sent['requests'][0]['shipToLocationAvailability']['quantity']);
}

function test_shopify_rejects_bad_item_id_without_calling_api(): void
{
    $http = new FakeHttpClient();
    foreach (['', '0', 'abc', '12 34', '-5'] as $bad) {
        $e = Assert::throws(ChannelError::class, fn() => (new Shopify($http, 'https://s.myshopify.com/admin/api/2024-10', 't', 1))->pushQuantity($bad, 1));
        Assert::same(false, $e->retryable);
    }
    Assert::same(0, count($http->requests));
}

function test_ebay_rejects_too_long_sku(): void
{
    $http = new FakeHttpClient();
    Assert::throws(ChannelError::class, fn() => (new Ebay($http, 'https://api.sandbox.ebay.com', 'tok'))->pushQuantity(str_repeat('A', 51), 1));
    Assert::same(0, count($http->requests));
}
