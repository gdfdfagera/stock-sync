<?php

declare(strict_types=1);

namespace StockSync\Tests\Support;

use StockSync\Infrastructure\Pdo\PdoProductRepository;
use StockSync\Infrastructure\Pdo\PdoSyncQueue;
use StockSync\Infrastructure\Pdo\PdoTransactionRunner;
use StockSync\Inventory\Inventory;

/** SQLite in memory with the same tables as sql/schema.mysql.sql and one product on two channels. */
final class TestDatabase
{
    public const SKU = 'C9300-24T';
    public const SHOPIFY_ITEM_ID = '808950810';

    public static function create(): \PDO
    {
        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec(<<<'SQL'
            CREATE TABLE products (
                sku TEXT PRIMARY KEY, title TEXT NOT NULL DEFAULT '',
                qty INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE listings (
                id INTEGER PRIMARY KEY, sku TEXT NOT NULL, channel TEXT NOT NULL,
                external_id TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, UNIQUE (sku, channel)
            );
            CREATE TABLE sync_queue (
                id INTEGER PRIMARY KEY, sku TEXT NOT NULL, channel TEXT NOT NULL, external_id TEXT NOT NULL,
                qty INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
                next_attempt_at INTEGER NOT NULL, last_error TEXT NULL,
                created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
            );
            INSERT INTO products (sku, title, qty) VALUES ('C9300-24T', 'Cisco Catalyst 9300 24-port', 5);
            INSERT INTO listings (sku, channel, external_id) VALUES
                ('C9300-24T', 'shopify', '808950810'),
                ('C9300-24T', 'ebay', 'C9300-24T');
            SQL);

        return $db;
    }

    public static function inventory(\PDO $db): Inventory
    {
        return new Inventory(new PdoProductRepository($db), new PdoSyncQueue($db), new PdoTransactionRunner($db));
    }

    /** @return list<array<string, mixed>> */
    public static function queue(\PDO $db): array
    {
        $st = $db->query('SELECT * FROM sync_queue ORDER BY id');

        return $st === false ? [] : array_values($st->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function qty(\PDO $db, string $sku = self::SKU): int
    {
        $st = $db->prepare('SELECT qty FROM products WHERE sku = ?');
        $st->execute([$sku]);

        return (int) $st->fetchColumn();
    }
}
