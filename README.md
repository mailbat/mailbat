# Mailbat

A self-hosted newsletter application: mailing lists, subscription forms (with double opt-in), campaigns and drip sequences, open and click tracking, bounce handling and roles. Built with Laravel 13, Livewire and Tailwind.

## Requirements

- PHP 8.3 or newer (with `mbstring`, `intl`, `pdo` and the extension for your database)
- Composer 2
- Node.js and npm (to build the frontend)
- A database: MySQL (the default; MariaDB, PostgreSQL and SQLite also work)

## Installation

```bash
git clone <repository url> mailbat
cd mailbat
composer setup
```

`composer setup` installs the dependencies, creates `.env` from `.env.example`, generates the `APP_KEY`, runs the migrations and builds the frontend.

`.env.example` comes with the safe production values (`APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`). For development set `APP_ENV=local`, `APP_DEBUG=true` and `LOG_LEVEL=debug` in `.env`. Never run a public installation with `APP_ENV=local`: it also switches off the address checks of the webhooks and the strong password rules.

The default database is MySQL, so create the database and a user first, then run `cp .env.example .env` and enter them (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) **before** `composer setup`, which runs the migrations (it keeps an existing `.env`). To use SQLite instead, set `DB_CONNECTION=sqlite` and create the file: `touch database/database.sqlite`.

### The first user

Registration is switched off. The first admin (with the super admin role and every permission) is created in one of two ways:

- **In the browser, with the setup wizard.** So that nobody else can take over a new installation that is already reachable, the wizard only opens from an address with a secret token. Print it on the server with `php artisan mailbat:setup-url` (`--regenerate` replaces the token). In a few steps the wizard creates the admin and stores the site, mail, footer and sending settings. Nothing is saved until the last step, and once the setup is completed the wizard is no longer reachable (it answers 404) and the token is deleted.
- **From the command line**, without the wizard: `php artisan mailbat:create-admin` asks for the name, the email address and the password (or takes them as `--name`, `--email` and `--password`). The settings keep their defaults; change them under **System settings**. On an installation that is set up already it adds another super admin, e.g. when nobody can sign in any more; with `--initial` it does nothing there.

An installation that already has a user counts as set up. More users are invited from **Settings → Users**.

## Environment variables

`.env.example` lists every value; these are the ones to change in production:

| Variable | Value | Notes |
| --- | --- | --- |
| `APP_NAME` | `Mailbat` | Shown in the interface and in emails. |
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | Always off in production. |
| `APP_URL` | `https://newsletter.example.com` | **The exact public address.** Unsubscribe, confirmation and tracking links are signed URLs tied to this address, and emails contain it. If it changes later, the links of emails already sent stop working. |
| `APP_LOCALE` | `hu` | The language of the interface. |
| `APP_KEY` | `php artisan key:generate` | Also encrypts the stored passwords and keys, so do not change it in production. |
| `DB_CONNECTION` | `mysql` (default), `mariadb` (the Docker setup) or `pgsql` | Also set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. |
| `QUEUE_CONNECTION` | `database` or `redis` | Emails are sent and imports run in the background, so the queue has to work (see below). |
| `SESSION_DRIVER`, `CACHE_STORE` | `database` or `redis` | |
| `FILESYSTEM_DISK` | `local` | The image library uses the `public` disk (see Deploy). |
| `MAIL_*` | | A fallback only: the SMTP settings are entered in the interface. |
| `LOG_LEVEL` | `warning` or `error` | |

### Settings in the interface

The SMTP server, the sender, the sending rate limit, the footer's company details, the privacy policy link and the bounce monitoring keys are **not in `.env`**: they are stored in the database and edited on the **System settings** page. Passwords and keys are stored encrypted. An SMTP host entered there overrides the `MAIL_*` values.

Fill in before going live:

- **Mail:** the SMTP details and the sender's address and name, then send a test email. The page has an SPF, DKIM and DMARC check for the sender domain.
- **Sending:** the per-minute and per-hour limits, following your mail provider's limits.
- **Footer:** the company name and postal address shown at the bottom of every campaign email.
- **Site:** the privacy policy link. Until it is set, the subscription forms have no acceptance checkbox.
- **Bounces:** the webhook addresses are shown there; enter them at your mail provider (Amazon SES, Postmark, Mailgun or SendGrid).

## Deploy

The application needs three processes: the web server, a **queue worker** and a **scheduler**. Without the last two, campaigns are not sent.

### One-command install (VPS)

On a fresh Linux server (x86_64 or arm64), as root:

```bash
curl -fsSL https://mailbat.dev/install.sh | sudo bash
```

The script installs Docker when it is missing, writes the configuration to `/opt/mailbat` and starts the prebuilt image from the GitHub Container Registry: the web server (FrankenPHP, with an automatic Let's Encrypt certificate when you give it a domain), the queue worker, the scheduler and MariaDB 11.4. Nothing is built on the server. Ports 80 and 443 must be free: do not run it on a server that already has nginx or Apache. It asks for the email address of the first admin and creates it on the command line; leave it empty to create the admin in the browser, from the setup address the script prints at the end.

Settings can be passed as environment variables to skip the questions: `MAILBAT_DOMAIN`, `MAILBAT_EMAIL`, `MAILBAT_VERSION` (`latest`, `edge` for the main branch, `1.4` or `1.4.0`), `MAILBAT_DIR`, and for the first admin `MAILBAT_ADMIN_EMAIL`, `MAILBAT_ADMIN_NAME` and `MAILBAT_ADMIN_PASSWORD`.

To upgrade later:

```bash
sudo bash /opt/mailbat/install.sh update          # the newest image of the installed version
sudo bash /opt/mailbat/install.sh update 1.4.0    # a given version
```

Going back to an older version only works when the newer one added no migrations; restore the database backup otherwise.

Older installations ran MySQL 8.4. The first update to a version with MariaDB moves the data on its own: it stops Mailbat, dumps the MySQL database to `/opt/mailbat/backups/`, loads it into MariaDB and starts Mailbat again. The MySQL data stays in the `db-data` volume until you remove it (the installer prints the command). Going back to a version with MySQL is then refused.

The configuration is in `/opt/mailbat/.env.production` (after a change: `cd /opt/mailbat && docker compose up -d`). Back it up together with the `mariadb-data` and `storage` volumes: it holds the `APP_KEY`.

**Without Docker.** `install-native.sh` installs nginx, PHP-FPM, MariaDB, Supervisor (queue worker), the scheduler cron entry and, when you give it a domain, a Let's Encrypt certificate on a fresh Ubuntu 22.04/24.04 or Debian 12/13 server. It builds the application on the server, so it needs at least 1 GB of RAM. Settings as above, with `MAILBAT_REF` (branch or tag) instead of `MAILBAT_VERSION`; the default directory is `/var/www/mailbat`.

```bash
curl -fsSL https://mailbat.dev/install-native.sh | sudo bash
sudo bash /var/www/mailbat/install-native.sh update   # to upgrade
```

**Anonymous install counter.** The installers send a short ping at the start and at the end: a random install id, the event (started, succeeded, failed and the step), the install method, the script version, the version, the OS and the Docker or PHP version. They never send the domain, an email address or a password. Disable it with `MAILBAT_TELEMETRY=off`.

### Installing with Docker (by hand)

The installer above does these steps on its own. One image (`ghcr.io/mailbat/mailbat`) runs the web server (FrankenPHP with automatic HTTPS), the queue worker and the scheduler; MariaDB 11.4 runs in its own container, tuned to fit a small server (1 CPU, 1 GB RAM). You only need Docker with the Compose plugin on the server.

```bash
mkdir mailbat && cd mailbat
curl -fsSLO https://raw.githubusercontent.com/mailbat/mailbat/main/docker-compose.yml
curl -fsSL https://raw.githubusercontent.com/mailbat/mailbat/main/.env.docker.example -o .env.production
```

Edit `.env.production`: set `APP_URL` (the exact public `https://` address), `SERVER_NAME` (the domain, which gets a Let's Encrypt certificate on its own; its DNS record must already point to the server, and ports 80 and 443 must be open) and the database passwords (`DB_PASSWORD` and `MYSQL_PASSWORD` must be the same). Pin a version with `MAILBAT_VERSION=1.4.0` in a `.env` file next to `docker-compose.yml` (the default is `latest`). Then:

```bash
docker compose up -d
```

On start the web container runs the migrations, seeds the permissions and links the storage. To create the first admin, either set `MAILBAT_ADMIN_EMAIL`, `MAILBAT_ADMIN_NAME` and `MAILBAT_ADMIN_PASSWORD` in `.env.production` before the first start (the admin is then created, and the setup completed, on its own; remove the password afterwards), or open the setup address the container prints: `docker compose logs app`, or `docker compose exec app php artisan mailbat:setup-url`. Leave `APP_KEY` empty to have one generated on the first start and kept in the `storage` volume; it must never change afterwards.

Behind your own reverse proxy, set `SERVER_NAME=:80` and proxy to port 80 of the `app` container.

MariaDB keeps at most 128 MB of data in memory. On a server with more RAM raise it with `DB_BUFFER_POOL_SIZE=512M` in the `.env` file next to `docker-compose.yml`.

To update:

```bash
docker compose pull
docker compose up -d
```

To run an image built from the source: `docker build -t mailbat .` in the repository, then `MAILBAT_IMAGE=mailbat` in the `.env` file next to `docker-compose.yml`.

Data lives in named volumes: `mariadb-data` (database), `storage` (uploaded images and the generated key) and `caddy-data` (certificates). Back up `mariadb-data` and `storage` together.

**Moving from MySQL by hand.** Versions before MariaDB kept the database in the `db-data` volume. A new `docker-compose.yml` starts MariaDB on an empty `mariadb-data` volume, so copy the data over before you start it (`sudo bash install.sh update` does these steps on its own):

```bash
docker compose stop
# 1. With the old docker-compose.yml: dump the MySQL database.
docker compose up -d db
docker compose exec -T db sh -c 'exec mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction --no-tablespaces "$MYSQL_DATABASE"' \
    | sed 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' > mysql.sql
docker compose stop db
# 2. Download the new docker-compose.yml, set DB_CONNECTION=mariadb in .env.production, then load the dump.
docker compose up -d db   # wait until "docker compose ps" shows it healthy
docker compose exec -T db sh -c 'exec mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < mysql.sql
docker compose up -d --remove-orphans
```

**Publishing the image.** The `docker` workflow builds the image for amd64 and arm64 and pushes it to `ghcr.io/mailbat/mailbat`: a `v1.4.0` tag publishes `1.4.0`, `1.4` and `latest`, the main branch publishes `edge`. The package has to be public on GitHub, so that servers can pull it without signing in.

### Installing with Vito Deploy

If you manage your servers with [Vito Deploy](https://vitodeploy.com), you do not need the installer script. Vito sets up the server (nginx, PHP, database, Supervisor, cron), and Mailbat is a regular PHP site on it. Do not use the installer scripts on a Vito-managed server: they would configure nginx and PHP, or take ports 80 and 443.

1. **Server:** create or connect a server in Vito with PHP 8.3 or newer (with `mbstring`, `intl`, `gd`, `zip`, `bcmath` and the extension of your database), nginx and MariaDB/MySQL. Install Node.js 20 or newer on it, because the frontend is built during the deploy.
2. **Database:** create a database and a database user for Mailbat.
3. **Site:** create a PHP site with your domain, the repository `mailbat/mailbat` and the branch (or tag) you want. Issue the SSL certificate for the domain.
4. **Environment:** edit the site's `.env` as in [Environment variables](#environment-variables) (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` with the exact public `https://` address, the `DB_*` values). Generate the key once with `php artisan key:generate`.
5. **Deploy script:** use the same steps as [Updating](#updating), without `git pull`, which Vito does itself:

   ```bash
   cd $SITE_PATH
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   php artisan migrate --force
   php artisan optimize
   php artisan queue:restart
   ```

6. **First deploy:** press Deploy, then run once on the server: `php artisan db:seed --class=PermissionSeeder --force` and `php artisan storage:link`.
7. **Queue worker:** add a worker (Supervisor) with the command `php artisan queue:work --max-time=3600`, running in the site's directory.
8. **Scheduler:** add a cron job that runs every minute: `* * * * * cd /path/to/site && php artisan schedule:run >> /dev/null 2>&1`.
9. Create the first admin on the server with `php artisan mailbat:create-admin`, or print the address of the setup wizard with `php artisan mailbat:setup-url` and open it.

Check the paths and the exact names in your Vito version: they can differ from the examples above. If your site uses Vito's zero-downtime deployments, the worker and the cron job have to point to the stable site path, not to a single release directory.

### First deploy (manual)

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
cp .env.example .env     # then fill it in as in the table above
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=PermissionSeeder   # and the first admin, see above
php artisan storage:link
php artisan optimize
```

Point the web server's document root at `public/`, and make `storage/` and `bootstrap/cache/` writable by the web server's user.

### Updating

```bash
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
php artisan queue:restart
```

### Queue worker

The queue worker sends the campaign emails (`SendCampaignEmail`) and runs the CSV imports (`ImportSubscribers`). It has to run all the time, for example under Supervisor:

```ini
[program:mailbat-worker]
command=php /var/www/mailbat/artisan queue:work --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
```

After a deploy, `php artisan queue:restart` makes it pick up the new code.

### Scheduler

The `campaigns:send-due` command runs every minute, picks the emails that are due and queues them within the sending limits. It needs a single cron entry:

```cron
* * * * * cd /var/www/mailbat && php artisan schedule:run >> /dev/null 2>&1
```

### Images

The images of the image library are stored on the `public` disk and appear in emails with absolute URLs, so `php artisan storage:link` is required and `APP_URL` has to be the public address. With several servers or containers, use shared storage (S3 or R2) and configure that disk in place of `public`. Back up the uploaded images together with the database.

### Monitoring and errors

- **Logs.** Errors are written to `storage/logs/laravel-YYYY-MM-DD.log` (the last 14 days are kept; `LOG_STACK=daily`). With Docker they go to the container output instead: `docker compose logs -f app worker`.
- **Failed jobs.** A campaign email or an import that fails (for example because the SMTP server is down) is kept on the **Failed jobs** page of the Settings menu, with the error. Retry or delete jobs there once the cause is fixed. While any job has failed, a warning with a link shows on every page for users who may see the settings.
- **Alert emails.** When a job fails or the application throws an unhandled error, the super admins get an email, at most one an hour so that a broken SMTP server does not flood the inbox. The email is sent with the SMTP settings of the interface, so if those are what is broken, rely on the warning on the pages and on the logs.
- **Uptime monitoring.** `GET /up` returns `200` while the application boots, and nothing else is checked. Point an external monitor (UptimeRobot, Better Stack, Uptime Kuma, ...) at `https://your-domain/up` and have it alert you on any other answer. It shows that the site is down, which no email from the site itself can.

### Security and operations notes

- The unsubscribe and confirmation links are signed and do not expire, so changing the `APP_KEY` invalidates the links in emails already sent.
- Behind a proxy or load balancer, configure the trusted proxies so that the consent log records the visitor's real IP address (`bootstrap/app.php` currently sets none).
- A subscriber's data can be downloaded as JSON from their edit page, and deleting a subscriber also deletes their tracking data.

## License

GNU Affero General Public License v3.0, see the [LICENSE](LICENSE) file.
