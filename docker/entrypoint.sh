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
    # The keys of the OAuth server the AI apps sign in with (see the MCP server), kept in the storage volume.
    php artisan mailbat:oauth-keys
    php artisan optimize

    # With MAILBAT_ADMIN_EMAIL set, the first start creates the super admin and completes the setup, so the
    # wizard never opens. Otherwise the address of the wizard (with its secret token) goes to the output.
    if [ -n "${MAILBAT_ADMIN_EMAIL:-}" ]; then
        php artisan mailbat:create-admin --initial --no-interaction \
            --name="${MAILBAT_ADMIN_NAME:-Admin}" \
            --email="${MAILBAT_ADMIN_EMAIL}" \
            --password="${MAILBAT_ADMIN_PASSWORD:-}" \
            || echo "The admin could not be created from MAILBAT_ADMIN_EMAIL; use the setup wizard instead." >&2
    fi

    php artisan mailbat:setup-url
fi

exec "$@"
