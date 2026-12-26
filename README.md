<picture>
  <source media="(prefers-color-scheme: dark)" srcset="public/images/m-mailbat-logo-light.png">
  <img alt="Mailbat" src="public/images/m-mailbat-logo-dark.png" width="240">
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

The configuration is in `/opt/mailbat/.env.production`. Back it up together with the `mariadb-data` and `storage` volumes: it holds the `APP_KEY`.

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

## License

GNU Affero General Public License v3.0, see the [LICENSE](LICENSE) file.
