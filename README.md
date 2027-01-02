<picture>
  <source media="(prefers-color-scheme: dark)" srcset="public/img/m-mailbat-logo-light.png">
  <img alt="Mailbat" src="public/img/m-mailbat-logo-dark.png" width="240">
</picture>

# Mailbat

A self-hosted newsletter application: mailing lists, subscription forms (with double opt-in), campaigns and drip sequences, open and click tracking, bounce handling and roles. Built with Laravel 13, Livewire and Tailwind.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dashboard-dark.png">
  <img alt="The Mailbat dashboard" src="docs/images/dashboard-light.png">
</picture>

## Documentation

The full documentation is at [mailbat.dev/docs](https://mailbat.dev/docs/1.x/getting-started/introduction).

## Installation

Both installers run on a fresh Linux server, as root. They ask for the domain (which gets a Let's Encrypt certificate), an email address for the certificate and the first admin's details. Ports 80 and 443 must be free: do not run them on a server that already has nginx or Apache.

### With Docker (recommended)

On any Linux server (x86_64 or arm64):

```bash
curl -fsSL https://mailbat.dev/install.sh | sudo bash
```

The script installs Docker when it is missing, writes the configuration to `/opt/mailbat` and starts the prebuilt image: the web server (FrankenPHP), the queue worker, the scheduler and MariaDB. Nothing is built on the server.

To upgrade:

```bash
sudo bash /opt/mailbat/install.sh update          # the newest image of the installed version
sudo bash /opt/mailbat/install.sh update 1.4.0    # a given version
```

The configuration is in `/opt/mailbat/.env.production`, and the backups are in `/opt/mailbat/backups` (see [Backups](#backups)).

### Without Docker (native)

On Ubuntu 22.04/24.04 or Debian 12/13, with at least 1 GB of RAM:

```bash
curl -fsSL https://mailbat.dev/install-native.sh | sudo bash
```

The script installs nginx, PHP-FPM, MariaDB, Supervisor (queue worker) and the scheduler cron entry, then builds the application in `/var/www/mailbat`.

To upgrade:

```bash
sudo bash /var/www/mailbat/install-native.sh update
```

### Options

Environment variables skip the matching questions:

| Variable | Meaning |
| --- | --- |
| `MAILBAT_DOMAIN` | Public domain, e.g. `newsletter.example.com` |
| `MAILBAT_EMAIL` | Email for Let's Encrypt expiry notices |
| `MAILBAT_VERSION` | Docker only: `latest` (default), `edge`, `1.4` or `1.4.0` |
| `MAILBAT_REF` | Native only: git branch or tag (default: `main`) |
| `MAILBAT_DIR` | Install directory |
| `MAILBAT_ADMIN_EMAIL`, `MAILBAT_ADMIN_NAME`, `MAILBAT_ADMIN_PASSWORD` | The first admin; leave the email empty to create it in the browser |
| `MAILBAT_TELEMETRY` | `off` disables the anonymous install counter (it never sends the domain, an email address or a password) |

If no admin was created, open the setup address the installer prints at the end (or print it again with `php artisan mailbat:setup-url`). The SMTP server, sender, sending limits and footer are set in the interface, under **System settings**.

### Backups

Every night at 02:30 UTC, and before every update, Mailbat saves the database, the uploaded images and the `APP_KEY` into one file: `/opt/mailbat/backups` with Docker, `/var/www/mailbat/storage/backups` without it. The last 7 are kept; both can be changed under **System settings → Backups**. Make one by hand with `php artisan mailbat:backup` (with Docker: `cd /opt/mailbat && docker compose exec app php artisan mailbat:backup`).

The backups stay on the server unless you switch on the **offsite copy**: fill in an S3-compatible storage (AWS S3, Cloudflare R2, Backblaze B2, MinIO…) under **System settings → Storage**, and every backup is also copied to its bucket. Otherwise copy them somewhere else regularly (e.g. with `rsync` or the snapshots of your provider). They hold the `APP_KEY`, which decrypts the stored SMTP password: keep them as safe as the server.

To restore one, also on a new server installed with the same domain:

```bash
sudo bash /opt/mailbat/install.sh restore /root/mailbat-2026-12-28-023000.zip               # with Docker
sudo bash /var/www/mailbat/install-native.sh restore /root/mailbat-2026-12-28-023000.zip    # without Docker
```

The data before the restore is backed up first, and the `APP_KEY` of the backup is put into the configuration. A backup made by a newer version of Mailbat is refused: update first. Set `MAILBAT_SKIP_BACKUP=1` to update without a backup.

### AI apps (MCP)

Claude, ChatGPT and other MCP clients can connect to `https://<your domain>/mcp` and work with Mailbat in the name of a user, with the permissions of their role (OAuth 2.1 sign-in through the Mailbat login page). The address and the connected apps are under **Profile settings → AI apps**. The installation must be reachable from the internet over HTTPS. Both installers and the Docker image create the OAuth keys (`php artisan mailbat:oauth-keys`); on another host run that command once. See the [MCP documentation](docs/app/user-documentation.md#21-integrations-ai-apps-mcp).

## Compatibility

Mailbat follows [Semantic Versioning](https://semver.org). Within a major version (`1.x`), an update does not break what other systems and scripts rely on:

- **The REST API** (`/api/v1`): its endpoints, parameters, abilities, status codes and the fields of its answers (see the [API documentation](docs/app/user-documentation.md#19-integrations-rest-api)).
- **The webhooks:** the event names, the body of the call (`id`, `event`, `created_at`, `data`) with the `data` of each event, the headers and the signature (see the [webhook documentation](docs/app/user-documentation.md#20-integrations-outgoing-webhooks)).
- **The merge tags** of the emails: the built-in tags, the fallback syntax (`{{ first_name|Dear reader }}`) and the tags of the custom fields.
- **The commands:** `php artisan mailbat:backup`, `mailbat:restore`, `mailbat:create-admin`, `mailbat:setup-url`, `mailbat:oauth-keys`, `mailbat:prune` and `campaigns:send-due`, with their options, and the commands and options of `install.sh` and `install-native.sh`.

What may still come in a minor version, so integrations should allow for it:

- new endpoints, optional parameters, fields in the answers and in the webhook `data`, and new abilities,
- new webhook events (a webhook receives only the events it subscribed to),
- new built-in merge tags (their keys cannot be taken by custom fields, see the documentation),
- new commands and options.

The `message` of an error answer is text for people, in the language of the installation: rely on the status code and the keys of `errors` instead. The interface, the database and the PHP classes are not part of the promise; `mailbat:benchmark-seed` is a development tool.

A change that breaks any of the above waits for the next major version (`2.0`), and the [changelog](CHANGELOG.md) lists it.

## License

GNU Affero General Public License v3.0, see the [LICENSE](LICENSE) file.
