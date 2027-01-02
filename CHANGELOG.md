# Changelog

All notable changes to Mailbat are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- An MCP server at `/mcp`, so Claude, ChatGPT and other AI apps that speak the Model Context Protocol can work with Mailbat in the name of a user. The apps sign in with OAuth 2.1 (Laravel Passport): they register themselves, the user signs in to Mailbat and allows them on a consent screen, and the tokens are renewed with refresh tokens. New dependencies: `laravel/mcp` and `laravel/passport`.
- 17 tools for the AI apps: reading the lists, subscribers, segments, campaigns and campaign statistics; adding and changing subscribers and their lists; creating a campaign draft; starting, scheduling, pausing, resuming and stopping a campaign; and deleting a subscriber (with their email address as a check). An app only sees the tools the user's role allows, the tools that send emails or delete data are marked as destructive so the apps ask before running them, and a subscriber an app puts on a list gets the *Admin* source of consent with the user and the app as its name.
- Client ID Metadata Documents (CIMD): an AI app can identify itself with the JSON description it publishes at an https address instead of registering, as Claude does by default. The consent screen shows the host that published it; an app that registered itself is marked as having named itself. The documents are fetched only from public addresses, without redirects, at most 5 KB, and cached as their `Cache-Control` allows (5 minutes to a day).
- **System settings → AI apps**: any MCP client may connect (the default), or only those whose return address starts with one of the listed addresses, by default those of Claude and ChatGPT.
- **Integrations → AI apps**: the AI apps of every user, with the user and whether the app was identified by its metadata document, and **Revoke access** for any of them. New permissions: *view AI apps* and *revoke AI apps* (the super admin role gets them).
- **Profile settings → AI apps**: the address of the MCP server with how to connect Claude and ChatGPT, and the apps the user connected, with **Revoke access**.
- `php artisan mailbat:oauth-keys` creates the OAuth keys if there are none yet. The installers, the Docker image and `composer setup` run it, on every install, update and start. It fails, with the owner of the file and the command that fixes it, when only one of the keys exists or they cannot be read.
- The scheduler deletes the expired and revoked OAuth tokens every night at 03:15 UTC (`passport:purge`).
- The access tokens of the AI apps last an hour and are renewed with refresh tokens (30 days). A new password or deleting the user revokes the access of all their AI apps, and revoking an app also cancels the codes it has not exchanged yet.
- The OAuth metadata of the MCP server is limited to 60 calls a minute per address, the client registration to 10.
- CORS on the MCP server, the client registration, the token endpoint and the OAuth metadata, for browser-based MCP clients such as the MCP Inspector. They use Bearer tokens, not cookies.

### Changed

- The campaign statistics, the creation of subscribers and campaign drafts and the start of a campaign are shared by the REST API and the MCP server, so both validate and answer the same way. `POST /api/v1/campaigns/{id}/start` now answers a campaign that is not a draft with `409` before it checks `scheduled_at` (an invalid time on such a campaign gave `422`).

### Fixed

- `install-native.sh update` creates the permissions of the new version (`PermissionSeeder`), like the Docker image does on every start: before, the roles could not be given a new permission after an update.
- On SQLite, parallel requests no longer fail with "database is locked": a write waits up to 5 seconds for another one (`DB_BUSY_TIMEOUT`). The rate limits of the API count in the database cache, so parallel API calls could fail with `500`.

## [1.0.0] - 2027-01-01

### Added

- New blocks in the block editor: **Columns** (two or three columns of image and text, stacked on phones), **Video** (a preview picture linked to the video; YouTube and Vimeo thumbnails come by themselves and can get a play button drawn on them) and **Social icons** (Facebook, Instagram, LinkedIn, X, YouTube, TikTok).
- Dynamic content: any block can be shown only to the members of a segment, or only to those outside it, decided for each recipient when the email is sent.
- Collapsible blocks in the block editor: each block can be collapsed and expanded on its own, or all at once, and a collapsed block shows a short summary of its content next to its name (the start of its text, the label of its button, the description or address of its image, its social networks…). A block with a validation error opens by itself, so the error can be seen.
- `php artisan mailbat:benchmark-seed`: fills an empty database with the data of a large installation (100 thousand subscribers and about 1.6 million deliveries by default) for performance tests. It does not run in production or on a database that has subscribers.
- `docker/benchmark.sh` and `docker-compose.benchmark.yml`: a performance test environment, the production stack built from the source on 1 CPU and 1 GB RAM, with MariaDB, a slow query log and Mailpit to catch the emails.
- `docker/benchmark.sh measure`: times the main pages, `campaigns:send-due`, `mailbat:prune`, `mailbat:backup`, a 100 thousand row import and the sending of a broadcast in the performance test environment, and writes the results with the slowest queries to `docs/benchmarks`. With `--only` it measures just the steps named; the steps other than the broadcast can be measured again without a new seed.
- Security headers on the public pages (subscription form, unsubscribe, confirmation, invitation): a `Content-Security-Policy` that lets only the application's own scripts run (and the inline ones with the nonce of the request), `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer` and `X-Content-Type-Options: nosniff`. The email in the browser gets the policy of a mail client: no scripts, forms or frames, but images, styles and fonts from anywhere.
- An `audit` workflow: `composer audit` and `npm audit` fail the build when a dependency has a known vulnerability, on every push and pull request and once a week.
- `SECURITY.md`: how to report a vulnerability privately, and which versions get security fixes.
- The README says what stays compatible within `1.x`: the REST API, the webhooks, the merge tags and the commands.
- The subscriber's own preferences page, linked as *Manage your subscription* from the footer of every campaign email and from the unsubscribe page. The subscriber chooses which of their lists they receive (unticking every list unsubscribes them, ticking one again subscribes them to it, confirmed, with the new *Preferences page* source of consent), corrects their name, downloads their data and deletes it after a confirmation step. Only their own lists that are not archived are shown.
- The merge tags `{{ unsubscribe_url }}`, `{{ preferences_url }}` and `{{ webversion_url }}` give the recipient's unsubscribe, preferences and browser links, so an own template can put them where they belong. When the content or its layout uses one, the automatic link of the same kind is left out (the `List-Unsubscribe` header stays). They lead nowhere in a preview and are empty in the public archive.
- The image library can store new images in the S3-compatible storage of the Storage tab (in a bucket of their own and behind a public address such as a CDN, if you like), under **System settings → Image library**, with a test that loads the test file from its public address like a mail client. The images already uploaded stay on the server.
- Offsite backups: an S3-compatible storage (AWS S3, Cloudflare R2, Backblaze B2, MinIO…) under **System settings → Storage**, with a connection test, and the **Offsite copy** of the Backups tab, which copies every backup into its bucket and keeps the newest 30 there. A failed copy alerts the super admins and is shown on the Backups tab; without the offsite copy, the tab warns that the backups are only on the server. New dependency: `league/flysystem-aws-s3-v3`.
- A warning on every page when the scheduler or the queue worker has not run for 5 minutes, with what to check on the server for those who may see the settings, and the number of a campaign's emails waiting in the queue on its page.
- More campaign statistics: opens and clicks hour by hour in the first 48 hours after each email was sent; unsubscriptions, bounces and complaints per email of the sequence; and the campaign beside the last 5 campaigns of its type, with their average and the difference in percentage points. The statistics API gets the hourly figures (`hourly`) and the new counts per email.
- A timeline on the subscriber's page: when they were added, joined, confirmed and left lists, unsubscribed (with the campaign, the reason and the lists), the campaign emails they got or that failed, their first opening and clicks (machines left out), bounces, complaints and transactional emails, the latest first. The campaign events link to the campaign statistics.
- More segment conditions: greater / less than for the numbers of custom fields; before, after, *within the last … days* and *more than … days ago* for their dates and for the date a subscriber was added; the subscriber's status; and *Activity*: opened or clicked in an email, or did not, within the last … days. *Opened no email* only counts those who got an email before that time, so a segment of inactive subscribers leaves out the new ones. The opens and clicks of machines do not count.
- Subscribers can be narrowed to a segment, in every status, from the list of subscribers.
- Webhook events of the campaign emails, for CRM integrations: `email.sent`, `email.failed`, `email.opened` (first opening), `email.clicked` (every click, with the link), `email.bounced` and `email.complained`, each with the campaign, the email and the subscriber. The opens and clicks of machines are not sent.
- OpenAPI description: `/api/v1/openapi.json` describes every endpoint of the API (OpenAPI 3.1) with its parameters, answers and the ability it needs, for Postman, n8n, Make or Zapier. It is public and linked from the API tokens page.
- Campaign API: list and read campaigns, create a draft with its emails (written in the call or from a template), start or schedule, pause, resume and stop it, list the segments, and read the statistics of a campaign. New abilities: `campaigns:read`, `campaigns:write`, `campaigns:send`, `stats:read`.
- Transactional API: `POST /api/v1/tx` sends a template of the library to one address with the data of the call as merge tags (nested objects as dotted tags), an optional subject, sender and up to 10 attachments, in the campaign layout and footer but without unsubscribe link or tracking. It is sent from the queue; `GET /api/v1/tx/{id}` tells whether it went out. Needs the new `tx:send` ability. The data and attachments are deleted once the email is sent; the log is kept for 30 days (System settings → Data retention).
- UTM parameters per campaign: with *Add UTM parameters to the links* on, the clicked links lead on with `utm_source`, `utm_medium` and `utm_campaign` (by default `newsletter`, `email` and the campaign name as a slug; each can be set). A UTM parameter a link already has is kept, and the statistics show the links as written.
- Complaint and bounce rates: the campaign statistics and the dashboard show the spam complaint and hard bounce rates against the limits of Gmail and Yahoo (complaints: aim for under 0.1%, limit 0.3%; hard bounces: 2% and 5%), and a campaign over the limit gets a warning on its statistics page and, while it runs, on the dashboard. Each bounce or complaint is put down to the campaign email the subscriber got last before it, within 14 days.
- Machine opens and clicks are left out of the statistics (System settings → Tracking, on by default): the clicks of link scanners (known user agents, clicks within 10 seconds of the sending, several links within 3 seconds) and the image loads of Apple Mail Privacy Protection and scanners no longer make an email opened or clicked, so the campaign statistics, the dashboard, the A/B test winner and the segments count people. The machine clicks are kept with their reason, and the campaign statistics tell how many opens and clicks were left out.
- A blocklist (Subscribers → Blocklist) of email addresses and domains, subdomains included, that never get an email and cannot subscribe: the subscription forms, the API, the subscriber form and the CSV import refuse them, and stored subscribers with a blocked address get no campaign or confirmation emails. Many entries can be pasted at once, e.g. a list of disposable email providers, with an optional reason.
- Several senders (Settings → Senders): further SMTP connections besides the default one of the system settings, each with its own optional sender address, its own per-minute and per-hour limits, a test email and an on/off switch. A campaign goes out through the default sender, a chosen one, or all active senders in turn (round-robin); when a sender reaches its limits only its campaigns wait. Confirmations and notifications stay on the default sender, and every delivery records its sender.
- Bounce processing from a mailbox, for sending through a plain SMTP server: a Return-Path address for every email, and an IMAP or POP3 mailbox (System settings → Bounces) that is checked every five minutes by `mailbat:check-bounces`. Delivery status notifications (hard, soft, full mailbox), ARF spam complaints and older Exim / qmail bounces are recorded like the webhook notifications, and their messages deleted; other messages stay in the mailbox. A **Check now** button shows the result or the error of the last check. IMAP and POP3 are spoken directly, without the PHP imap extension.
- A captcha for the subscription forms, switched on for each form, against bots that subscribe other people's addresses in bulk. It is a proof-of-work captcha in the manner of ALTCHA that runs on the installation only: the visitor's browser solves a signed SHA-256 puzzle in the background (`/captcha.js`), without a question, a cookie or an outside service, and each solution counts once. It works on embedded forms too; copy their embed code again after switching it on.
- The unsubscribe page asks why the subscriber unsubscribed (too many emails, not relevant, no longer interested, never signed up, other); answering is optional. The unsubscribe link of a campaign email carries the email, so the campaign statistics show the unsubscriptions through the campaign's emails by reason, one-click unsubscribes from mail clients included. Older links keep working, without a campaign. The unsubscriptions are part of the subscriber's data export.
- A public archive of the newsletters at `/archive`, switched on for each campaign on its edit page. It lists the sent emails of the broadcasts put in it, newest first, each on a page of its own. The emails are personalised for nobody (a merge tag shows its fallback, or nothing), with the winning subject of a subject test, and without the unsubscribe, preferences and browser links or any tracking.

### Changed

- **Breaking:** the `campaign.started` webhook sends the number of enrolled recipients as `subscribers_count` (it was `subscribers`), as the API names its counts.
- The subscriber of a webhook call always has their `lists` (the lists they are on at the time of the event). They were left out unless the lists happened to be loaded already. The data of a webhook call is only built when a webhook listens to the event.
- The API stores the email addresses in lower case, like the forms and the import, and the `email` filter finds them in any case: creating `Anna@Example.com` and then `anna@example.com` gave two subscribers on SQLite.
- `GET /api/v1/lists` answers a `per_page` over 100 with `422`, like `GET /api/v1/subscribers` (it used 100 instead).
- `campaigns:send-due` fills the queue only as far as the workers keep up (twice what they sent in the last minute, at least 1000 emails), also without sending limits, and claims and queues the recipients in batches. A broadcast to a large list no longer puts a job for every recipient into the queue in one run (161 thousand jobs took 161 seconds at 100 thousand subscribers).
- Enrolling the subscribers of a campaign (at its start, and every minute for the new ones) looks for them in ranges of their ids instead of running the whole query again for every page of 500, so a broadcast to a large list starts quickly (81 thousand recipients: 3 seconds instead of 38).
- New indexes on the deliveries let the database count the sent, opened and clicked emails from the index alone, so the dashboard and the statistics of a campaign load in under a second with 1.6 million deliveries (they took 2–3 seconds). The migration rebuilds the indexes of the deliveries table, which takes a few seconds on a large installation.
- A segment condition on a campaign ("opened", "did not open", "clicked", "did not click") looks up the campaign first, so the database finds the subscribers by the campaign's own recipients: the "did not open the last newsletter" preview takes 0.3 seconds instead of 1.8 at 100 thousand subscribers.

### Fixed

- A Markdown link whose address has a merge tag written with spaces, such as `[Shop](https://example.com/?email={{ email }})`, is a link again: the tag made the address invalid for the Markdown parser, which left the link as text.
- The default application name, when `APP_NAME` is not set, is `Mailbat` instead of `Laravel`.
- A page could fail with a call to an undefined function when it rendered a Blade component that had first been compiled while Blaze folded another component: the compiler kept the compiled path of the temporary folder. The compiled path is now worked out again when the cache path has changed.

## [0.3.1] - 2026-12-30

The release of the changes listed under 0.3.0: the `v0.3.0` tag was put on the commit of 0.2.0 and never published, so 0.3.0 has no release of its own. Update from 0.2.0 straight to 0.3.1.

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

[Unreleased]: https://github.com/mailbat/mailbat/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/mailbat/mailbat/compare/v0.3.1...v1.0.0
[0.3.1]: https://github.com/mailbat/mailbat/compare/v0.2.0...v0.3.1
[0.3.0]: https://github.com/mailbat/mailbat/compare/v0.2.0...v0.3.1
[0.2.0]: https://github.com/mailbat/mailbat/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/mailbat/mailbat/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/mailbat/mailbat/releases/tag/v0.1.0
