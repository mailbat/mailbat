#!/usr/bin/env bash
#
# Mailbat installer for a fresh Linux VPS, with Docker.
#
#   curl -fsSL https://mailbat.dev/install.sh | sudo bash
#
# Installs Docker (when it is missing), writes the configuration to /opt/mailbat
# and starts the prebuilt Mailbat image: the web server (FrankenPHP, with an
# automatic Let's Encrypt certificate when a domain is given), the queue worker,
# the scheduler and MySQL. Nothing is built on the server.
#
# Upgrade, or move to a given version (also back to an older one):
#
#   sudo bash /opt/mailbat/install.sh update            # the newest image of the installed version tag
#   sudo bash /opt/mailbat/install.sh update 1.4.0      # a given version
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
        warn "Less than 1 GB of RAM: MySQL may run out of memory. Add swap if it does."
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

    mv "$MAILBAT_DIR/docker-compose.yml.new" "$MAILBAT_DIR/docker-compose.yml"
    mv "$MAILBAT_DIR/install.sh.new" "$MAILBAT_DIR/install.sh"
    chmod 700 "$MAILBAT_DIR/install.sh"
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

DB_CONNECTION=mysql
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

wait_until_healthy() {
    step "Waiting for Mailbat to start (migrations included)"

    local waited=0 container status
    while [ "$waited" -lt "$HEALTH_TIMEOUT_SECONDS" ]; do
        container="$(compose ps -q app 2>/dev/null || true)"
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

    fail "Mailbat did not start in $((HEALTH_TIMEOUT_SECONDS / 60)) minutes. See the output with: cd ${MAILBAT_DIR} && docker compose logs app db"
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
    write_config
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
    printf '  Configuration: %s/.env.production (back it up: it holds the APP_KEY)\n' "$MAILBAT_DIR"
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
    download_files
    set_compose_variable MAILBAT_VERSION "$MAILBAT_VERSION"
    start_containers
    wait_until_healthy

    step "Removing the old images"
    docker image prune -f >/dev/null || true

    send_ping "update_succeeded"
    info "Mailbat is up to date (${MAILBAT_VERSION})."
}

case "$MODE" in
    install) run_install ;;
    update) run_update ;;
    *) fail "Unknown command '${MODE}'. Use: install (default) or update [version]." ;;
esac
