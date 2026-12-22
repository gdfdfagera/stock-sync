# stock-sync

Keeps stock quantities in Shopify and eBay in line with our own database.

Plain PHP 8.2+, PDO (MySQL in production), curl. No framework and no Composer packages, so it can be dropped into an existing PHP codebase and run from cron.

## How it works

1. Stock changes go through `Inventory::setStock()` / `Inventory::adjust()`. If the number actually changed, a row is written to `sync_queue` for every active listing of that SKU, in the same transaction.
2. There is only one pending row per SKU and channel. If three units sell before the next run, the channel gets one call with the final number, not three.
3. `bin/sync.php` runs from cron, takes a file lock and pushes due rows to the channel APIs.
4. 429 and 5xx are retried with backoff (1, 2, 4, 8 min... up to 1 h), or after `Retry-After` when the API sends it. Other 4xx are marked `failed` right away with the error saved, because retrying a bad request doesn't help.
5. If stock changes while a push is in flight, the row is not marked done (`markDone` checks the qty) and the new number goes out on the next run.

eBay's bulk endpoint returns 200 even when an item fails, so the per-item `statusCode` is checked too.

## Run

```
mysql shop < sql/schema.mysql.sql
cp config.example.php config.php   # fill in tokens
php bin/sync.php
```

Cron:

```
* * * * * php /path/to/stock-sync/bin/sync.php
```

## Tests

```
php tests/run.php
```

The tests use SQLite in memory and fake HTTP/channel clients, so they need no network and no MySQL.

## Not done yet

- eBay OAuth token refresh (token is passed in config)
- Running several workers in parallel. The lock assumes one cron job; with more workers I'd claim rows with `SELECT ... FOR UPDATE SKIP LOCKED`.
- Alerting on `failed` rows. For now they are in the table and in `sync.log`.

## Notes

Written with Claude Code as a pair programmer. I set the design, reviewed every change and wrote the test cases around the parts that usually break in this kind of sync: rate limits, partial failures and a sale happening in the middle of a push.
