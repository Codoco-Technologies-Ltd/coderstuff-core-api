FROM dunglas/frankenphp:1.14.1-php8.5-alpine AS base
RUN install-php-extensions pdo_pgsql redis pcntl sockets intl opcache zip opentelemetry-1.5.0
WORKDIR /app
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini

# Tools for local work and dependency installs.
FROM base AS dev
COPY --from=composer:2.11.3 /usr/bin/composer /usr/bin/composer

FROM dev AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY . .
RUN composer dump-autoload --optimize --no-dev

FROM base AS app
ENV SERVER_NAME=:8080 APP_ENV=production
COPY --from=vendor /app /app
RUN mkdir -p storage/framework/cache storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy
USER www-data
EXPOSE 8080
