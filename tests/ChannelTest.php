<?php
declare(strict_types=1);

use StockSync\Channel\ChannelError;
use StockSync\Channel\Ebay;
use StockSync\Channel\Shopify;
use StockSync\Http\Response;

function test_shopify_sends_inventory_level(): void
{
    $http = new FakeHttp([new Response(200, '{"inventory_level":{}}')]);
    (new Shopify($http, 'demo.myshopify.com', 'tok', 905684977))->pushQuantity('808950810', 3);

    $req = $http->requests[0];
    assert_same('https://demo.myshopify.com/admin/api/2024-10/inventory_levels/set.json', $req['url']);
    assert_same(['location_id' => 905684977, 'inventory_item_id' => 808950810, 'available' => 3], json_decode($req['body'], true));
    assert_same(true, in_array('X-Shopify-Access-Token: tok', $req['headers'], true));
}

function test_shopify_rate_limit_is_retryable_and_keeps_retry_after(): void
{
    $http = new FakeHttp([new Response(429, '{"errors":"Exceeded 2 calls per second"}', ['Retry-After' => '2.0'])]);
    $e = assert_throws(fn() => (new Shopify($http, 's', 't', 1))->pushQuantity('1', 1));

    assert_same(true, $e instanceof ChannelError && $e->retryable);
    assert_same(2, $e->retryAfter);
}

function test_shopify_validation_error_is_not_retried(): void
{
    $http = new FakeHttp([new Response(422, '{"errors":["Inventory item does not have inventory tracking enabled"]}')]);
    $e = assert_throws(fn() => (new Shopify($http, 's', 't', 1))->pushQuantity('1', 1));

    assert_same(false, $e->retryable);
}

function test_network_error_is_retryable(): void
{
    $http = new FakeHttp([new RuntimeException('Operation timed out')]);
    $e = assert_throws(fn() => (new Shopify($http, 's', 't', 1))->pushQuantity('1', 1));

    assert_same(true, $e->retryable);
}

function test_ebay_item_error_inside_200_is_caught(): void
{
    $body = json_encode(['responses' => [[
        'statusCode' => 400,
        'sku' => 'C9300-24T',
        'errors' => [['message' => 'Invalid quantity']],
    ]]]);
    $http = new FakeHttp([new Response(200, $body)]);
    $e = assert_throws(fn() => (new Ebay($http, 'tok'))->pushQuantity('C9300-24T', -1));

    assert_same(false, $e->retryable);
    assert_same(true, str_contains($e->getMessage(), 'Invalid quantity'));
}

function test_ebay_success(): void
{
    $http = new FakeHttp([new Response(200, '{"responses":[{"statusCode":200,"sku":"C9300-24T"}]}')]);
    (new Ebay($http, 'tok'))->pushQuantity('C9300-24T', 4);

    $sent = json_decode($http->requests[0]['body'], true);
    assert_same(4, $sent['requests'][0]['shipToLocationAvailability']['quantity']);
}
