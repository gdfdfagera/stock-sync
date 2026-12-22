<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Channel;

use StockSync\Channel\Channel;
use StockSync\Channel\ChannelException;
use StockSync\Config\ShopifyConfig;
use StockSync\Infrastructure\Http\HttpClient;
use StockSync\Infrastructure\Http\TransportException;

/**
 * Sets "available" for one inventory item at one location.
 * externalId = Shopify inventory_item_id.
 */
final class Shopify implements Channel
{
    public const NAME = 'shopify';
    private const SET_LEVEL_PATH = '/inventory_levels/set.json';

    public function __construct(
        private readonly HttpClient $http,
        private readonly ShopifyConfig $config,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        // inventory_item_id is a positive integer, anything else is bad listing data
        if (!ctype_digit($externalId) || ltrim($externalId, '0') === '') {
            throw ChannelException::permanent('shopify: invalid inventory_item_id ' . json_encode($externalId));
        }

        $body = json_encode([
            'location_id' => $this->config->locationId,
            'inventory_item_id' => (int) $externalId,
            'available' => $qty,
        ], JSON_THROW_ON_ERROR);

        try {
            $response = $this->http->post(rtrim($this->config->apiUrl, '/') . self::SET_LEVEL_PATH, [
                'Content-Type: application/json',
                'X-Shopify-Access-Token: ' . $this->config->token,
            ], $body);
        } catch (TransportException $e) {
            throw ChannelException::temporary('shopify: ' . $e->getMessage(), $e);
        }

        if ($response->status >= 300) {
            throw ChannelException::fromStatus(
                self::NAME,
                $response->status,
                $response->body,
                $response->header('Retry-After'),
            );
        }
    }
}
