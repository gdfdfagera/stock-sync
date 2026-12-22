<?php
declare(strict_types=1);

use StockSync\Channel\Channel;
use StockSync\Channel\ChannelError;
use StockSync\Http\HttpClient;
use StockSync\Http\Response;

function assert_same(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(trim($msg . ' expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
    }
}

function assert_throws(callable $fn): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e;
    }
    throw new RuntimeException('expected an exception');
}

/** SQLite in memory with the same tables as sql/schema.mysql.sql */
function make_db(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("
        CREATE TABLE products (sku TEXT PRIMARY KEY, title TEXT NOT NULL DEFAULT '', qty INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE listings (id INTEGER PRIMARY KEY, sku TEXT NOT NULL, channel TEXT NOT NULL, external_id TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, UNIQUE (sku, channel));
        CREATE TABLE sync_queue (id INTEGER PRIMARY KEY, sku TEXT NOT NULL, channel TEXT NOT NULL, external_id TEXT NOT NULL, qty INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at INTEGER NOT NULL,
            last_error TEXT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL);
    ");
    $db->exec("INSERT INTO products (sku, title, qty) VALUES ('C9300-24T', 'Cisco Catalyst 9300 24-port', 5)");
    $db->exec("INSERT INTO listings (sku, channel, external_id) VALUES ('C9300-24T', 'shopify', '808950810'), ('C9300-24T', 'ebay', 'C9300-24T')");
    return $db;
}

function queue_rows(PDO $db): array
{
    return $db->query('SELECT * FROM sync_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

final class FakeHttp implements HttpClient
{
    public array $requests = [];

    /** @param Response[] $responses */
    public function __construct(public array $responses = []) {}

    public function post(string $url, array $headers, string $body): Response
    {
        $this->requests[] = compact('url', 'headers', 'body');
        $next = array_shift($this->responses) ?? new Response(200, '{}');
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next;
    }
}

final class FakeChannel implements Channel
{
    public array $pushed = [];

    /** @param array<int, ChannelError|null> $results one per call, null = success */
    public function __construct(private string $name, public array $results = [], public $onPush = null) {}

    public function name(): string
    {
        return $this->name;
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        $this->pushed[] = [$externalId, $qty];
        if ($this->onPush) {
            ($this->onPush)();
        }
        $r = array_shift($this->results);
        if ($r) {
            throw $r;
        }
    }
}
