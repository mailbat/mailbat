<?php

namespace App\Models;

use App\Enums\UnsubscribeReason;
use Database\Factories\UnsubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One unsubscription through the unsubscribe link of a campaign email (the page or the mail client's one-click
 * button), with the campaign email the link came from, and the reason the subscriber gave afterwards, if any. The
 * campaign statistics count them; the rows go with the subscriber and the campaign.
 *
 * @property int $id
 * @property int $subscriber_id
 * @property int|null $campaign_id null for a link without a campaign email (sent before the links carried it)
 * @property int|null $campaign_email_id
 * @property UnsubscribeReason|null $reason
 * @property Carbon|null $created_at when the subscriber unsubscribed
 * @property Carbon|null $updated_at
 * @property-read Subscriber $subscriber
 * @property-read Campaign|null $campaign
 * @property-read CampaignEmail|null $campaignEmail
 */
#[Fillable(['subscriber_id', 'campaign_id', 'campaign_email_id', 'reason'])]
class Unsubscription extends Model
{
    /** @use HasFactory<UnsubscriptionFactory> */
    use HasFactory;

    /**
     * How long after unsubscribing the reason can still be given.
     */
    public const int REASON_WINDOW_HOURS = 24;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => UnsubscribeReason::class,
        ];
    }

    /**
     * Record that the subscriber unsubscribed through the link of the campaign email (null: a link without one).
     */
    public static function record(Subscriber $subscriber, ?CampaignEmail $campaignEmail): self
    {
        return self::query()->create([
            'subscriber_id' => $subscriber->getKey(),
            'campaign_id' => $campaignEmail?->campaign_id,
            'campaign_email_id' => $campaignEmail?->getKey(),
        ]);
    }

    /**
     * The subscriber's latest unsubscription that can still take a reason: recent and without one yet.
     */
    public static function awaitingReasonOf(Subscriber $subscriber): ?self
    {
        return self::query()
            ->where('subscriber_id', $subscriber->getKey())
            ->whereNull('reason')
            ->where('created_at', '>=', now()->subHours(self::REASON_WINDOW_HOURS))
            ->latest('id')
            ->first();
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<CampaignEmail, $this>
     */
    public function campaignEmail(): BelongsTo
    {
        return $this->belongsTo(CampaignEmail::class);
    }
}
