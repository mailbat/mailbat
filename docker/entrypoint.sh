#!/bin/sh
set -e

cd /var/www/html

# Without an APP_KEY in the environment, one is generated once and kept in the
# storage volume, so the web, worker and scheduler containers share it.
if [ -z "${APP_KEY:-}" ]; then
    key_file="storage/app/app.key"

    if [ ! -s "$key_file" ]; then
        (umask 077 && php artisan key:generate --show > "$key_file")
    fi

    APP_KEY="$(cat "$key_file")"
    export APP_KEY
fi

# Only the web container prepares the application; the others wait for it to be healthy.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs

    php artisan migrate --force
    php artisan db:seed --class=PermissionSeeder --force
    php artisan storage:link --force
    php artisan optimize
fi

exec "$@"
