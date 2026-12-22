#!/usr/bin/env bash
# End-to-end check in Docker: MySQL + worker image + fake Shopify/eBay behind TLS.
# Usage: e2e/run.sh   (from the repo root; tears everything down at the end)
set -euo pipefail
cd "$(dirname "$0")/.."

C=(docker compose -p stock-sync-e2e --env-file e2e/.env.e2e -f docker-compose.yml -f e2e/docker-compose.e2e.yml)
set -a; source e2e/.env.e2e; set +a
FAILED=0

pass() { printf '  \033[32mok\033[0m   %s\n' "$1"; }
fail() { printf '  \033[31mFAIL\033[0m %s\n' "$1"; FAILED=1; }
check() { if [ "$2" == "$3" ]; then pass "$1"; else fail "$1 (expected '$2', got '$3')"; fi; }

sql() { "${C[@]}" exec -T -e MYSQL_PWD="$DB_ROOT_PASS" db mysql -uroot -N -B shop -e "$1"; }
stock() { "${C[@]}" run --rm --no-deps -T sync php bin/stock.php "$@"; }
sync_once() { "${C[@]}" run --rm --no-deps -T sync php bin/sync.php; }
requests() { "${C[@]}" exec -T mock sh -c 'cat /data/requests.jsonl 2>/dev/null || true'; }
scenario() { echo "$1" | "${C[@]}" exec -T mock sh -c 'cat > /data/scenario.json'; }
reset_mock() { "${C[@]}" exec -T mock sh -c ': > /data/requests.jsonl; echo "{}" > /data/scenario.json'; }
queue() { sql "SELECT CONCAT(channel, ':', sku, ':', qty, ':', status, ':', attempts) FROM sync_queue WHERE $1 ORDER BY id"; }

cleanup() { "${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; }
[ "${KEEP:-}" = 1 ] || trap cleanup EXIT

echo "== test CA and server certificate"
if [ ! -f e2e/certs/server.crt ]; then
    mkdir -p e2e/certs
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=stock-sync e2e CA" \
        -keyout e2e/certs/ca.key -out e2e/certs/ca.crt 2>/dev/null
    openssl req -newkey rsa:2048 -nodes -subj "/CN=mock" \
        -keyout e2e/certs/server.key -out e2e/certs/server.csr 2>/dev/null
    printf 'subjectAltName=DNS:mock-shopify.test,DNS:mock-ebay.test\n' > e2e/certs/san.ext
    openssl x509 -req -in e2e/certs/server.csr -CA e2e/certs/ca.crt -CAkey e2e/certs/ca.key -CAcreateserial \
        -days 2 -extfile e2e/certs/san.ext -out e2e/certs/server.crt 2>/dev/null
    chmod 644 e2e/certs/*.key
fi

echo "== build and start"
cleanup
"${C[@]}" build -q sync
"${C[@]}" up -d --wait db mock tls >/dev/null
reset_mock

echo "== seed"
sql "INSERT INTO products (sku, title, qty) VALUES ('C9300-24T', 'Catalyst 9300 24p', 10), ('WS-C2960X', 'Catalyst 2960X', 3);
     INSERT INTO listings (sku, channel, external_id, active) VALUES
       ('C9300-24T', 'shopify', '808950810', 1), ('C9300-24T', 'ebay', 'C9300-24T', 1),
       ('WS-C2960X', 'ebay', 'WS-C2960X', 1), ('WS-C2960X', 'shopify', '808950811', 0);"

echo "1. container runs as non-root"
check "uid is not 0" "true" "$([ "$("${C[@]}" run --rm --no-deps -T sync id -u)" != "0" ] && echo true || echo false)"

echo "2. three sales -> one push per channel with the final number, over TLS"
stock adjust C9300-24T -1 >/dev/null; stock adjust C9300-24T -1 >/dev/null; stock adjust C9300-24T -1 >/dev/null
check "queued once per channel" $'shopify:C9300-24T:7:pending:0\nebay:C9300-24T:7:pending:0' "$(queue "sku='C9300-24T'")"
sync_once
check "shopify got available=7" "7" "$(requests | jq -s -r '[.[] | select(.channel=="shopify")][0].body.available')"
check "ebay got quantity=7" "7" "$(requests | jq -s -r '[.[] | select(.channel=="ebay")][0].body.requests[0].shipToLocationAvailability.quantity')"
check "2 API calls in total" "2" "$(requests | wc -l | tr -d ' ')"
check "rows done" $'shopify:C9300-24T:7:done:0\nebay:C9300-24T:7:done:0' "$(queue "sku='C9300-24T'")"

echo "3. nothing due -> no API calls"
reset_mock; sync_once
check "no calls" "0" "$(requests | wc -l | tr -d ' ')"

echo "4. Shopify rate limit: row waits Retry-After without losing an attempt, then goes out"
reset_mock; scenario '{"shopify":["429:2"]}'
stock set C9300-24T 5 >/dev/null
sync_once
check "shopify postponed, ebay done" $'shopify:C9300-24T:5:pending:0\nebay:C9300-24T:5:done:0' "$(queue "qty=5")"
sleep 3; sync_once
check "shopify done after Retry-After" "shopify:C9300-24T:5:done:0" "$(queue "qty=5 AND channel='shopify'")"

echo "5. expired eBay token: channel paused, rows kept, no attempts burned"
reset_mock; scenario '{"ebay":["401"]}'
stock adjust WS-C2960X -1 >/dev/null; stock adjust C9300-24T -1 >/dev/null
sync_once
check "only one eBay call after 401" "1" "$(requests | jq -s '[.[] | select(.channel=="ebay")] | length')"
check "both eBay rows pending, 0 attempts" $'ebay:WS-C2960X:2:pending:0\nebay:C9300-24T:4:pending:0' "$(queue "channel='ebay' AND status<>'done'")"
check "inactive Shopify listing not queued" "" "$(queue "sku='WS-C2960X' AND channel='shopify'")"
sql "UPDATE sync_queue SET next_attempt_at = 0 WHERE status = 'pending'" # token fixed, don't wait 5 min
sync_once
check "eBay rows done after token is back" "" "$(queue "status='pending'")"

echo "6. eBay item error inside HTTP 200 -> row failed with the reason, Shopify fine"
reset_mock; scenario '{"ebay":["item400"]}'
stock adjust C9300-24T -1 >/dev/null
sync_once
check "ebay failed" "ebay:C9300-24T:3:failed:1" "$(queue "channel='ebay' AND qty=3")"
check "reason saved" "1" "$(sql "SELECT COUNT(*) FROM sync_queue WHERE status='failed' AND last_error LIKE '%Invalid quantity%'")"
check "shopify done" "shopify:C9300-24T:3:done:0" "$(queue "channel='shopify' AND qty=3")"

echo "7. bad input is rejected by the CLI"
set +e
stock set 'C93 00' 1 >/dev/null 2>&1; check "invalid SKU -> exit 1" "1" "$?"
stock set C9300-24T -5 >/dev/null 2>&1; check "negative stock -> exit 1" "1" "$?"
stock adjust NOPE-1 -1 >/dev/null 2>&1; check "unknown SKU -> exit 1" "1" "$?"
stock set C9300-24T abc >/dev/null 2>&1; check "not a number -> exit 64" "64" "$?"
"${C[@]}" run --rm --no-deps -T -e SHOPIFY_TOKEN= sync php bin/sync.php >/dev/null 2>&1; check "half-filled Shopify config -> exit 2" "2" "$?"
set -e
check "stock unchanged" "3" "$(sql "SELECT qty FROM products WHERE sku='C9300-24T'")"

echo "8. one pending row per sku+channel is enforced by MySQL"
set +e
sql "INSERT INTO sync_queue (sku, channel, external_id, qty, status, next_attempt_at, created_at, updated_at)
     VALUES ('X', 'ebay', 'X', 1, 'pending', 0, 0, 0), ('X', 'ebay', 'X', 2, 'pending', 0, 0, 0)" >/dev/null 2>&1
check "duplicate pending insert refused" "1" "$?"
set -e

echo "9. long-running container (default CMD) picks up a change by itself"
reset_mock
stock set C9300-24T 9 >/dev/null
"${C[@]}" up -d sync >/dev/null
for _ in $(seq 1 20); do [ -z "$(queue "status='pending' AND qty=9")" ] && break; sleep 1; done
check "pushed by the running worker" "" "$(queue "status='pending' AND qty=9")"
check "worker logs to stdout" "1" "$("${C[@]}" logs sync | grep -c 'Run finished: 2 ok' | tr -d ' ' || true)"
"${C[@]}" stop sync >/dev/null

echo "10. integration tests from the host against this MySQL"
sql "CREATE DATABASE IF NOT EXISTS shop_test"
"${C[@]}" exec -T -e MYSQL_PWD="$DB_ROOT_PASS" db sh -c 'mysql -uroot shop_test' < sql/schema.mysql.sql
if MYSQL_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=shop_test;charset=utf8mb4" MYSQL_TEST_USER=root \
    MYSQL_TEST_PASS="$DB_ROOT_PASS" vendor/bin/phpunit --testsuite integration --fail-on-skipped >/dev/null; then
    pass "phpunit integration suite"
else
    fail "phpunit integration suite"
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "E2E: all checks passed"; else echo "E2E: FAILED"; exit 1; fi
