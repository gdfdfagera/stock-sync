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

## Structure

```
src/
  Config/     Env loader, typed Config built and validated once at startup
  Inventory/  Sku value object, Inventory (stock changes), domain exceptions
  Queue/      SyncQueue (DB access), SyncJob, JobStatus enum
  Sync/       SyncWorker (one pass over due rows), RunStats
  Channel/    Channel interface, Shopify, Ebay, ChannelException
  Http/       HttpClient interface + curl implementation
  Log/        PSR-3 file logger
bin/sync.php  entry point for cron / docker
```

## Validation

- SKU goes through `Sku::fromString()`: trimmed, 1 to 64 chars, latin letters, digits and `. _ / -`, can't start with a separator.
- Stock is 0 to 100 000, a sale can't take it below 0.
- Shopify `inventory_item_id` must be a positive integer, eBay SKU at most 50 chars. Bad listing data fails the row without calling the API.
- Config: API URLs must be https, Shopify location id must be set. A half-filled channel is a startup error, not a silently disabled channel.

All queries use prepared statements, the checks above are about bad data, not SQL injection.

## Run with Docker

```
cp .env.example .env   # fill in tokens
docker compose up --build
```

MySQL starts with the schema from `sql/`, the `sync` container runs a pass every minute as a non-root user and logs to stdout.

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

Same checks run in GitHub Actions on PHP 8.2, 8.3 and 8.4. The tests use SQLite in memory and fake HTTP/channel clients, so they need no network and no MySQL.

## Not done yet

- eBay OAuth token refresh (token comes from `.env`)
- Several workers in parallel. The lock assumes one cron job; with more workers I'd claim rows with `SELECT ... FOR UPDATE SKIP LOCKED`.
- Alerting on `failed` rows. For now they are in the table and in the log.

## Notes

Written with Claude Code as a pair programmer. I set the design, reviewed every change and wrote the test cases around the parts that usually break in this kind of sync: rate limits, partial failures and a sale happening in the middle of a push.
