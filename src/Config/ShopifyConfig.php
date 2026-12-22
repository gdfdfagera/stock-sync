<?php

declare(strict_types=1);

namespace StockSync\Config;

final readonly class ShopifyConfig
{
    public function __construct(
        public string $apiUrl,
        public string $token,
        public int $locationId,
    ) {
        Url::assertHttps($apiUrl, 'SHOPIFY_API_URL');
        if ($token === '') {
            throw new ConfigException('SHOPIFY_TOKEN is empty');
        }
        if ($locationId <= 0) {
            throw new ConfigException('SHOPIFY_LOCATION_ID must be a positive number');
        }
    }
}
