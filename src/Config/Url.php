<?php

declare(strict_types=1);

namespace StockSync\Config;

final class Url
{
    public static function assertHttps(string $url, string $name): void
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new ConfigException("$name must be a valid https URL, got " . json_encode($url));
        }
    }
}
