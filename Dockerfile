# syntax=docker/dockerfile:1

# Mailbat production image: FrankenPHP (Caddy + PHP) serving the application.
# The same image runs the web server, the queue worker and the scheduler.

# --- Base: PHP with the extensions the application needs ---------------------
FROM dunglas/frankenphp:1-php8.4 AS base

RUN install-php-extensions \
        bcmath \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        redis \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

# --- PHP dependencies (no dev packages) --------------------------------------
FROM base AS vendor

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && mkdir -p bootstrap/cache \
    && php artisan package:discover --ansi

# --- Frontend build ----------------------------------------------------------
FROM node:22-slim AS assets

WORKDIR /app

COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund

COPY . .
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

# --- Final image -------------------------------------------------------------
FROM base AS production

ENV APP_ENV=production \
    APP_DEBUG=false \
    SERVER_NAME=:80

# The client tools of MariaDB: mailbat:backup dumps the database with mariadb-dump, mailbat:restore loads it with mariadb.
RUN apt-get update \
    && apt-get install -y --no-install-recommends mariadb-client \
    && rm -rf /var/lib/apt/lists/*

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/99-mailbat.ini"
COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/mailbat-entrypoint
RUN chmod +x /usr/local/bin/mailbat-entrypoint

COPY --from=vendor /var/www/html ./
COPY --from=assets /app/public/build ./public/build

# Run as a regular user; the binary may bind ports 80 and 443 without root.
# public/ belongs to root, so the public/storage link is made here, not at start.
RUN setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs storage/backups bootstrap/cache \
        /data/caddy /config/caddy \
    && ln -s /var/www/html/storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy \
    && chmod 700 storage/backups

USER www-data

EXPOSE 80 443 443/udp

HEALTHCHECK --interval=15s --timeout=5s --start-period=60s --retries=5 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/up") === false ? 1 : 0);'

ENTRYPOINT ["mailbat-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]
