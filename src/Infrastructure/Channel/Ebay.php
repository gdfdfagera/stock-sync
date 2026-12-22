<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Channel;

use StockSync\Channel\Channel;
use StockSync\Channel\ChannelException;
use StockSync\Config\EbayConfig;
use StockSync\Infrastructure\Http\HttpClient;
use StockSync\Infrastructure\Http\TransportException;

/**
 * eBay Inventory API, bulkUpdatePriceQuantity with a single item.
 * externalId = the eBay inventory item SKU.
 * Getting/refreshing the OAuth token is out of scope here, it comes from config.
 */
final class Ebay implements Channel
{
    public const NAME = 'ebay';
    private const MAX_SKU_LENGTH = 50; // eBay Inventory API limit
    private const BULK_QUANTITY_PATH = '/sell/inventory/v1/bulk_update_price_quantity';

    public function __construct(
        private readonly HttpClient $http,
        private readonly EbayConfig $config,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        if ($externalId === '' || strlen($externalId) > self::MAX_SKU_LENGTH) {
            throw ChannelException::permanent('ebay: invalid SKU ' . json_encode($externalId));
        }

        $body = json_encode(['requests' => [[
            'sku' => $externalId,
            'shipToLocationAvailability' => ['quantity' => $qty],
        ]]], JSON_THROW_ON_ERROR);

        try {
            $response = $this->http->post(rtrim($this->config->apiUrl, '/') . self::BULK_QUANTITY_PATH, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->config->accessToken,
            ], $body);
        } catch (TransportException $e) {
            throw ChannelException::temporary('ebay: ' . $e->getMessage(), $e);
        }

        if ($response->status >= 300) {
            throw ChannelException::fromStatus(
                self::NAME,
                $response->status,
                $response->body,
                $response->header('Retry-After'),
            );
        }

        $this->checkItemResult($response->body, $externalId);
    }

    /**
     * eBay answers 200 even when the item itself failed, the real result is per item.
     * A body we can't read is not treated as success.
     */
    private function checkItemResult(string $body, string $externalId): void
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ChannelException::temporary("ebay item $externalId: unreadable response", $e);
        }

        $item = is_array($data) ? ($data['responses'][0] ?? null) : null;
        if (!is_array($item) || !isset($item['statusCode'])) {
            throw ChannelException::temporary("ebay item $externalId: no item result in response");
        }

        $code = (int) $item['statusCode'];
        if ($code >= 300) {
            $message = $item['errors'][0]['message'] ?? 'unknown error';
            throw new ChannelException("ebay item $externalId: HTTP $code: $message", $code >= 500);
        }
    }
}
