FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# extensions are checked in the runtime image below, not in the composer one
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
    --optimize-autoloader --ignore-platform-reqs

FROM php:8.3-cli-alpine
RUN docker-php-ext-install pdo_mysql \
    && addgroup -S app && adduser -S app -G app

WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY bin ./bin

USER app

# same as the cron line, one pass a minute; exit code 2 = bad config, no point looping
CMD ["sh", "-c", "while true; do php bin/sync.php; [ $? -eq 2 ] && exit 2; sleep 60; done"]
