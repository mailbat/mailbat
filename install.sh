#!/usr/bin/env bash
#
# Mailbat installer for a fresh Linux VPS, with Docker.
#
#   curl -fsSL https://mailbat.dev/install.sh | sudo bash
#
# Installs Docker (when it is missing), writes the configuration to /opt/mailbat
# and starts the prebuilt Mailbat image: the web server (FrankenPHP, with an
# automatic Let's Encrypt certificate when a domain is given), the queue worker,
# the scheduler and MariaDB. Nothing is built on the server.
#
# Upgrade, or move to a given version (also back to an older one):
#
#   sudo bash /opt/mailbat/install.sh update            # the newest image of the installed version tag
#   sudo bash /opt/mailbat/install.sh update 1.4.0      # a given version
#
# A backup is made before every update (skip it with MAILBAT_SKIP_BACKUP=1), and
# every night while the daily backup is on (System settings). The backups are in
# /opt/mailbat/backups. Restore one, also on a new server installed with the same
# domain:
#
#   sudo bash /opt/mailbat/install.sh restore mailbat-2026-12-28-023000.zip
#   sudo bash /opt/mailbat/install.sh restore /root/mailbat-2026-12-28-023000.zip
#
# Installations from before the move to MariaDB have their MySQL data copied over on
# the first update: the old MySQL volume (db-data) and a dump in backups/ are kept.
#
# Optional environment variables (they skip the matching question):
#   MAILBAT_DOMAIN     public domain name, e.g. newsletter.example.com
#   MAILBAT_EMAIL      email for Let's Encrypt expiry notices
#   MAILBAT_VERSION    image version: latest (default), edge, 1.4 or 1.4.0
#   MAILBAT_DIR        install directory (default: /opt/mailbat)
#   MAILBAT_TELEMETRY  set to "off" to disable the anonymous install ping
#   MAILBAT_ADMIN_EMAIL     email of the first admin; empty to create it in the browser
#   MAILBAT_ADMIN_NAME      name of the first admin (default: Admin)
#   MAILBAT_ADMIN_PASSWORD  password of the first admin (asked for when left out)
#
# Without Docker: install-native.sh installs nginx, PHP-FPM and MariaDB instead.
#
# Anonymous install ping: see send_ping() below. It sends a random install id,
# the event name, the install method, the script version, the image version, the
# OS and the Docker version. It never sends the domain, the email address or any password.

set -Eeuo pipefail

SCRIPT_VERSION="1"
INSTALL_METHOD="docker"
RAW_URL="https://raw.githubusercontent.com/mailbat/mailbat"

# Endpoint that receives the anonymous install pings. Leave empty to send nothing.
TELEMETRY_URL="https://mailbat.dev/api/v1/installation-events"

# Run from an installation (sudo bash /srv/mailbat/install.sh update), the directory is the script's own.
if [ -z "${MAILBAT_DIR:-}" ] && [ -f "${BASH_SOURCE[0]:-}" ] && [ -f "$(dirname "${BASH_SOURCE[0]}")/docker-compose.yml" ]; then
    MAILBAT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
fi
MAILBAT_DIR="${MAILBAT_DIR:-/opt/mailbat}"
STATE_DIR="/etc/mailbat"
NATIVE_DIR="/var/www/mailbat"
HEALTH_TIMEOUT_SECONDS=300

CURRENT_STEP="start"
MODE="${1:-install}"
REQUESTED_VERSION="${2:-}"
# The containers run as www-data, whose user id is 33 in the image.
CONTAINER_UID=33
BACKUPS_DIR="${MAILBAT_DIR}/backups"
CONTAINER_BACKUPS_DIR="/var/www/html/storage/backups"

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

    local os_name docker_version payload
    os_name="$(. /etc/os-release && echo "${ID}-${VERSION_ID:-unknown}")"
    docker_version="$(docker version --format '{{.Server.Version}}' 2>/dev/null || echo none)"
    payload=$(printf '{"id":"%s","event":"%s","detail":"%s","method":"%s","script":"%s","ref":"%s","os":"%s","docker":"%s"}' \
        "$(install_id)" "$event" "$detail" "$INSTALL_METHOD" "$SCRIPT_VERSION" "${MAILBAT_VERSION:-}" "$os_name" "$docker_version")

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

# Named volumes of the compose project: the MySQL data of older versions, and the MariaDB data.
MYSQL_VOLUME="mailbat_db-data"
MARIADB_VOLUME="mailbat_mariadb-data"
# Written once the MySQL data is loaded into MariaDB: from then on the MySQL volume is only a backup.
MARIADB_MOVED_MARKER="${MAILBAT_DIR}/.moved-to-mariadb"

compose() {
    docker compose --project-name mailbat --project-directory "$MAILBAT_DIR" -f "$MAILBAT_DIR/docker-compose.yml" "$@"
}

artisan() {
    compose exec -T app php artisan "$@"
}

git_ref_for_version() {
    # A full version (1.4.0) has a matching git tag (v1.4.0); latest, edge and 1.4 follow the main branch.
    if [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-].*)?$ ]]; then
        echo "v$1"
    else
        echo "main"
    fi
}

set_compose_variable() {
    # set_compose_variable KEY VALUE -> in the .env file that docker compose reads.
    local key="$1" value="$2" file="$MAILBAT_DIR/.env"
    touch "$file"
    sed -i -E "/^${key}=/d" "$file"
    printf '%s=%s\n' "$key" "$value" >> "$file"
}

installed_version() {
    grep -E '^MAILBAT_VERSION=' "$MAILBAT_DIR/.env" 2>/dev/null | tail -n 1 | cut -d= -f2- || true
}

# ---------------------------------------------------------------------------
# Checks
# ---------------------------------------------------------------------------

check_system() {
    step "Checking the system"

    [ "$(id -u)" -eq 0 ] || fail "Run the installer as root (sudo)."
    [ "$(uname -s)" = "Linux" ] || fail "The installer runs on Linux only."
    [ -r /etc/os-release ] || fail "Unsupported system: /etc/os-release is missing."

    case "$(uname -m)" in
        x86_64|aarch64) ;;
        *) fail "Unsupported architecture $(uname -m). Supported: x86_64 and aarch64 (arm64)." ;;
    esac

    if [ "$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)" -lt 900 ]; then
        warn "Less than 1 GB of RAM: Mailbat may run out of memory. Add swap if it does."
    fi
}

check_ports() {
    command -v ss >/dev/null 2>&1 || return 0

    local port
    for port in 80 443; do
        if ss -ltnH "sport = :${port}" 2>/dev/null | grep -q .; then
            fail "Port ${port} is already in use (by nginx, Apache or another web server?). Mailbat needs ports 80 and 443; stop that service first."
        fi
    done
}

# ---------------------------------------------------------------------------
# Install steps
# ---------------------------------------------------------------------------

install_docker() {
    if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
        systemctl enable --now docker >/dev/null 2>&1 || true
        return 0
    fi

    if command -v docker >/dev/null 2>&1; then
        fail "Docker is installed without the Compose plugin. Install it (package docker-compose-plugin), then run the installer again."
    fi

    step "Installing Docker"
    local script
    script="$(mktemp)"
    curl -fsSL https://get.docker.com -o "$script"
    sh "$script"
    rm -f "$script"

    systemctl enable --now docker
    docker compose version >/dev/null 2>&1 || fail "Docker Compose is not available after installing Docker."
}

download_files() {
    local ref
    ref="$(git_ref_for_version "$MAILBAT_VERSION")"

    step "Downloading the Mailbat configuration (${ref})"

    mkdir -p "$MAILBAT_DIR"
    curl -fsSL "${RAW_URL}/${ref}/docker-compose.yml" -o "$MAILBAT_DIR/docker-compose.yml.new"
    curl -fsSL "${RAW_URL}/${ref}/install.sh" -o "$MAILBAT_DIR/install.sh.new"
}

apply_files() {
    mv "$MAILBAT_DIR/docker-compose.yml.new" "$MAILBAT_DIR/docker-compose.yml"
    mv "$MAILBAT_DIR/install.sh.new" "$MAILBAT_DIR/install.sh"
    chmod 700 "$MAILBAT_DIR/install.sh"
}

discard_files() {
    rm -f "$MAILBAT_DIR/docker-compose.yml.new" "$MAILBAT_DIR/install.sh.new"
}

volume_exists() {
    docker volume inspect "$1" >/dev/null 2>&1
}

downloaded_version_uses_mariadb() {
    grep -q 'mariadb-data' "$MAILBAT_DIR/docker-compose.yml.new"
}

write_config() {
    step "Writing the configuration"

    local app_url server_name caddy_options="" host db_password app_key
    if [ -n "$MAILBAT_DOMAIN" ]; then
        app_url="https://${MAILBAT_DOMAIN}"
        server_name="$MAILBAT_DOMAIN"
        if [ -n "${MAILBAT_EMAIL:-}" ]; then
            caddy_options="email ${MAILBAT_EMAIL}"
        fi
    else
        host="$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')"
        app_url="http://${host}"
        server_name=":80"
    fi

    db_password="$(random_string 32)"
    app_key="base64:$(head -c 32 /dev/urandom | base64)"

    cat > "$MAILBAT_DIR/.env" <<ENV
# Read by docker compose only (the image version). The application settings are in .env.production.
MAILBAT_VERSION=${MAILBAT_VERSION}
ENV

    (umask 077 && cat > "$MAILBAT_DIR/.env.production" <<ENV
# Mailbat configuration, written by the installer. After a change run:
#   cd ${MAILBAT_DIR} && docker compose up -d

APP_NAME=Mailbat
APP_ENV=production
APP_DEBUG=false
APP_LOCALE=en
LOG_CHANNEL=stderr
LOG_LEVEL=warning

# The exact public address. Unsubscribe, confirmation and tracking links are signed
# URLs tied to it; if it changes later, the links of emails already sent stop working.
APP_URL=${app_url}

# The domain Caddy serves with a Let's Encrypt certificate, or ":80" for plain HTTP.
SERVER_NAME=${server_name}
CADDY_GLOBAL_OPTIONS=${caddy_options}

# Do not change it: it also encrypts the stored passwords and keys. Back it up.
APP_KEY=${app_key}

DB_CONNECTION=mariadb
DB_HOST=db
DB_PORT=3306
DB_DATABASE=mailbat
DB_USERNAME=mailbat
DB_PASSWORD=${db_password}

MYSQL_DATABASE=mailbat
MYSQL_USER=mailbat
MYSQL_PASSWORD=${db_password}
MYSQL_RANDOM_ROOT_PASSWORD=yes

QUEUE_CONNECTION=database
SESSION_DRIVER=database
CACHE_STORE=database
FILESYSTEM_DISK=local

# A fallback only: the SMTP settings are entered in the interface.
MAIL_MAILER=smtp
ENV
    )
}

start_containers() {
    step "Downloading the Mailbat image (${MAILBAT_VERSION})"
    compose pull

    step "Starting Mailbat"
    compose up -d --remove-orphans
}

wait_for_service() {
    # wait_for_service SERVICE -> returns once the health check of the service passes.
    local service="$1" waited=0 container status
    while [ "$waited" -lt "$HEALTH_TIMEOUT_SECONDS" ]; do
        container="$(compose ps -q "$service" 2>/dev/null || true)"
        status=""
        if [ -n "$container" ]; then
            status="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{end}}' "$container" 2>/dev/null || true)"
        fi

        if [ "$status" = "healthy" ]; then
            return 0
        fi

        sleep 5
        waited=$((waited + 5))
    done

    return 1
}

wait_until_healthy() {
    step "Waiting for Mailbat to start (migrations included)"

    wait_for_service app && return 0

    fail "Mailbat did not start in $((HEALTH_TIMEOUT_SECONDS / 60)) minutes. See the output with: cd ${MAILBAT_DIR} && docker compose logs app db"
}

# ---------------------------------------------------------------------------
# Moving the data of older versions from MySQL to MariaDB
# ---------------------------------------------------------------------------

env_value() {
    # env_value KEY -> its value in .env.production, without surrounding quotes.
    grep -E "^$1=" "$MAILBAT_DIR/.env.production" | tail -n 1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'
}

dump_mysql() {
    # A temporary MySQL container reads the old volume, whichever docker-compose.yml is in place.
    step "Copying the MySQL data for the move to MariaDB"

    compose stop

    local export_container="mailbat-mysql-export" waited=0
    docker rm -f "$export_container" >/dev/null 2>&1 || true
    docker run -d --name "$export_container" -v "${MYSQL_VOLUME}:/var/lib/mysql" \
        -e MYSQL_USER="$(env_value MYSQL_USER)" -e MYSQL_PASSWORD="$(env_value MYSQL_PASSWORD)" \
        -e MYSQL_DATABASE="$(env_value MYSQL_DATABASE)" mysql:8.4 >/dev/null

    until docker exec "$export_container" mysqladmin ping -h 127.0.0.1 --silent >/dev/null 2>&1; do
        [ "$waited" -lt "$HEALTH_TIMEOUT_SECONDS" ] || fail "MySQL did not start. See: docker logs ${export_container}"
        sleep 2
        waited=$((waited + 2))
    done

    mkdir -p "$MAILBAT_DIR/backups"
    MYSQL_DUMP="$MAILBAT_DIR/backups/mysql-$(date +%Y%m%d-%H%M%S).sql"

    # The password goes in an option file, so that it is not on the command line.
    # MariaDB older than 11.4.5 does not know the MySQL 8 default collation.
    (umask 077 && docker exec "$export_container" sh -c 'printf "[client]\nuser=%s\npassword=%s\n" "$MYSQL_USER" "$MYSQL_PASSWORD" > /tmp/dump.cnf \
            && mysqldump --defaults-extra-file=/tmp/dump.cnf --single-transaction --quick --hex-blob --no-tablespaces \
                --set-gtid-purged=OFF "$MYSQL_DATABASE"; status=$?; rm -f /tmp/dump.cnf; exit $status' \
        | sed 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' > "$MYSQL_DUMP")

    docker rm -f "$export_container" >/dev/null

    grep -q 'CREATE TABLE' "$MYSQL_DUMP" || fail "The MySQL dump is empty (${MYSQL_DUMP}). Nothing was changed: start the old version again with: cd ${MAILBAT_DIR} && docker compose up -d"
}

restore_into_mariadb() {
    # Runs with the new docker-compose.yml: MariaDB starts on an empty volume and creates the database and the user.
    step "Loading the data into MariaDB"

    sed -i -E 's/^DB_CONNECTION=mysql$/DB_CONNECTION=mariadb/' "$MAILBAT_DIR/.env.production"

    compose up -d --remove-orphans db
    wait_for_service db || fail "MariaDB did not start. The MySQL data is kept in the ${MYSQL_VOLUME} volume and in ${MYSQL_DUMP}. See: cd ${MAILBAT_DIR} && docker compose logs db"

    compose exec -T db sh -c 'exec mariadb --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < "$MYSQL_DUMP" \
        || fail "The data could not be loaded into MariaDB. The MySQL data is kept in the ${MYSQL_VOLUME} volume and in ${MYSQL_DUMP}."

    touch "$MARIADB_MOVED_MARKER"
}

# ---------------------------------------------------------------------------
# Backups
# ---------------------------------------------------------------------------

prepare_backups_dir() {
    # Mounted into the containers; Docker would create it for root, whom the containers do not run as.
    mkdir -p "$BACKUPS_DIR"
    chown "$CONTAINER_UID:$CONTAINER_UID" "$BACKUPS_DIR"
    chmod 700 "$BACKUPS_DIR"
}

app_is_running() {
    [ -n "$(compose ps -q --status running app 2>/dev/null || true)" ]
}

can_back_up() {
    artisan list --raw 2>/dev/null | grep -q '^mailbat:backup '
}

backup_before_update() {
    if [ "${MAILBAT_SKIP_BACKUP:-}" = "1" ]; then
        warn "No backup is made before the update (MAILBAT_SKIP_BACKUP=1)."
        return 0
    fi
    if ! app_is_running; then
        warn "Mailbat is not running, so no backup is made before the update."
        return 0
    fi
    if ! can_back_up; then
        warn "The installed version cannot make backups yet, so none is made before this update."
        return 0
    fi

    step "Backing up the data before the update"
    artisan mailbat:backup \
        || fail "The backup failed (see above), so nothing was updated. To update without a backup: sudo MAILBAT_SKIP_BACKUP=1 bash ${MAILBAT_DIR}/install.sh update"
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
        compose exec app php artisan mailbat:create-admin "${options[@]}" < /dev/tty && ADMIN_CREATED="true"
    else
        artisan mailbat:create-admin --no-interaction "${options[@]}" && ADMIN_CREATED="true"
    fi

    if [ "$ADMIN_CREATED" != "true" ]; then
        warn "The admin could not be created. Create it in the browser with the setup address below, or later with: cd ${MAILBAT_DIR} && docker compose exec app php artisan mailbat:create-admin"
    fi
}

# ---------------------------------------------------------------------------
# Commands
# ---------------------------------------------------------------------------

run_install() {
    check_system

    if [ -e "$MAILBAT_DIR/docker-compose.yml" ]; then
        fail "Mailbat is already installed in ${MAILBAT_DIR}. To upgrade it, run: sudo bash ${MAILBAT_DIR}/install.sh update"
    fi
    if [ -e "$NATIVE_DIR/.env" ]; then
        fail "Mailbat is already installed without Docker in ${NATIVE_DIR}. Update it with: sudo bash ${NATIVE_DIR}/install-native.sh update"
    fi

    check_ports

    MAILBAT_VERSION="${REQUESTED_VERSION:-${MAILBAT_VERSION:-latest}}"

    ask MAILBAT_DOMAIN "Domain name pointing to this server (e.g. newsletter.example.com), empty to use the IP address:"
    if [ -n "$MAILBAT_DOMAIN" ]; then
        ask MAILBAT_EMAIL "Email address for Let's Encrypt notices (optional):"
    fi
    ask MAILBAT_ADMIN_EMAIL "Email address of the first admin, empty to create the admin in the browser:"

    send_ping "install_started"

    install_docker
    download_files
    apply_files
    write_config
    prepare_backups_dir
    start_containers
    wait_until_healthy
    create_admin

    send_ping "install_succeeded"

    local url
    url="$(grep '^APP_URL=' "$MAILBAT_DIR/.env.production" | cut -d= -f2-)"

    printf '\n%sMailbat is installed.%s\n\n' "$BOLD" "$RESET"
    if [ "$ADMIN_CREATED" = "true" ]; then
        printf '  Sign in at %s%s/login%s and finish the settings under System settings.\n' "$BOLD" "$url" "$RESET"
    else
        # The wizard only opens from this address: it carries the secret setup token.
        printf '  Open this address to create the first admin account (keep it secret):\n'
        printf '  %s%s%s\n' "$BOLD" "$(artisan mailbat:setup-url | grep -o 'http[^ ]*setup?token=[^ ]*' || true)" "$RESET"
        printf '  Print it again later with: cd %s && docker compose exec app php artisan mailbat:setup-url\n' "$MAILBAT_DIR"
    fi
    printf '  Configuration: %s/.env.production (it holds the APP_KEY)\n' "$MAILBAT_DIR"
    printf '  Backups:       %s (every night; copy them off this server regularly)\n' "$BACKUPS_DIR"
    printf '  Logs:          cd %s && docker compose logs -f app worker\n' "$MAILBAT_DIR"
    printf '  Update later:  sudo bash %s/install.sh update\n\n' "$MAILBAT_DIR"
    printf 'Outgoing mail is configured in the interface (Settings), not in .env.production.\n'
    if [ -n "$MAILBAT_DOMAIN" ]; then
        printf 'The certificate is requested on the first visit: the DNS record of %s must point to this server.\n' "$MAILBAT_DOMAIN"
    fi
    printf 'Make sure the firewall of your provider allows ports 80 and 443.\n'
}

run_update() {
    check_system
    [ -e "$MAILBAT_DIR/docker-compose.yml" ] || fail "No Mailbat installation found in ${MAILBAT_DIR}."

    MAILBAT_VERSION="${REQUESTED_VERSION:-$(installed_version)}"
    MAILBAT_VERSION="${MAILBAT_VERSION:-latest}"

    send_ping "update_started"

    install_docker
    backup_before_update
    download_files

    local move_to_mariadb="false"
    if volume_exists "$MARIADB_VOLUME" && ! downloaded_version_uses_mariadb; then
        discard_files
        fail "Version ${MAILBAT_VERSION} still uses MySQL, but this installation has moved to MariaDB. Going back to it is not supported."
    fi
    if volume_exists "$MYSQL_VOLUME" && [ ! -e "$MARIADB_MOVED_MARKER" ] && downloaded_version_uses_mariadb; then
        if volume_exists "$MARIADB_VOLUME"; then
            discard_files
            fail "An earlier move to MariaDB did not finish. The MySQL data is intact in the ${MYSQL_VOLUME} volume. Remove the incomplete MariaDB data, then run the update again: cd ${MAILBAT_DIR} && docker compose rm -sf db && docker volume rm ${MARIADB_VOLUME}  (if you moved the data yourself, run instead: touch ${MARIADB_MOVED_MARKER})"
        fi
        move_to_mariadb="true"
        dump_mysql
    fi

    apply_files
    set_compose_variable MAILBAT_VERSION "$MAILBAT_VERSION"
    prepare_backups_dir

    if [ "$move_to_mariadb" = "true" ]; then
        restore_into_mariadb
    fi

    start_containers
    wait_until_healthy

    if [ "$move_to_mariadb" = "true" ]; then
        info "The data has moved to MariaDB. The old MySQL data is kept until you remove it:"
        info "  docker volume rm ${MYSQL_VOLUME} && rm ${MYSQL_DUMP}"
    fi

    step "Removing the old images"
    docker image prune -f >/dev/null || true

    send_ping "update_succeeded"
    info "Mailbat is up to date (${MAILBAT_VERSION})."
}

run_restore() {
    local source="$REQUESTED_VERSION" name key_output backup_key

    check_system
    [ -e "$MAILBAT_DIR/docker-compose.yml" ] || fail "No Mailbat installation found in ${MAILBAT_DIR}. On a new server install Mailbat first, with the same domain, then restore the backup into it."
    [ -n "$source" ] || fail "Name the backup to restore: sudo bash ${MAILBAT_DIR}/install.sh restore <file>"
    app_is_running || fail "Mailbat is not running. Start it first: cd ${MAILBAT_DIR} && docker compose up -d"
    can_back_up || fail "The installed version cannot restore backups. Update it first: sudo bash ${MAILBAT_DIR}/install.sh update"

    prepare_backups_dir

    # The containers only see the backups folder: a backup from elsewhere is copied into it.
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
    chown "$CONTAINER_UID:$CONTAINER_UID" "$BACKUPS_DIR/$name"
    chmod 600 "$BACKUPS_DIR/$name"

    step "Reading the backup"
    if ! key_output="$(artisan mailbat:restore "${CONTAINER_BACKUPS_DIR}/${name}" --app-key)"; then
        printf '%s\n' "$key_output" >&2
        fail "${name} cannot be restored (see above). Nothing was changed."
    fi
    backup_key="$(printf '%s\n' "$key_output" | tail -n 1 | tr -d '\r')"

    if [ -r /dev/tty ] && [ "${MAILBAT_ASSUME_YES:-}" != "1" ]; then
        local answer=""
        read -r -p "The current data of Mailbat is replaced with the backup ${name}. Continue? [y/N] " answer < /dev/tty || true
        [[ "$answer" =~ ^[Yy]$ ]] || fail "Nothing was changed."
    fi

    step "Stopping the queue worker and the scheduler"
    compose stop worker scheduler

    # The restore backs up the current data first, still under the current APP_KEY.
    step "Restoring ${name}"
    if ! artisan mailbat:restore "${CONTAINER_BACKUPS_DIR}/${name}" --force; then
        fail "The restore failed (see above). The queue worker and the scheduler stay stopped; start them once it is fixed: cd ${MAILBAT_DIR} && docker compose start worker scheduler"
    fi

    if [ "$backup_key" != "$(env_value APP_KEY)" ]; then
        step "Switching to the APP_KEY of the backup"
        cp -p "$MAILBAT_DIR/.env.production" "$MAILBAT_DIR/.env.production.before-restore"
        sed -i -E "s|^APP_KEY=.*$|APP_KEY=${backup_key}|" "$MAILBAT_DIR/.env.production"
        info "The previous configuration is kept in ${MAILBAT_DIR}/.env.production.before-restore"
    fi

    # Recreates the containers whose configuration changed, and starts the stopped ones.
    step "Starting Mailbat"
    compose up -d --remove-orphans
    wait_until_healthy

    info "The backup ${name} was restored."
}

case "$MODE" in
    install) run_install ;;
    update) run_update ;;
    restore) run_restore ;;
    *) fail "Unknown command '${MODE}'. Use: install (default), update [version] or restore <backup>." ;;
esac
