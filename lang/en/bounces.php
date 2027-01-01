<?php

return [
    'types' => [
        'hard' => 'Hard',
        'soft' => 'Soft',
        'complaint' => 'Spam complaint',
    ],
    'mailbox' => [
        'provider' => 'Bounce mailbox',
        'heading' => 'Bounce mailbox',
        'description' => 'If you send through a plain SMTP server, the bounces come back as emails. Set the Return-Path address above to a mailbox, and the IMAP or POP3 access to it: the bounces and spam complaints in it are recorded and the messages deleted. Other messages stay in the mailbox.',
        'not_configured' => 'No mailbox is set up: choose IMAP or POP3 above and enter the server and the username.',
        'never' => 'The mailbox has not been checked yet.',
        'last_check' => 'Last checked :date: :messages messages read, :bounces bounces and complaints recorded.',
        'last_error' => 'The check failed: :error',
        'schedule' => 'Checked every five minutes.',
        'check_now' => 'Check now',
        'checked' => 'The mailbox was checked: :messages messages read, :bounces bounces and complaints recorded.',
        'failed' => 'The mailbox could not be checked. See the error on the Bounce mailbox card.',
    ],
    'webhooks' => [
        'heading' => 'Webhook addresses',
        'description' => 'Enter the matching address at your sending provider so that it reports bounced emails and spam complaints. The addresses contain a secret token: do not share them.',
        'url' => ':provider webhook address',
        'copy' => 'Copy',
        'copied' => 'Copied!',
        'setup' => [
            'ses' => 'SNS topic: Bounce and Complaint notifications, an HTTPS subscription to this address, with “Raw message delivery” turned off. We confirm the subscription automatically.',
            'postmark' => 'Server → Webhooks → Add webhook: Bounce and Spam Complaint events.',
            'mailgun' => 'Sending → Webhooks: Permanent failure, Temporary failure and Spam complaints events.',
            'sendgrid' => 'Settings → Mail Settings → Event Webhook: Bounced, Dropped and Spam Reports events.',
        ],
        'rules' => 'Hard bounce → undeliverable; :limit soft bounces in a row (without an open) → undeliverable; spam complaint → unsubscribed.',
        'regenerate' => 'New token',
        'regenerate_heading' => 'Generate a new token?',
        'regenerate_message' => 'The current webhook addresses stop working immediately, so you will have to update them at every provider.',
        'regenerated' => 'New webhook addresses were generated. Update them at your providers.',
    ],
    'history' => [
        'heading' => 'Bounces',
        'description' => 'The bounces and spam complaints reported by the sending providers.',
        'soft_count' => 'Soft bounces without an open: :count / :limit',
        'columns' => [
            'occurred_at' => 'Time',
            'type' => 'Type',
            'provider' => 'Provider',
            'reason' => 'Reason',
        ],
    ],
];
