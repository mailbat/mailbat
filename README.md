# Mailbat

A self-hosted newsletter application: mailing lists, subscription forms (with double opt-in), campaigns and drip sequences, open and click tracking, bounce handling and roles. Built with Laravel 13, Livewire and Tailwind.

The development plan lives in [`docs/roadmap`](docs/roadmap).

## Requirements

- PHP 8.3 or newer (with `mbstring`, `intl`, `pdo` and the extension for your database)
- Composer 2
- Node.js and npm (to build the frontend)
- A database: SQLite (development), MySQL or PostgreSQL (production)

## Installation

```bash
git clone <repository url> mailbat
cd mailbat
composer setup
```

`composer setup` installs the dependencies, creates `.env` from `.env.example`, generates the `APP_KEY`, runs the migrations and builds the frontend.

With SQLite, create the database file first: `touch database/database.sqlite`.

### The first user

Registration is switched off. On the first visit the **setup wizard** (`/setup`) opens: in a few steps it creates the first admin (with the super admin role and every permission) and stores the site, mail, footer and sending settings. Nothing is saved until the last step, and once the setup is completed the wizard is no longer reachable (it answers 404). An installation that already has a user counts as set up. More users are invited from **Settings → Users**.

**For development**, the seeders create sample data and an admin (`admin@admin.com` / `admin`), which also counts as set up:

```bash
php artisan db:seed
```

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
| `DB_CONNECTION` | `mysql` or `pgsql` | Instead of SQLite. Also set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. |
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

## Running for development

```bash
composer dev
```

Starts the development processes (`php artisan dev`: web server, queue worker, Vite). For the frontend alone: `npm run dev`. If a frontend change does not show, or you get an "Unable to locate file in Vite manifest" error: `npm run build`.

Sending campaigns also needs the scheduler. During development: `php artisan schedule:work`.

Checks:

```bash
composer lint         # code style (Pint)
composer types:check  # static analysis (PHPStan)
php artisan test      # tests
composer test         # all three
```

## Deploy

The application needs three processes: the web server, a **queue worker** and a **scheduler**. Without the last two, campaigns are not sent.

### One-command install (VPS)

On a fresh Ubuntu 22.04/24.04 or Debian 12/13 server, as root:

```bash
curl -fsSL https://mailbat.dev/install.sh | sudo bash
```

The script installs nginx, PHP-FPM, MariaDB, Supervisor (queue worker), the scheduler cron entry and, when you give it a domain, a Let's Encrypt certificate. Afterwards open `https://your-domain/setup`. To upgrade later: `sudo bash /var/www/mailbat/install.sh update`.

Settings can be passed as environment variables to skip the questions: `MAILBAT_DOMAIN`, `MAILBAT_EMAIL`, `MAILBAT_REF` (branch or tag), `MAILBAT_DIR`.

**Anonymous install counter.** The installer sends a short ping at the start and at the end: a random install id, the event (started, succeeded, failed and the step), the script version, the OS and the PHP version. It never sends the domain, an email address or a password. Disable it with `MAILBAT_TELEMETRY=off`.

### Installing with Vito Deploy

If you manage your servers with [Vito Deploy](https://vitodeploy.com), you do not need the installer script. Vito sets up the server (nginx, PHP, database, Supervisor, cron), and Mailbat is a regular PHP site on it. Do not use the installer script on a Vito-managed server: both would configure nginx and PHP.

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
9. Open `https://your-domain/setup` to create the first admin.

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

### Security and operations notes

- The unsubscribe and confirmation links are signed and do not expire, so changing the `APP_KEY` invalidates the links in emails already sent.
- Behind a proxy or load balancer, configure the trusted proxies so that the consent log records the visitor's real IP address (`bootstrap/app.php` currently sets none).
- A subscriber's data can be downloaded as JSON from their edit page, and deleting a subscriber also deletes their tracking data.

## License

GNU Affero General Public License v3.0, see the [LICENSE](LICENSE) file.
