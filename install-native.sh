#!/usr/bin/env bash
#
# Mailbat native installer (without Docker) for a fresh Ubuntu 22.04/24.04 or
# Debian 12/13 VPS. The recommended installer is install.sh, which uses Docker.
#
#   curl -fsSL https://mailbat.dev/install-native.sh | sudo bash
#
# Installs nginx, PHP-FPM, MariaDB, Node.js (build only), Supervisor (queue
# worker), a cron entry (scheduler) and, when a domain is given, a Let's Encrypt
# certificate. Re-run with `update` to upgrade an existing installation:
#
#   sudo bash install-native.sh update
#
# A backup is made before every update (skip it with MAILBAT_SKIP_BACKUP=1), and
# every night while the daily backup is on (System settings). The backups are in
# storage/backups of the installation. Restore one, also on a new server
# installed with the same domain:
#
#   sudo bash /var/www/mailbat/install-native.sh restore mailbat-2026-12-28-023000.zip
#   sudo bash /var/www/mailbat/install-native.sh restore /root/mailbat-2026-12-28-023000.zip
#
# Optional environment variables (they skip the matching question):
#   MAILBAT_DOMAIN     public domain name, e.g. newsletter.example.com
#   MAILBAT_EMAIL      email for Let's Encrypt expiry notices
#   MAILBAT_REF        git branch or tag to install (default: main)
#   MAILBAT_DIR        install directory (default: /var/www/mailbat)
#   MAILBAT_TELEMETRY  set to "off" to disable the anonymous install ping
#   MAILBAT_ADMIN_EMAIL     email of the first admin; empty to create it in the browser
#   MAILBAT_ADMIN_NAME      name of the first admin (default: Admin)
#   MAILBAT_ADMIN_PASSWORD  password of the first admin (asked for when left out)
#
# Anonymous install ping: see send_ping() below. It sends a random install id,
# the event name, the script version, the OS and the PHP version. It never
# sends the domain, the email address or any password.

set -Eeuo pipefail

SCRIPT_VERSION="1"
INSTALL_METHOD="native"
REPO_URL="https://github.com/mailbat/mailbat.git"

# Endpoint that receives the anonymous install pings. Leave empty to send nothing.
TELEMETRY_URL="https://mailbat.dev/api/v1/installation-events"

MAILBAT_REF="${MAILBAT_REF:-main}"
MAILBAT_DIR="${MAILBAT_DIR:-/var/www/mailbat}"
STATE_DIR="/etc/mailbat"
WEB_USER="www-data"
NODE_MAJOR="22"

CURRENT_STEP="start"
MODE="${1:-install}"
REQUESTED_BACKUP="${2:-}"
BACKUPS_DIR="${MAILBAT_DIR}/storage/backups"

export DEBIAN_FRONTEND=noninteractive
export COMPOSER_ALLOW_SUPERUSER=1

if [ -t 1 ]; then
    BOLD=$'\033[1m'; GREEN=$'\033[32m'; YELLOW=$'\033[33m'; RED=$'\033[31m'; RESET=$'\033[0m'
else
    BOLD=""; GREEN=""; YELLOW=""; RED=""; RESET=""
fi

info() { printf '%s==>%s %s\n' "$GREEN" "$RESET" "$*"; }
warn() { printf '%sWarning:%s %s\n' "$YELLOW" "$RESET" "$*" >&2; }
fail() { printf '%sError:%s %s\n' "$RED" "$RESET" "$*" >&2; exit 1; }

step() {
    CURRENT_STEP="$1"
    info "$1"
}

# ---------------------------------------------------------------------------
# Anonymous install counter
# ---------------------------------------------------------------------------

install_id() {
    mkdir -p "$STATE_DIR"
    if [ ! -s "$STATE_DIR/install_id" ]; then
        cat /proc/sys/kernel/random/uuid > "$STATE_DIR/install_id"
    fi
    cat "$STATE_DIR/install_id"
}

send_ping() {
    local event="$1" detail="${2:-}"

    if [ "${MAILBAT_TELEMETRY:-on}" = "off" ] || [ -z "$TELEMETRY_URL" ]; then
        return 0
    fi

    local os_name php_version payload
    os_name="$(. /etc/os-release && echo "${ID}-${VERSION_ID}")"
    php_version="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo none)"
    payload=$(printf '{"id":"%s","event":"%s","detail":"%s","method":"%s","script":"%s","ref":"%s","os":"%s","php":"%s"}' \
        "$(install_id)" "$event" "$detail" "$INSTALL_METHOD" "$SCRIPT_VERSION" "$MAILBAT_REF" "$os_name" "$php_version")

    curl -fsS --max-time 5 -H 'Content-Type: application/json' -d "$payload" "$TELEMETRY_URL" >/dev/null 2>&1 || true
}

on_error() {
    local exit_code=$?
    trap - ERR
    printf '%sThe installer failed during the step: %s (exit code %s).%s\n' "$RED" "$CURRENT_STEP" "$exit_code" "$RESET" >&2
    send_ping "${MODE}_failed" "$(printf '%s' "$CURRENT_STEP" | tr -c 'A-Za-z0-9 _-' '_')"
    exit "$exit_code"
}
trap on_error ERR

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

ask() {
    # ask VARIABLE "Question" -> keeps a value that is already set in the environment.
    local variable="$1" question="$2" answer=""

    if [ -n "${!variable:-}" ]; then
        return 0
    fi

    if [ -r /dev/tty ]; then
        read -r -p "$question " answer < /dev/tty || true
    fi

    printf -v "$variable" '%s' "$answer"
}

random_string() {
    head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "$1"
}

set_env() {
    # set_env KEY VALUE -> replaces the line (also a commented default) or appends it.
    local key="$1" value="$2" file="$MAILBAT_DIR/.env"
    sed -i -E "/^#? ?${key}=/d" "$file"
    printf '%s="%s"\n' "$key" "$value" >> "$file"
}

artisan() {
    runuser -u "$WEB_USER" -- php "$MAILBAT_DIR/artisan" "$@"
}

in_app_dir() {
    (cd "$MAILBAT_DIR" && "$@")
}

env_value() {
    # env_value KEY -> its value in .env, without surrounding quotes.
    grep -E "^$1=" "$MAILBAT_DIR/.env" | tail -n 1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'
}

# ---------------------------------------------------------------------------
# Backups
# ---------------------------------------------------------------------------

prepare_backups_dir() {
    mkdir -p "$BACKUPS_DIR"
    chown "$WEB_USER:$WEB_USER" "$BACKUPS_DIR"
    chmod 700 "$BACKUPS_DIR"
}

can_back_up() {
    artisan list --raw 2>/dev/null | grep -q '^mailbat:backup '
}

backup_before_update() {
    if [ "${MAILBAT_SKIP_BACKUP:-}" = "1" ]; then
        warn "No backup is made before the update (MAILBAT_SKIP_BACKUP=1)."
        return 0
    fi
    if ! can_back_up; then
        warn "The installed version cannot make backups yet, so none is made before this update."
        return 0
    fi

    step "Backing up the data before the update"
    artisan mailbat:backup \
        || fail "The backup failed (see above), so nothing was updated. To update without a backup: sudo MAILBAT_SKIP_BACKUP=1 bash ${MAILBAT_DIR}/install-native.sh update"
}

# ---------------------------------------------------------------------------
# Checks
# ---------------------------------------------------------------------------

check_system() {
    step "Checking the system"

    [ "$(id -u)" -eq 0 ] || fail "Run the installer as root (sudo)."
    [ -r /etc/os-release ] || fail "Unsupported system: /etc/os-release is missing."

    # shellcheck disable=SC1091
    . /etc/os-release

    case "${ID}-${VERSION_ID}" in
        ubuntu-22.04|ubuntu-24.04|ubuntu-26.04|debian-12|debian-13) ;;
        *) fail "Unsupported system ${PRETTY_NAME:-unknown}. Supported: Ubuntu 22.04/24.04, Debian 12/13." ;;
    esac

    case "$(uname -m)" in
        x86_64|aarch64) ;;
        *) fail "Unsupported architecture $(uname -m)." ;;
    esac

    if [ "$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)" -lt 900 ]; then
        warn "Less than 1 GB of RAM: building the frontend may run out of memory. Add swap if it does."
    fi
}

# ---------------------------------------------------------------------------
# Install steps
# ---------------------------------------------------------------------------

install_packages() {
    step "Installing system packages"

    apt-get update -y
    apt-get install -y ca-certificates curl gnupg git unzip lsb-release apt-transport-https \
        nginx mariadb-server supervisor cron openssl

    local php_version=""
    for candidate in 8.4 8.3; do
        if apt-cache show "php${candidate}-fpm" >/dev/null 2>&1; then
            php_version="$candidate"
            break
        fi
    done

    if [ -z "$php_version" ]; then
        step "Adding the PHP package repository"
        # shellcheck disable=SC1091
        . /etc/os-release
        if [ "$ID" = "ubuntu" ]; then
            apt-get install -y software-properties-common
            add-apt-repository -y ppa:ondrej/php
        else
            curl -fsSL https://packages.sury.org/php/apt.gpg -o /etc/apt/trusted.gpg.d/sury-php.gpg
            echo "deb https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/sury-php.list
        fi
        apt-get update -y
        php_version="8.3"
    fi

    PHP_VERSION="$php_version"

    step "Installing PHP ${PHP_VERSION}"
    apt-get install -y "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mysql" \
        "php${PHP_VERSION}-sqlite3" "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" \
        "php${PHP_VERSION}-curl" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-intl" \
        "php${PHP_VERSION}-gd" "php${PHP_VERSION}-bcmath"

    update-alternatives --set php "/usr/bin/php${PHP_VERSION}" >/dev/null 2>&1 || true

    cat > "/etc/php/${PHP_VERSION}/fpm/conf.d/99-mailbat.ini" <<'INI'
upload_max_filesize = 20M
post_max_size = 20M
memory_limit = 256M
INI
    systemctl restart "php${PHP_VERSION}-fpm"
}

install_node() {
    if command -v node >/dev/null 2>&1 && [ "$(node -p 'process.versions.node.split(".")[0]')" -ge 20 ]; then
        return 0
    fi

    step "Installing Node.js ${NODE_MAJOR} (needed to build the frontend)"
    mkdir -p /etc/apt/keyrings
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_${NODE_MAJOR}.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
    apt-get update -y
    apt-get install -y nodejs
}

install_composer() {
    if command -v composer >/dev/null 2>&1; then
        return 0
    fi

    step "Installing Composer"
    local expected actual
    expected="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    actual="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    [ "$expected" = "$actual" ] || fail "The Composer installer signature does not match."
    php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
}

create_database() {
    step "Creating the database"

    DB_NAME="mailbat"
    DB_USER="mailbat"
    DB_PASSWORD="$(random_string 32)"

    systemctl enable --now mariadb
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL
}

fetch_code() {
    step "Downloading Mailbat (${MAILBAT_REF})"

    mkdir -p "$(dirname "$MAILBAT_DIR")"
    git clone --depth 1 --branch "$MAILBAT_REF" "$REPO_URL" "$MAILBAT_DIR"
}

build_app() {
    step "Installing PHP dependencies"
    in_app_dir composer install --no-dev --optimize-autoloader --no-interaction

    step "Building the frontend"
    in_app_dir npm ci --no-audit --no-fund
    in_app_dir npm run build
}

write_env() {
    step "Writing the configuration"

    cp "$MAILBAT_DIR/.env.example" "$MAILBAT_DIR/.env"

    local scheme="http" host="${MAILBAT_DOMAIN:-$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')}"

    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env APP_URL "${scheme}://${host}"
    set_env LOG_LEVEL warning
    set_env DB_CONNECTION mysql
    set_env DB_HOST 127.0.0.1
    set_env DB_PORT 3306
    set_env DB_DATABASE "$DB_NAME"
    set_env DB_USERNAME "$DB_USER"
    set_env DB_PASSWORD "$DB_PASSWORD"
    set_env QUEUE_CONNECTION database
    set_env SESSION_DRIVER database
    set_env CACHE_STORE database

    chown -R "$WEB_USER:$WEB_USER" "$MAILBAT_DIR"
    chmod 640 "$MAILBAT_DIR/.env"

    artisan key:generate --force
}

prepare_app() {
    step "Running the migrations"
    artisan migrate --force
    artisan db:seed --class=PermissionSeeder --force
    artisan mailbat:oauth-keys
    artisan storage:link --force
    artisan optimize
}

configure_nginx() {
    step "Configuring nginx"

    local server_name="${MAILBAT_DOMAIN:-_}"

    cat > /etc/nginx/sites-available/mailbat <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name ${server_name};
    root ${MAILBAT_DIR}/public;
    index index.php;
    charset utf-8;
    client_max_body_size 20M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        fastcgi_pass unix:/run/php/php${PHP_VERSION}-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX

    rm -f /etc/nginx/sites-enabled/default
    ln -sf /etc/nginx/sites-available/mailbat /etc/nginx/sites-enabled/mailbat
    nginx -t
    systemctl enable --now nginx
    systemctl reload nginx
}

configure_background_processes() {
    step "Configuring the queue worker and the scheduler"

    cat > /etc/supervisor/conf.d/mailbat-worker.conf <<SUPERVISOR
[program:mailbat-worker]
command=php ${MAILBAT_DIR}/artisan queue:work --max-time=3600
user=${WEB_USER}
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=${MAILBAT_DIR}/storage/logs/worker.log
SUPERVISOR

    systemctl enable --now supervisor
    supervisorctl reread >/dev/null
    supervisorctl update >/dev/null

    cat > /etc/cron.d/mailbat <<CRON
* * * * * ${WEB_USER} cd ${MAILBAT_DIR} && php artisan schedule:run >> /dev/null 2>&1
CRON
    chmod 644 /etc/cron.d/mailbat
}

configure_ssl() {
    APP_SCHEME="http"

    if [ -z "${MAILBAT_DOMAIN:-}" ]; then
        warn "No domain given, so no SSL certificate was requested. The site runs on plain HTTP."
        return 0
    fi

    step "Requesting a Let's Encrypt certificate"
    apt-get install -y certbot python3-certbot-nginx

    local email_option="--register-unsafely-without-email"
    if [ -n "${MAILBAT_EMAIL:-}" ]; then
        email_option="--email ${MAILBAT_EMAIL}"
    fi

    # shellcheck disable=SC2086
    if certbot --nginx --non-interactive --agree-tos --redirect $email_option -d "$MAILBAT_DOMAIN"; then
        APP_SCHEME="https"
        set_env APP_URL "https://${MAILBAT_DOMAIN}"
        artisan optimize
    else
        warn "The certificate request failed. Check that the DNS A record of ${MAILBAT_DOMAIN} points to this server, then run: certbot --nginx -d ${MAILBAT_DOMAIN}"
        warn "After that, set APP_URL to https://${MAILBAT_DOMAIN} in ${MAILBAT_DIR}/.env and run: php artisan optimize"
    fi
}

create_admin() {
    ADMIN_CREATED="false"

    if [ -z "${MAILBAT_ADMIN_EMAIL:-}" ]; then
        return 0
    fi

    step "Creating the first admin"

    local options=(--initial "--name=${MAILBAT_ADMIN_NAME:-Admin}" "--email=${MAILBAT_ADMIN_EMAIL}")

    if [ -n "${MAILBAT_ADMIN_PASSWORD:-}" ]; then
        options+=("--password=${MAILBAT_ADMIN_PASSWORD}")
    fi

    # The password is asked for on the terminal, also when the script itself is piped into bash.
    if [ -z "${MAILBAT_ADMIN_PASSWORD:-}" ] && [ -r /dev/tty ]; then
        artisan mailbat:create-admin "${options[@]}" < /dev/tty && ADMIN_CREATED="true"
    else
        artisan mailbat:create-admin --no-interaction "${options[@]}" && ADMIN_CREATED="true"
    fi

    if [ "$ADMIN_CREATED" != "true" ]; then
        warn "The admin could not be created. Create it in the browser with the setup address below, or later with: php artisan mailbat:create-admin"
    fi
}

# ---------------------------------------------------------------------------
# Commands
# ---------------------------------------------------------------------------

run_install() {
    check_system

    if [ -e /opt/mailbat/docker-compose.yml ]; then
        fail "Mailbat is already installed with Docker in /opt/mailbat. Update it with: sudo bash /opt/mailbat/install.sh update"
    fi

    if [ -e "$MAILBAT_DIR/.env" ]; then
        fail "Mailbat is already installed in ${MAILBAT_DIR}. To upgrade it, run: sudo bash ${MAILBAT_DIR}/install-native.sh update"
    fi
    [ ! -e "$MAILBAT_DIR" ] || [ -z "$(ls -A "$MAILBAT_DIR")" ] || fail "${MAILBAT_DIR} exists and is not empty."

    ask MAILBAT_DOMAIN "Domain name pointing to this server (e.g. newsletter.example.com), empty to use the IP address:"
    if [ -n "$MAILBAT_DOMAIN" ]; then
        ask MAILBAT_EMAIL "Email address for Let's Encrypt notices (optional):"
    fi
    ask MAILBAT_ADMIN_EMAIL "Email address of the first admin, empty to create the admin in the browser:"

    send_ping "install_started"

    install_packages
    install_node
    install_composer
    create_database
    fetch_code
    build_app
    write_env
    prepare_backups_dir
    prepare_app
    configure_nginx
    configure_background_processes
    configure_ssl
    create_admin

    send_ping "install_succeeded"

    local url
    url="$(grep '^APP_URL=' "$MAILBAT_DIR/.env" | cut -d'"' -f2)"

    printf '\n%sMailbat is installed.%s\n\n' "$BOLD" "$RESET"
    if [ "$ADMIN_CREATED" = "true" ]; then
        printf '  Sign in at %s%s/login%s and finish the settings under System settings.\n' "$BOLD" "$url" "$RESET"
    else
        # The wizard only opens from this address: it carries the secret setup token.
        printf '  Open this address to create the first admin account (keep it secret):\n'
        printf '  %s%s%s\n' "$BOLD" "$(artisan mailbat:setup-url | grep -o 'http[^ ]*setup?token=[^ ]*')" "$RESET"
        printf '  Print it again later with: php %s/artisan mailbat:setup-url\n' "$MAILBAT_DIR"
    fi
    printf '  Application: %s\n' "$MAILBAT_DIR"
    printf '  Update later: sudo bash %s/install-native.sh update\n\n' "$MAILBAT_DIR"
    printf 'Outgoing mail is configured in the interface (Settings), not in .env.\n'
    printf 'Make sure the firewall allows ports 80 and 443.\n'
}

run_update() {
    check_system
    [ -e "$MAILBAT_DIR/.env" ] || fail "No Mailbat installation found in ${MAILBAT_DIR}."

    send_ping "update_started"

    backup_before_update

    step "Downloading the new version"
    git -c safe.directory="$MAILBAT_DIR" -C "$MAILBAT_DIR" fetch --depth 1 origin "$MAILBAT_REF"
    git -c safe.directory="$MAILBAT_DIR" -C "$MAILBAT_DIR" reset --hard FETCH_HEAD

    artisan down --retry=60 || true
    build_app
    chown -R "$WEB_USER:$WEB_USER" "$MAILBAT_DIR"
    prepare_backups_dir

    step "Migrating"
    artisan migrate --force
    artisan db:seed --class=PermissionSeeder --force
    artisan mailbat:oauth-keys
    artisan optimize
    artisan queue:restart
    artisan up

    send_ping "update_succeeded"
    info "Mailbat is up to date."
}

run_restore() {
    local source="$REQUESTED_BACKUP" name key_output backup_key

    check_system
    [ -e "$MAILBAT_DIR/.env" ] || fail "No Mailbat installation found in ${MAILBAT_DIR}. On a new server install Mailbat first, with the same domain, then restore the backup into it."
    [ -n "$source" ] || fail "Name the backup to restore: sudo bash ${MAILBAT_DIR}/install-native.sh restore <file>"
    can_back_up || fail "The installed version cannot restore backups. Update it first: sudo bash ${MAILBAT_DIR}/install-native.sh update"

    prepare_backups_dir

    # The application reads the backup as the web user: a backup from elsewhere is copied among the others.
    if [ -f "$source" ]; then
        name="$(basename "$source")"
        if [ "$(realpath "$source")" != "$(realpath -m "$BACKUPS_DIR/$name")" ]; then
            cp "$source" "$BACKUPS_DIR/$name"
        fi
    elif [ -f "$BACKUPS_DIR/$source" ]; then
        name="$source"
    else
        fail "The backup ${source} was not found (nor in ${BACKUPS_DIR})."
    fi
    chown "$WEB_USER:$WEB_USER" "$BACKUPS_DIR/$name"
    chmod 600 "$BACKUPS_DIR/$name"

    step "Reading the backup"
    if ! key_output="$(artisan mailbat:restore "${BACKUPS_DIR}/${name}" --app-key)"; then
        printf '%s\n' "$key_output" >&2
        fail "${name} cannot be restored (see above). Nothing was changed."
    fi
    backup_key="$(printf '%s\n' "$key_output" | tail -n 1 | tr -d '\r')"

    if [ -r /dev/tty ] && [ "${MAILBAT_ASSUME_YES:-}" != "1" ]; then
        local answer=""
        read -r -p "The current data of Mailbat is replaced with the backup ${name}. Continue? [y/N] " answer < /dev/tty || true
        [[ "$answer" =~ ^[Yy]$ ]] || fail "Nothing was changed."
    fi

    step "Stopping the queue worker"
    supervisorctl stop mailbat-worker >/dev/null || true

    # The restore backs up the current data first, still under the current APP_KEY.
    step "Restoring ${name}"
    if ! artisan mailbat:restore "${BACKUPS_DIR}/${name}" --force; then
        fail "The restore failed (see above). The queue worker stays stopped; start it once it is fixed: supervisorctl start mailbat-worker"
    fi

    if [ "$backup_key" != "$(env_value APP_KEY)" ]; then
        step "Switching to the APP_KEY of the backup"
        cp -p "$MAILBAT_DIR/.env" "$MAILBAT_DIR/.env.before-restore"
        set_env APP_KEY "$backup_key"
        chown "$WEB_USER:$WEB_USER" "$MAILBAT_DIR/.env"
        chmod 640 "$MAILBAT_DIR/.env"
        info "The previous configuration is kept in ${MAILBAT_DIR}/.env.before-restore"
    fi

    step "Starting Mailbat"
    artisan optimize
    systemctl reload 'php*-fpm.service' >/dev/null 2>&1 || true
    supervisorctl start mailbat-worker >/dev/null

    info "The backup ${name} was restored."
}

case "$MODE" in
    install) run_install ;;
    update) run_update ;;
    restore) run_restore ;;
    *) fail "Unknown command '${MODE}'. Use: install (default), update or restore <backup>." ;;
esac
