<?php

namespace App\Mail;

use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Asks a subscriber put on a double opt-in list to confirm the subscription. Queued, and only dispatched once the
 * surrounding database transaction (if any) has been committed.
 */
class SubscriptionConfirmationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * How long the confirmation link works.
     */
    public const int LINK_LIFETIME_IN_DAYS = 7;

    public function __construct(public Subscriber $subscriber, public MailingList $mailingList)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('subscriptions.mail.subject', ['list' => $this->mailingList->name]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.subscription-confirmation',
            with: [
                'confirmationUrl' => self::confirmationUrl($this->subscriber, $this->mailingList),
                'linkLifetimeInDays' => self::LINK_LIFETIME_IN_DAYS,
            ],
        );
    }

    /**
     * The signed link to the confirmation page; it expires after LINK_LIFETIME_IN_DAYS days.
     */
    public static function confirmationUrl(Subscriber $subscriber, MailingList $mailingList): string
    {
        return URL::temporarySignedRoute(
            'subscriptions.confirm',
            now()->addDays(self::LINK_LIFETIME_IN_DAYS),
            ['subscriber' => $subscriber, 'mailingList' => $mailingList],
        );
    }
}
