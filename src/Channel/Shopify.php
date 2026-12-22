<?php
declare(strict_types=1);

namespace StockSync\Channel;

use StockSync\Http\HttpClient;

/**
 * Sets "available" for one inventory item at one location.
 * externalId = Shopify inventory_item_id.
 */
final class Shopify implements Channel
{
    private const SET_LEVEL_PATH = '/inventory_levels/set.json';

    /** @param string $apiUrl e.g. https://your-store.myshopify.com/admin/api/2024-10 (from .env) */
    public function __construct(
        private HttpClient $http,
        private string $apiUrl,
        private string $token,
        private int $locationId,
    ) {}

    public function name(): string
    {
        return 'shopify';
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        // inventory_item_id is a positive integer, anything else is bad listing data
        if (!ctype_digit($externalId) || $externalId === '0') {
            throw new ChannelError('shopify: invalid inventory_item_id ' . json_encode($externalId), false);
        }

        $url = rtrim($this->apiUrl, '/') . self::SET_LEVEL_PATH;
        $body = json_encode([
            'location_id' => $this->locationId,
            'inventory_item_id' => (int) $externalId,
            'available' => $qty,
        ]);

        try {
            $res = $this->http->post($url, [
                'Content-Type: application/json',
                'X-Shopify-Access-Token: ' . $this->token,
            ], $body);
        } catch (\RuntimeException $e) {
            throw new ChannelError($e->getMessage(), true);
        }

        if ($res->status >= 300) {
            throw ChannelError::fromStatus('shopify', $res->status, $res->body, $res->header('Retry-After'));
        }
    }
}
