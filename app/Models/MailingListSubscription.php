<?php

namespace App\Models;

use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmationMail;
use App\Observers\MailingListSubscriptionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A subscriber's membership of a mailing list. Being a model (used by both sides of the relation), attaching
 * a subscriber fires model events, which MailingListSubscriptionObserver reacts to.
 *
 * @property int $id
 * @property int $mailing_list_id
 * @property int $subscriber_id
 * @property ConsentSource|null $source where the consent came from; null for memberships from before it was recorded
 * @property string|null $source_name the form, file or user the consent came through
 * @property string|null $ip_address the address the subscription was made from
 * @property bool $requires_confirmation whether the list's mail waits for the subscriber's confirmation (double opt-in)
 * @property Carbon|null $confirmed_at when the subscriber confirmed the address (double opt-in)
 * @property string|null $confirmed_ip_address the address the confirmation was made from
 * @property Carbon|null $unsubscribed_at when the subscriber unsubscribed; the list sends them no mail until they sign up for it again
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy(MailingListSubscriptionObserver::class)]
class MailingListSubscription extends Pivot
{
    protected $table = 'mailing_list_subscriber';

    public $incrementing = true;

    /**
     * The columns that record the subscriber's consent, to load with the relations of both sides.
     *
     * @var list<string>
     */
    public const array CONSENT_COLUMNS = ['id', 'source', 'source_name', 'ip_address', 'requires_confirmation', 'confirmed_at', 'confirmed_ip_address', 'unsubscribed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => ConsentSource::class,
            'requires_confirmation' => 'boolean',
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * The least time between two confirmation mails of the membership, so a form cannot be used to flood an address.
     */
    public const int CONFIRMATION_MAIL_INTERVAL_MINUTES = 15;

    /**
     * Whether the membership still waits for the subscriber's confirmation, and they can still give it (they are not
     * unsubscribed, from the list or at all, or bounced).
     */
    public function awaitsConfirmation(): bool
    {
        return $this->requires_confirmation
            && is_null($this->confirmed_at)
            && is_null($this->unsubscribed_at)
            && in_array($this->subscriber?->status, [SubscriberStatus::Unconfirmed, SubscriberStatus::Subscribed], true);
    }

    /**
     * Queue the confirmation mail of the double opt-in list.
     */
    public function sendConfirmationMail(): void
    {
        if (BlockedAddress::isBlocked($this->subscriber->email)) {
            return;
        }

        RateLimiter::hit($this->confirmationMailRateLimitKey(), self::CONFIRMATION_MAIL_INTERVAL_MINUTES * 60);

        Mail::to($this->subscriber->email)->queue(new SubscriptionConfirmationMail($this->subscriber, $this->mailingList));
    }

    /**
     * Send the confirmation mail again (e.g. the first one was lost), unless one went out in the last
     * CONFIRMATION_MAIL_INTERVAL_MINUTES. Returns whether it was sent.
     */
    public function resendConfirmationMail(): bool
    {
        if (RateLimiter::tooManyAttempts($this->confirmationMailRateLimitKey(), 1)) {
            return false;
        }

        $this->sendConfirmationMail();

        return true;
    }

    private function confirmationMailRateLimitKey(): string
    {
        return 'subscription-confirmation-mail:'.$this->getKey();
    }

    /**
     * @return BelongsTo<MailingList, $this>
     */
    public function mailingList(): BelongsTo
    {
        return $this->belongsTo(MailingList::class);
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }
}
