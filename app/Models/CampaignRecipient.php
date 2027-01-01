<?php

namespace App\Models;

use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignType;
use App\Enums\SubscriberStatus;
use Database\Factories\CampaignRecipientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A subscriber enrolled in a campaign, and how far the sequence has got with them.
 *
 * The next email is the first one of the sequence the subscriber has not had a delivery of yet. It is due its delay
 * after "waiting_since" (the enrolment or the previous email). While the email is being sent "next_send_at" is null,
 * so the scheduler does not pick the recipient up twice.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $subscriber_id
 * @property CampaignRecipientStatus $status
 * @property int|null $next_campaign_email_id
 * @property Carbon|null $next_send_at
 * @property Carbon|null $queued_at when the email it is due for was queued; cleared once a worker takes the job
 * @property int|null $sender_id the sender the queued email goes out through (null: the default one), see campaigns:send-due
 * @property bool $awaits_subject_winner Whether it waits for the winner of the subject test of a broadcast email.
 * @property Carbon|null $waiting_since
 * @property Carbon|null $last_sent_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Campaign $campaign
 * @property-read Sender|null $sender
 * @property-read Subscriber $subscriber
 * @property-read CampaignEmail|null $nextEmail
 * @property-read Collection<int, CampaignDelivery> $deliveries
 */
#[Fillable(['subscriber_id', 'status', 'next_campaign_email_id', 'next_send_at', 'queued_at', 'sender_id', 'awaits_subject_winner', 'waiting_since', 'last_sent_at', 'finished_at'])]
class CampaignRecipient extends Model
{
    /** @use HasFactory<CampaignRecipientFactory> */
    use HasFactory;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'awaits_subject_winner' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CampaignRecipientStatus::class,
            'next_send_at' => 'datetime',
            'queued_at' => 'datetime',
            'awaits_subject_winner' => 'boolean',
            'waiting_since' => 'datetime',
            'last_sent_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<Sender, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(Sender::class);
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * The email the subscriber is waiting for.
     *
     * @return BelongsTo<CampaignEmail, $this>
     */
    public function nextEmail(): BelongsTo
    {
        return $this->belongsTo(CampaignEmail::class, 'next_campaign_email_id');
    }

    /**
     * @return HasMany<CampaignDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(CampaignDelivery::class);
    }

    /**
     * Point the recipient at their next email, or mark them completed when there is none left.
     *
     * In a drip campaign it is the first email of the sequence they have not had yet, due its delay after
     * "waiting_since". In a broadcast it is the next email that has not gone out yet; when it is due is up to the
     * broadcast schedule, so "next_send_at" stays empty.
     */
    public function scheduleNextEmail(): void
    {
        $isBroadcast = $this->campaign->type === CampaignType::Broadcast;

        if ($isBroadcast) {
            $nextEmail = $this->campaign->nextBroadcastEmail();
        } else {
            $deliveredEmailIds = $this->deliveries()->whereNotNull('campaign_email_id')->pluck('campaign_email_id');
            $nextEmail = $this->campaign->emails()->whereNotIn('id', $deliveredEmailIds)->first();
        }

        if (is_null($nextEmail)) {
            $this->update([
                'status' => CampaignRecipientStatus::Completed,
                'next_campaign_email_id' => null,
                'next_send_at' => null,
                'finished_at' => now(),
            ]);

            return;
        }

        $waitingSince = $this->waiting_since ?? $this->created_at ?? now();

        $this->update([
            'next_campaign_email_id' => $nextEmail->id,
            'next_send_at' => $isBroadcast ? null : $waitingSince->copy()->addMinutes($nextEmail->delayInMinutes()),
        ]);
    }

    /**
     * Take the recipient out of the campaign; they get no more of its emails.
     */
    public function cancel(): void
    {
        $this->update([
            'status' => CampaignRecipientStatus::Cancelled,
            'next_campaign_email_id' => null,
            'next_send_at' => null,
            'finished_at' => now(),
        ]);
    }

    /**
     * Whether the subscriber may still get the campaign: subscribed, and on at least one of its lists, with the membership
     * not unsubscribed, and confirmed on a double opt-in list.
     */
    public function isEligible(): bool
    {
        return $this->subscriber->status === SubscriberStatus::Subscribed
            && ! BlockedAddress::isBlocked($this->subscriber->email)
            && $this->subscriber->activeMailingLists()
                ->whereIn('mailing_lists.id', $this->campaign->mailingLists()->select('mailing_lists.id'))
                ->exists();
    }
}
