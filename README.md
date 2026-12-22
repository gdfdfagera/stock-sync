# stock-sync

Keeps stock quantities in Shopify and eBay in line with our own database.

Plain PHP 8.2+, PDO (MySQL in production), curl. No framework and no Composer packages, so it can be dropped into an existing PHP codebase and run from cron, or run as is with Docker.

## How it works

1. Stock changes go through `Inventory::setStock()` / `Inventory::adjust()`. If the number actually changed, a row is written to `sync_queue` for every active listing of that SKU, in the same transaction. `adjust()` does `qty = qty + change` in SQL, so two sales at the same moment don't overwrite each other.
2. There is only one pending row per SKU and channel. If three units sell before the next run, the channel gets one call with the final number, not three.
3. `bin/sync.php` runs from cron, takes a file lock and pushes due rows to the channel APIs.
4. 429 and 5xx are retried with backoff (1, 2, 4, 8 min... up to 1 h), or after `Retry-After` when the API sends it. Other 4xx are marked `failed` right away with the error saved, because retrying a bad request doesn't help.
5. If stock changes while a push is in flight, the row is not marked done (`markDone` checks the qty) and the new number goes out on the next run.

eBay's bulk endpoint returns 200 even when an item fails, so the per-item `statusCode` is checked too.

If a channel has no URL or token in `.env`, its rows are not touched and wait until it is configured again (instead of being marked failed).

## Validation

- SKU goes through `Sku::fromString()`: trimmed, 1 to 64 chars, latin letters, digits and `. _ / -`, can't start with a separator.
- Stock is 0 to 100 000, a sale can't take it below 0.
- Shopify `inventory_item_id` must be a positive integer, eBay SKU at most 50 chars. Bad listing data fails the row without calling the API.

All queries use prepared statements, the checks above are about bad data, not SQL injection.

## Run with Docker

```
cp .env.example .env   # fill in tokens
docker compose up --build
```

MySQL starts with the schema from `sql/`, the `sync` container runs a pass every minute and logs to stdout.

## Run without Docker

```
mysql shop < sql/schema.mysql.sql
cp .env.example .env   # fill in DB and tokens
php bin/sync.php
```

Cron:

```
* * * * * php /path/to/stock-sync/bin/sync.php
```

## Tests

```
php tests/run.php
# or
docker compose run --rm sync php tests/run.php
```

The tests use SQLite in memory and fake HTTP/channel clients, so they need no network and no MySQL.

## Not done yet

- eBay OAuth token refresh (token is passed in config)
- Running several workers in parallel. The lock assumes one cron job; with more workers I'd claim rows with `SELECT ... FOR UPDATE SKIP LOCKED`.
- Alerting on `failed` rows. For now they are in the table and in `sync.log`.

## Notes

Written with Claude Code as a pair programmer. I set the design, reviewed every change and wrote the test cases around the parts that usually break in this kind of sync: rate limits, partial failures and a sale happening in the middle of a push.
