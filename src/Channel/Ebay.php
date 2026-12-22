<?php
declare(strict_types=1);

namespace StockSync\Channel;

use StockSync\Http\HttpClient;

/**
 * eBay Inventory API, bulkUpdatePriceQuantity with a single item.
 * externalId = the eBay inventory item SKU.
 * Getting/refreshing the OAuth token is out of scope here, it is passed in.
 */
final class Ebay implements Channel
{
    private const MAX_SKU_LENGTH = 50; // eBay Inventory API limit
    private const BULK_QUANTITY_PATH = '/sell/inventory/v1/bulk_update_price_quantity';

    /** @param string $apiUrl https://api.ebay.com or https://api.sandbox.ebay.com (from .env) */
    public function __construct(
        private HttpClient $http,
        private string $apiUrl,
        private string $accessToken,
    ) {}

    public function name(): string
    {
        return 'ebay';
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        if ($externalId === '' || strlen($externalId) > self::MAX_SKU_LENGTH) {
            throw new ChannelError('ebay: invalid SKU ' . json_encode($externalId), false);
        }

        $body = json_encode(['requests' => [[
            'sku' => $externalId,
            'shipToLocationAvailability' => ['quantity' => $qty],
        ]]]);

        try {
            $res = $this->http->post(rtrim($this->apiUrl, '/') . self::BULK_QUANTITY_PATH, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->accessToken,
            ], $body);
        } catch (\RuntimeException $e) {
            throw new ChannelError($e->getMessage(), true);
        }

        if ($res->status >= 300) {
            throw ChannelError::fromStatus('ebay', $res->status, $res->body, $res->header('Retry-After'));
        }

        // eBay answers 200 even when the item itself failed, the real result is per item
        foreach ($res->json()['responses'] ?? [] as $item) {
            $code = (int) ($item['statusCode'] ?? 200);
            if ($code >= 300) {
                $msg = $item['errors'][0]['message'] ?? 'unknown error';
                throw new ChannelError("ebay item {$externalId}: HTTP {$code}: {$msg}", $code >= 500);
            }
        }
    }
}
