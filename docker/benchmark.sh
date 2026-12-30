#!/usr/bin/env bash
#
# The performance test environment of Mailbat (docker-compose.benchmark.yml): the production stack on 1 CPU and
# 1 GB RAM, with MariaDB and a Mailpit that catches the emails. Run it from the root of the repository:
#
#   docker/benchmark.sh up                 build the image from the source and start (http://localhost:8000)
#   docker/benchmark.sh seed [options]     empty the database and fill it with mailbat:benchmark-seed, e.g.
#                                          --subscribers=1000000; the worker and the scheduler stay stopped
#   docker/benchmark.sh measure [options]  measure the pages, the commands, an import and the sending of a
#                                          broadcast; the result goes to docs/benchmarks (see benchmark-measure.php).
#                                          It changes the data: seed again before the next measurement
#   docker/benchmark.sh workers on|off     start or stop the queue worker and the scheduler
#   docker/benchmark.sh artisan <command>  run an artisan command in the app container, e.g. campaigns:send-due
#   docker/benchmark.sh slow [reset]       the slowest queries (over 200 ms) since the start, or forget them
#   docker/benchmark.sh stats              CPU and memory use of the containers
#   docker/benchmark.sh down               stop and delete everything, the data too
#
# Sign in as admin@admin.com with the password admin. The emails are at http://localhost:8025.
# The seeding runs on the host (it needs the dev dependencies, which the production image leaves out), so it needs
# PHP with pdo_mysql and `composer install` done here.

set -Eeuo pipefail

cd "$(dirname "$0")/.."

compose() {
    docker compose -p mailbat-benchmark -f docker-compose.yml -f docker-compose.benchmark.yml "$@"
}

env_value() {
    sed -n "s/^$1=//p" docker/benchmark.env
}

db_root() {
    compose exec -T db mariadb -uroot -p"$(env_value MARIADB_ROOT_PASSWORD)" "$@"
}

enable_slow_log() {
    db_root -e "SET GLOBAL log_output = 'TABLE', long_query_time = 0.2, slow_query_log = 1;"
}

command="${1:-}"
shift || true

case "$command" in
    up)
        compose up -d --build --wait
        enable_slow_log
        echo "Mailbat: http://localhost:8000  Mailpit: http://localhost:8025"
        ;;

    seed)
        compose stop worker scheduler
        DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=33306 \
            DB_DATABASE="$(env_value DB_DATABASE)" DB_USERNAME="$(env_value DB_USERNAME)" DB_PASSWORD="$(env_value DB_PASSWORD)" \
            APP_ENV=local APP_KEY="$(env_value APP_KEY)" CACHE_STORE=array \
            sh -c 'php artisan migrate:fresh --force && php -d memory_limit=-1 artisan mailbat:benchmark-seed "$@"' sh "$@"
        echo "The worker and the scheduler are stopped: docker/benchmark.sh workers on"
        ;;

    measure)
        php docker/benchmark-measure.php "$@"
        ;;

    workers)
        case "${1:-}" in
            on) compose start worker scheduler ;;
            off) compose stop worker scheduler ;;
            *) echo "Usage: docker/benchmark.sh workers on|off" >&2; exit 1 ;;
        esac
        ;;

    artisan)
        compose exec app php artisan "$@"
        ;;

    slow)
        if [ "${1:-}" = "reset" ]; then
            db_root -e "SET GLOBAL slow_query_log = 0; TRUNCATE mysql.slow_log; SET GLOBAL slow_query_log = 1;"
        else
            db_root --table -e "SELECT start_time, ROUND(TIME_TO_SEC(query_time), 2) AS seconds, rows_examined, LEFT(REPLACE(sql_text, '\n', ' '), 300) AS query FROM mysql.slow_log ORDER BY query_time DESC LIMIT 25;"
        fi
        ;;

    stats)
        docker stats --no-stream $(compose ps -q)
        ;;

    down)
        compose down --volumes --remove-orphans
        ;;

    *)
        sed -n '3,20p' "$0" | sed 's/^# \{0,1\}//'
        exit 1
        ;;
esac
