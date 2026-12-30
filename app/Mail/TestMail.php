<?php

namespace App\Mail;

use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent from the system settings page to check that the mail settings work. Never queued, so failures show at once.
 */
class TestMail extends Mailable
{
    public function __construct(public string $sentBy) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('system_settings.test_mail.mail.subject', ['site' => $this->siteName()]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.test-mail',
            with: [
                'siteName' => $this->siteName(),
                'sentAt' => now()->translatedFormat(__('formats.datetime')),
            ],
        );
    }

    private function siteName(): string
    {
        return (string) Setting::getValue(SettingField::SiteName->value, SettingField::SiteName->default());
    }
}
