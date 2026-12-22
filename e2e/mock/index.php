<?php

declare(strict_types=1);

// Fake Shopify + eBay inventory endpoints for the e2e run.
// Checks auth and payload like the real APIs do, logs every call to /data/requests.jsonl.
// /data/scenario.json can queue special answers per channel, e.g. {"shopify":["429:2"],"ebay":["401"]}.

const SHOPIFY_TOKEN = 'e2e-shopify-token';
const EBAY_TOKEN = 'e2e-ebay-token';

$host = strtolower(explode(':', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '')[0]);
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = array_change_key_case(getallheaders());
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);

$channel = match (true) {
    str_starts_with($host, 'mock-shopify') => 'shopify',
    str_starts_with($host, 'mock-ebay') => 'ebay',
    default => 'unknown',
};

function next_special(string $channel): ?string
{
    $file = '/data/scenario.json';
    $scenario = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $queue = $scenario[$channel] ?? [];
    $special = array_shift($queue);
    $scenario[$channel] = $queue;
    file_put_contents($file, json_encode($scenario));

    return $special;
}

function reply(string $channel, int $status, array $data, array $extraHeaders = []): never
{
    global $path, $body;
    file_put_contents('/data/requests.jsonl', json_encode([
        'channel' => $channel,
        'path' => $path,
        'status' => $status,
        'body' => $body,
    ]) . "\n", FILE_APPEND);
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($extraHeaders as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply($channel, 405, ['errors' => 'POST only']);
}

$special = $channel === 'unknown' ? null : next_special($channel);
if ($special !== null && str_starts_with($special, '429')) {
    reply($channel, 429, ['errors' => 'Exceeded 2 calls per second'], ['Retry-After' => explode(':', $special)[1] ?? '1']);
}
if ($special === '401') {
    reply($channel, 401, ['errors' => 'Invalid access token']);
}
if ($special === '500') {
    reply($channel, 500, ['errors' => 'Internal error']);
}

if ($channel === 'shopify' && $path === '/admin/api/2026-10/inventory_levels/set.json') {
    if (($headers['x-shopify-access-token'] ?? '') !== SHOPIFY_TOKEN) {
        reply($channel, 401, ['errors' => '[API] Invalid API key or access token']);
    }
    if (!is_int($body['location_id'] ?? null) || !is_int($body['inventory_item_id'] ?? null) || !is_int($body['available'] ?? null)) {
        reply($channel, 422, ['errors' => 'location_id, inventory_item_id and available must be integers']);
    }
    reply($channel, 200, ['inventory_level' => [
        'inventory_item_id' => $body['inventory_item_id'],
        'location_id' => $body['location_id'],
        'available' => $body['available'],
    ]]);
}

if ($channel === 'ebay' && $path === '/sell/inventory/v1/bulk_update_price_quantity') {
    if (($headers['authorization'] ?? '') !== 'Bearer ' . EBAY_TOKEN) {
        reply($channel, 401, ['errors' => [['message' => 'Invalid access token']]]);
    }
    $item = $body['requests'][0] ?? [];
    $sku = $item['sku'] ?? null;
    $qty = $item['shipToLocationAvailability']['quantity'] ?? null;
    if ($special === 'item400' || !is_string($sku) || !is_int($qty)) {
        reply($channel, 200, ['responses' => [[
            'statusCode' => 400,
            'sku' => $sku,
            'errors' => [['message' => 'Invalid quantity for this listing']],
        ]]]);
    }
    reply($channel, 200, ['responses' => [['statusCode' => 200, 'sku' => $sku]]]);
}

reply($channel, 404, ['errors' => 'Not Found']);
