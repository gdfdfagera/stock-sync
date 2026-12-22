<?php
declare(strict_types=1);

require_once __DIR__ . '/src/env.php';
load_env(__DIR__ . '/.env');

return [
    'db' => [
        'dsn' => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306'), env('DB_NAME', 'shop')),
        'user' => env('DB_USER', 'shop'),
        'pass' => env('DB_PASS'),
    ],
    'shopify' => [
        'api_url' => env('SHOPIFY_API_URL'),
        'token' => env('SHOPIFY_TOKEN'),
        'location_id' => (int) env('SHOPIFY_LOCATION_ID', '0'),
    ],
    'ebay' => [
        'api_url' => env('EBAY_API_URL'),
        'access_token' => env('EBAY_ACCESS_TOKEN'),
    ],
    'lock_file' => env('LOCK_FILE', sys_get_temp_dir() . '/stock-sync.lock'),
    'log_file' => env('LOG_FILE', __DIR__ . '/sync.log'),
];
