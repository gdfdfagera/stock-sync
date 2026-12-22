<?php

declare(strict_types=1);

namespace StockSync\Config;

final readonly class EbayConfig
{
    public function __construct(
        public string $apiUrl,
        public string $accessToken,
    ) {
        Url::assertHttps($apiUrl, 'EBAY_API_URL');
        if ($accessToken === '') {
            throw new ConfigException('EBAY_ACCESS_TOKEN is empty');
        }
    }
}
