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
    public function __construct(
        private HttpClient $http,
        private string $shop,
        private string $token,
        private int $locationId,
        private string $apiVersion = '2024-10',
    ) {}

    public function name(): string
    {
        return 'shopify';
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        $url = "https://{$this->shop}/admin/api/{$this->apiVersion}/inventory_levels/set.json";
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
