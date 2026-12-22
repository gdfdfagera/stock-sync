<?php

declare(strict_types=1);

namespace StockSync\Config;

/**
 * All settings in one typed object, checked once at startup.
 * A channel is null when it is switched off (none of its variables set).
 */
final readonly class Config
{
    public function __construct(
        public string $dbDsn,
        public string $dbUser,
        public string $dbPass,
        public ?ShopifyConfig $shopify,
        public ?EbayConfig $ebay,
        public string $lockFile,
        public string $logFile,
    ) {
        if ($shopify === null && $ebay === null) {
            throw new ConfigException('No channels configured, set the Shopify or eBay variables in .env');
        }
    }

    public static function fromEnv(): self
    {
        $port = Env::get('DB_PORT', '3306');
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new ConfigException('DB_PORT must be a port number, got ' . json_encode($port));
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            self::required('DB_HOST'),
            (int) $port,
            self::required('DB_NAME'),
        );

        return new self(
            dbDsn: $dsn,
            dbUser: self::required('DB_USER'),
            dbPass: Env::get('DB_PASS'),
            shopify: self::anySet('SHOPIFY_API_URL', 'SHOPIFY_TOKEN', 'SHOPIFY_LOCATION_ID')
                ? new ShopifyConfig(
                    Env::get('SHOPIFY_API_URL'),
                    Env::get('SHOPIFY_TOKEN'),
                    (int) Env::get('SHOPIFY_LOCATION_ID'),
                )
                : null,
            ebay: self::anySet('EBAY_API_URL', 'EBAY_ACCESS_TOKEN')
                ? new EbayConfig(Env::get('EBAY_API_URL'), Env::get('EBAY_ACCESS_TOKEN'))
                : null,
            lockFile: Env::get('LOCK_FILE', sys_get_temp_dir() . '/stock-sync.lock'),
            logFile: Env::get('LOG_FILE', 'php://stdout'),
        );
    }

    private static function required(string $key): string
    {
        $value = Env::get($key);
        if ($value === '') {
            throw new ConfigException("$key is not set");
        }

        return $value;
    }

    private static function anySet(string ...$keys): bool
    {
        foreach ($keys as $key) {
            if (Env::get($key) !== '') {
                return true;
            }
        }

        return false;
    }
}
