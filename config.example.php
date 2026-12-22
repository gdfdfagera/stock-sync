<?php
// copy to config.php, config.php is in .gitignore
return [
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;dbname=shop;charset=utf8mb4',
        'user' => 'shop',
        'pass' => '',
    ],
    'shopify' => [
        'shop' => 'your-store.myshopify.com',
        'token' => '',
        'location_id' => 0,
    ],
    'ebay' => [
        'access_token' => '',
    ],
    'lock_file' => '/tmp/stock-sync.lock',
    'log_file' => __DIR__ . '/sync.log',
];
