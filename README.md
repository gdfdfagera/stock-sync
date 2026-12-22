# stock-sync

Keeps stock quantities in Shopify and eBay in line with our own MySQL database.

PHP 8.2+, PDO, curl. No framework: the only runtime dependency is `psr/log`, so it can be dropped into an existing PHP codebase and run from cron, or run as is with Docker.

## How it works

1. Stock changes go through `Inventory::setStock()` / `Inventory::adjust()`. If the number actually changed, a row is written to `sync_queue` for every active listing of that SKU, in the same transaction. `adjust()` does `qty = qty + change` in SQL, so two sales at the same moment don't overwrite each other.
2. There is one pending row per SKU and channel (enforced in code and by a unique key). If three units sell before the next run, the channel gets one call with the final number, not three.
3. `bin/sync.php` runs from cron, takes a file lock and pushes due rows to the channel APIs.
4. 429 and 5xx are retried with backoff (1, 2, 4, 8 min... up to 1 h), or after `Retry-After` when the API sends it. Other 4xx are marked `failed` right away with the error saved, because retrying a bad request doesn't help.
5. If stock changes while a push is in flight, the row is not marked done (`markDone` checks the qty) and the new number goes out on the next run.
6. Any unexpected exception on one row marks that row `failed` and the run goes on, so one bad row can't block the queue.

eBay's bulk endpoint returns 200 even when an item fails, so the per-item `statusCode` is checked. A 200 we can't read is retried, not taken as success.

401/403 (expired or revoked token) and 429 (rate limit) are channel problems, not row problems: the worker stops calling that channel for the rest of the run and puts the row back without counting an attempt. Otherwise an expired eBay token (they live about 2 hours) would mark the whole eBay queue as failed.

## Architecture

Ports and adapters. The core knows only interfaces; everything that talks to MySQL, HTTP or files lives in `Infrastructure/` and is wired in one place (`Infrastructure/Container`).

```
src/
  Inventory/        core: Inventory service, Sku and Listing value objects,
                    ProductRepository port, domain exceptions
  Queue/            core: SyncQueue port, SyncJob, JobStatus enum
  Sync/             core: SyncWorker (one pass over due jobs), RunStats
  Channel/          core: Channel port, ChannelException
  Shared/           core: TransactionRunner port
  Config/           typed Config built from env and validated at startup
  Infrastructure/
    Pdo/            PdoProductRepository, PdoSyncQueue, PdoTransactionRunner
    Channel/        Shopify and Ebay adapters
    Http/           HttpClient port + curl implementation
    Log/            PSR-3 file logger
    Container.php   composition root
bin/sync.php        one sync pass (cron / docker)
bin/stock.php       change stock by hand: set|adjust <SKU> <number>
```

Patterns used and why:

- **Transactional outbox**: `Inventory` writes the new qty and the `sync_queue` rows in one transaction, so a change is never saved without being queued.
- **Ports and adapters**: `Channel`, `ProductRepository`, `SyncQueue`, `TransactionRunner`, `HttpClient` are interfaces; tests swap in SQLite and fakes, a new marketplace is one more `Channel`.
- **Value objects**: `Sku` (validated once), `Listing`, `SyncJob`.
- **Constructor injection** everywhere, objects are built only in `Container`.

`tests/Unit/ArchitectureTest.php` fails if core code starts using PDO, curl, config or anything from `Infrastructure`.

## Validation

- SKU goes through `Sku::fromString()`: trimmed, 1 to 64 chars, latin letters, digits and `. _ / -`, can't start with a separator.
- Stock is 0 to 100 000, a sale can't take it below 0.
- Shopify `inventory_item_id` must be a positive integer, eBay SKU at most 50 chars. Bad listing data fails the row without calling the API.
- Config: API URLs must be https, Shopify location id must be set. A half-filled channel is a startup error, not a silently disabled channel.

All queries use prepared statements, the checks above are about bad data, not SQL injection.

## Security

There is no incoming API: the worker only makes outgoing calls, so there are no client keys, cookies or sessions to protect. What needs protecting is our own secrets and data.

- Tokens and DB password come only from the environment / `.env`. `.env` is in `.gitignore` and `.dockerignore`, so it never ends up in git or in the image.
- Tokens go only in request headers, never in URLs, so they don't show up in logs, `last_error` or curl errors.
- API URLs must be https, checked at startup. curl verifies TLS certificates (default, not turned off anywhere).
- Least privilege: the Shopify custom app needs only `read_inventory` and `write_inventory`, eBay only the `sell.inventory` scope. The DB user needs SELECT/UPDATE on 3 tables, see `sql/grants.example.sql`.
- The container runs as a non-root user; in docker compose MySQL is published on 127.0.0.1 only.
- Every query is a prepared statement with native prepares (`EMULATE_PREPARES` off), and incoming SKUs/quantities are validated (below).

If this gets an incoming endpoint later (for example Shopify `orders/create` webhooks to lower stock on a sale), it needs HMAC signature checks (`X-Shopify-Hmac-Sha256`), dropping repeated webhook ids and HTTPS only.

## Run with Docker

```
cp .env.example .env   # fill in tokens
docker compose up --build
```

MySQL starts with the schema from `sql/`, the `sync` container runs a pass every minute as a non-root user and logs to stdout.

Change stock by hand and push it:

```
docker compose run --rm sync php bin/stock.php adjust C9300-24T -1
```

## Run without Docker

```
composer install --no-dev
mysql shop < sql/schema.mysql.sql
cp .env.example .env   # fill in DB and tokens
php bin/sync.php
```

Cron:

```
* * * * * php /path/to/stock-sync/bin/sync.php
```

## Checks

```
composer install
composer check   # PSR-12 (phpcs), PHPStan level 8, PHPUnit
```

Same checks run in GitHub Actions on PHP 8.2, 8.3 and 8.4. Unit tests use SQLite in memory and fake HTTP/channel clients, so they need no network and no MySQL.

`e2e/run.sh` checks the whole thing in Docker: MySQL, the worker image and fake Shopify/eBay APIs behind real TLS (a throwaway test CA). It goes through sales, a 429 with Retry-After, an expired eBay token, an item error inside HTTP 200, bad CLI input, bad config, the unique key in MySQL and the long-running container, then removes everything. It runs in CI too.

`tests/Integration` runs against a real MySQL 8.4 with `sql/schema.mysql.sql` loaded (a separate CI job): the full flow with native prepares and the unique key for pending rows. Locally they are skipped unless `MYSQL_TEST_DSN`, `MYSQL_TEST_USER` and `MYSQL_TEST_PASS` are set.

## Not done yet

- Shopify: this uses the REST `inventory_levels/set` endpoint, which still works for custom apps but is legacy. The next step is GraphQL `inventorySetQuantities` behind the same `Channel` interface.
- eBay OAuth token refresh (token comes from `.env`)
- Several workers in parallel. The lock assumes one cron job; with more workers I'd claim rows with `SELECT ... FOR UPDATE SKIP LOCKED`.
- Alerting on `failed` rows. For now they are in the table and in the log.

## Notes

Written with Claude Code as a pair programmer. I set the design, reviewed every change and wrote the test cases around the parts that usually break in this kind of sync: rate limits, partial failures and a sale happening in the middle of a push.
