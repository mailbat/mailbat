<?php

return [
    'meta' => [
        'title' => 'System settings',
    ],
    'heading' => 'System settings',
    'subheading' => 'Settings that apply to the application as a whole.',
    'groups' => [
        'site' => [
            'label' => 'Site',
            'description' => 'The basic details of the site.',
        ],
        'mail' => [
            'label' => 'Mail',
            'description' => 'The details of the SMTP server used to send emails.',
        ],
        'footer' => [
            'label' => 'Footer',
            'description' => 'The sender\'s company details and postal address, shown at the bottom of every campaign email next to the unsubscribe link. For commercial email, the law (GDPR, CAN-SPAM) requires the sender to be identified and a postal address to be given. If left empty, nothing is shown.',
        ],
        'sending' => [
            'label' => 'Sending',
            'description' => 'An upper limit on the sending speed of campaign emails, so that your mail provider does not block you on a large send. If left empty, there is no limit. Emails over the limit are not lost: they go out in the following minutes, the longest overdue first.',
        ],
        'tracking' => [
            'label' => 'Tracking',
            'description' => 'Open tracking is an invisible image at the bottom of the email, whose loading tells that it was opened. Apple Mail Privacy Protection (MPP) preloads these images, so the open data is skewed, and it is sensitive from a privacy point of view too. When switched off, no email carries a tracking image, and click tracking keeps working.',
        ],
        'bounces' => [
            'label' => 'Bounces',
            'description' => 'The bounces and spam complaints arrive from your sending provider\'s webhook, or from a bounce mailbox if you send through a plain SMTP server. Mailgun and SendGrid sign their notifications; if you enter their key, only signed notifications are accepted. Without it, the secret token of the webhook address protects it.',
        ],
        'retention' => [
            'label' => 'Data retention',
            'description' => 'Old log records are deleted every night, so the database does not grow without limit. Enter the number of days to keep them; leave a field empty to keep those records forever. Campaign statistics (sent, opened, clicked, top links) are never deleted.',
        ],
        'backups' => [
            'label' => 'Backups',
            'description' => 'Every night at 02:30 UTC the database, the uploaded images and the APP_KEY are saved into one file, and the installers make one before every update too. The backups are on this server; with the offsite copy on, each is also copied to the S3-compatible storage of the Storage tab, so they survive the loss of the server. They hold the APP_KEY, which decrypts the stored SMTP password: keep them as safe as the server.',
        ],
        'storage' => [
            'label' => 'Storage',
            'description' => 'An S3-compatible storage (AWS S3, Cloudflare R2, Backblaze B2, MinIO, Hetzner and the like) for the offsite copies of the backups. Create a private bucket and a key that may only use that bucket.',
        ],
    ],
    'fields' => [
        'site' => [
            'name' => ['label' => 'Site name'],
            'url' => ['label' => 'Site address (URL)'],
            'contact_email' => ['label' => 'Contact email address'],
            'timezone' => ['label' => 'Timezone', 'help' => 'The timezone in which you enter and see the scheduled start of campaigns. The application stores the times in UTC.'],
            'privacy_policy_url' => ['label' => 'Privacy policy link', 'help' => 'Shown on the subscription, confirmation and unsubscribe pages, and on embedded forms. If left empty, there is no link.'],
        ],
        'mail' => [
            'host' => ['label' => 'SMTP server', 'help' => 'e.g. smtp.example.com'],
            'port' => ['label' => 'Port'],
            'encryption' => ['label' => 'Encryption'],
            'username' => ['label' => 'Username'],
            'password' => ['label' => 'Password'],
            'from_address' => ['label' => 'Sender email address'],
            'from_name' => ['label' => 'Sender name'],
        ],
        'footer' => [
            'company_name' => ['label' => 'Company name', 'help' => 'e.g. Example Ltd.'],
            'address' => ['label' => 'Postal address', 'help' => 'You can use several lines, e.g. postal code and city, then street and number.'],
            'details' => ['label' => 'Further company details', 'help' => 'e.g. registration number, tax number, registered office. Shown line by line.'],
        ],
        'sending' => [
            'per_minute' => ['label' => 'At most this many emails per minute', 'help' => 'e.g. 60'],
            'per_hour' => ['label' => 'At most this many emails per hour', 'help' => 'Based on your provider\'s hourly or daily limit, e.g. 1000'],
        ],
        'tracking' => [
            'opens' => ['label' => 'Open tracking', 'help' => 'When off, the open statistics stay empty, and segment conditions based on opening cannot be relied on.'],
            'machine_filter' => ['label' => 'Leave out machine opens and clicks', 'help' => 'The security scanners of company mail servers click every link seconds after an email arrives, and Apple Mail Privacy Protection loads every image in advance. When on, these are recognized (known scanners, clicks within seconds of sending, several links at once, Apple\'s image servers) and left out of the open and click statistics, the A/B tests and the segments; the campaign statistics show how many were left out.'],
        ],
        'bounces' => [
            'mailgun_signing_key' => ['label' => 'Mailgun – HTTP webhook signing key', 'help' => 'Mailgun: Sending → Webhooks → HTTP webhook signing key.'],
            'sendgrid_verification_key' => ['label' => 'SendGrid – Verification key', 'help' => 'SendGrid: Settings → Mail Settings → Event Webhook → Signed Event Webhook (the public key).'],
            'return_path' => ['label' => 'Return-Path address', 'help' => 'The envelope sender of every email: mail servers send their bounces to this address, e.g. bounces@example.com. Use a domain your SPF record covers. Leave it empty to use the sender address.'],
            'mailbox_protocol' => ['label' => 'Bounce mailbox'],
            'mailbox_host' => ['label' => 'Mailbox server', 'help' => 'e.g. imap.example.com'],
            'mailbox_port' => ['label' => 'Mailbox port', 'help' => 'Leave it empty for the usual port: IMAP 993 (SSL) or 143, POP3 995 (SSL) or 110.'],
            'mailbox_encryption' => ['label' => 'Mailbox encryption'],
            'mailbox_username' => ['label' => 'Mailbox username'],
            'mailbox_password' => ['label' => 'Mailbox password'],
        ],
        'retention' => [
            'webhook_deliveries' => ['label' => 'Webhook log (days)', 'help' => 'The finished calls of the outgoing webhooks. Calls still waiting to be retried are kept.'],
            'bounce_events' => ['label' => 'Bounce events (days)', 'help' => 'The bounce and complaint notifications of the mail providers. The status of the subscribers does not change when they are deleted.'],
            'subscriber_imports' => ['label' => 'Import history (days)', 'help' => 'Finished and failed CSV imports, counted from when they finished. The imported subscribers stay.'],
            'transactional_messages' => ['label' => 'Transactional emails (days)', 'help' => 'The log of the emails sent through the transactional API. Their data and attachments are deleted as soon as they are sent.'],
            'failed_jobs' => ['label' => 'Failed jobs (days)', 'help' => 'Failed background jobs. After deletion they can no longer be retried.'],
        ],
        'backups' => [
            'daily' => ['label' => 'Daily backup'],
            'keep' => ['label' => 'Backups to keep', 'help' => 'After each backup, the older ones over this number are deleted.'],
            'offsite' => ['label' => 'Offsite copy', 'help' => 'Copy every backup to the S3-compatible storage of the Storage tab.'],
            'offsite_keep' => ['label' => 'Offsite backups to keep', 'help' => 'After each copy, the older ones in the storage over this number are deleted.'],
        ],
        'storage' => [
            'endpoint' => ['label' => 'Endpoint', 'help' => 'Empty for AWS S3. e.g. https://<account id>.r2.cloudflarestorage.com, https://s3.eu-central-003.backblazeb2.com or https://minio.example.com'],
            'region' => ['label' => 'Region', 'help' => 'e.g. eu-central-1; auto for Cloudflare R2.'],
            'bucket' => ['label' => 'Bucket'],
            'prefix' => ['label' => 'Folder in the bucket', 'help' => 'Optional, e.g. mailbat. The backups go into its backups folder.'],
            'access_key' => ['label' => 'Access key ID'],
            'secret_key' => ['label' => 'Secret access key'],
            'path_style' => ['label' => 'Path-style addresses', 'help' => 'On for MinIO and most self-hosted storages; off for AWS, R2 and B2.'],
        ],
    ],
    'offsite' => [
        'heading' => 'Offsite copy',
        'description' => 'Every backup is copied to the S3-compatible storage right after it is made; the newest :keep are kept there. To restore one, download it into storage/backups and run php artisan mailbat:restore.',
        'never' => 'No backup has been copied yet. The next one will be, tonight or at the next update.',
        'last_upload' => 'Last copied: :name, at :date.',
        'last_failed' => 'The copy of :name failed at :date: :error',
        'warning' => 'The backups are only on this server, on the same disk as the data: if the server is lost, they are lost with it. Set up an S3-compatible storage on the Storage tab and switch on the offsite copy, or copy the backups elsewhere regularly yourself (e.g. with rsync or rclone).',
        'not_configured' => 'The bucket, the access key ID and the secret access key must be filled in and saved.',
        'check_heading' => 'Connection',
        'check_description' => 'Writes a small test file into the backups folder of the storage, reads it back and deletes it, with the settings saved.',
        'check' => 'Test the connection',
        'check_succeeded' => 'The storage works.',
        'check_failed' => 'The storage could not be used: :error',
    ],
    'options' => [
        'enabled' => 'On',
        'disabled' => 'Off',
        'none' => 'None',
    ],
    'logo' => [
        'heading' => 'Logo',
        'description' => 'The logo used in the emails. In layouts, templates and emails it is the {{ logo }} variable, just like e.g. {{ first_name }}.',
        'variants' => [
            'light' => [
                'label' => 'Light mode',
                'description' => 'Shown on light backgrounds; this is the default logo of the emails.',
            ],
            'dark' => [
                'label' => 'Dark mode',
                'description' => 'In mail clients that ask for dark mode. Without one the light logo is shown instead.',
            ],
        ],
        'none' => 'Not uploaded',
        'upload' => 'Upload',
        'replace' => 'Replace',
        'remove' => 'Remove',
        'uploading' => 'Uploading…',
        'tag_help' => 'Variable:',
        'usage_help' => 'The variable gives the address of the logo, e.g. <img src="{{ logo }}">; in an image block of the block editor the "Logo" button puts it in. Format: :types, at most :size MB.',
        'messages' => [
            'uploaded' => 'Logo uploaded.',
            'removed' => 'Logo removed.',
        ],
    ],

    'secret' => [
        'placeholder_set' => 'Set – leave empty to keep it unchanged',
        'placeholder_unset' => 'Not set',
        'clear' => 'Delete',
        'cleared' => 'Deleted on save',
        'undo' => 'Cancel',
    ],
    'test_mail' => [
        'heading' => 'Test email',
        'description' => 'Send a test email to check the mail settings. The email goes out with the saved settings, so save your changes first.',
        'recipient' => 'Recipient',
        'send' => 'Send test email',
        'sending' => 'Sending…',
        'sent' => 'The test email was sent to :email',
        'failed' => 'The email could not be sent: :error',
        'mail' => [
            'subject' => 'Test email – :site',
            'heading' => 'Sending email works!',
            'body' => 'This email was sent from the system settings of :site to check the mail settings. If you received it, everything is fine.',
            'details' => 'Sent by: :user, :time',
        ],
    ],
    'backups' => [
        'heading' => 'Backups on this server',
        'description' => 'The files are in the backups folder of the installation: /opt/mailbat/backups with Docker, storage/backups otherwise.',
        'columns' => ['name' => 'File', 'created_at' => 'Made at', 'size' => 'Size'],
        'empty' => 'There is no backup yet. The first one is made tonight, or run: php artisan mailbat:backup',
        'restore_help' => 'To restore one, run on the server: sudo bash /opt/mailbat/install.sh restore <file> (Docker) or sudo bash /var/www/mailbat/install-native.sh restore <file>. The current data is backed up first.',
    ],
    'save' => 'Save',
    'saved' => 'The settings were saved.',
    'read_only' => 'You can only view the settings; you do not have permission to change them.',
];
