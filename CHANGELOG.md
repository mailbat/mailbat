# Changelog

All notable changes to Mailbat are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `php artisan mailbat:benchmark-seed`: fills an empty database with the data of a large installation (100 thousand subscribers and about 1.6 million deliveries by default) for performance tests. It does not run in production or on a database that has subscribers.
- `docker/benchmark.sh` and `docker-compose.benchmark.yml`: a performance test environment, the production stack built from the source on 1 CPU and 1 GB RAM, with MariaDB, a slow query log and Mailpit to catch the emails.
- `docker/benchmark.sh measure`: times the main pages, `campaigns:send-due`, `mailbat:prune`, `mailbat:backup`, a 100 thousand row import and the sending of a broadcast in the performance test environment, and writes the results with the slowest queries to `docs/benchmarks`.

## [0.3.0] - 2026-12-30

### Added

- Daily database backups with a restore process, related commands and settings.
- Data retention settings for logs, with a pruning command.
- A `sending` status for campaign deliveries.
- The release version at the bottom of the sidebar, linked to its GitHub release (set in `config/app.php`).
- A heart button in the app header that opens the sponsors page of mailbat.dev.
- A "View in browser" link at the top of campaign emails, which opens the recipient's email on a signed web page.
- Dashboard screenshots and responsive logo images in the README.

### Changed

- Updated Composer dependencies.
- Campaign tests use translated strings.
- CI runs the database backup tests on SQLite.
- Dates follow the language of the interface (for example `Dec 18, 2026` in English, `2026. 12. 18.` in Hungarian); the formats are in `lang/*/formats.php`.
- The page navigation progress bar uses the accent color, set in the published Livewire config.

## [0.2.0] - 2026-12-24

### Changed

- The database moved from MySQL to MariaDB in the Docker setup and the installer.

## [0.1.1] - 2026-12-24

### Fixed

- The public storage link is created in the Dockerfile instead of at container startup.
- CI uses SQLite for database tests.

## [0.1.0] - 2026-12-24

The first public release.

### Added

- Subscribers, mailing lists, segments and custom fields, with bulk actions, CSV import (in time-budgeted runs for large files) and CSV export.
- Subscription forms with embedding, custom fields, double opt-in, privacy policy consent and consent tracking.
- Campaigns and email sequences: block, HTML and plain text formats, email layouts and reusable blocks, merge tags, test emails, scheduling with time zones, A/B testing of subjects, duplication and deletion.
- Open and click tracking, unsubscribe handling and bounce handling through mail provider webhooks.
- A dashboard with subscriber, campaign and engagement statistics.
- Sender domain checks (SPF, DKIM and DMARC) and sending limits.
- An image library.
- Users, roles and permissions, a protected super admin role and email invitations.
- API tokens, webhooks (restricted to public addresses) and an API reference.
- System settings, failed queue job monitoring and alerts.
- A first-run setup wizard, a command line admin creation and setup tokens.
- English and Hungarian interface, selectable per user.
- Docker and native (Ubuntu and Debian) one-command installers, with an anonymous install ping (`MAILBAT_TELEMETRY=off` turns it off).
- Subscriber data export and deletion for privacy requests.
- A demo data seeder.

[Unreleased]: https://github.com/mailbat/mailbat/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/mailbat/mailbat/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/mailbat/mailbat/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/mailbat/mailbat/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/mailbat/mailbat/releases/tag/v0.1.0
