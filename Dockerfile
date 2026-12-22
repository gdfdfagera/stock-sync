FROM php:8.3-cli-alpine

RUN docker-php-ext-install pdo_mysql

WORKDIR /app
COPY . .

# same as the cron line, once a minute
CMD ["sh", "-c", "while true; do php bin/sync.php; sleep 60; done"]
