<?php

namespace App\Models;

use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\SettingField;
use App\Enums\WebhookEvent;
use Carbon\CarbonInterface;
use Database\Factories\BounceEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A bounce or spam complaint a mail provider reported. The address is kept as reported, so an event stays readable
 * when it matches no subscriber, or after the subscriber is deleted.
 *
 * The event is put down to the campaign email sent to the subscriber last before it (see deliveryBefore()), for the
 * complaint and bounce rates of the campaigns (see MeasureDeliverability). The notifications do not tell which email they
 * are about, so this is a close guess: the complaints and bounces come within hours of the sending.
 *
 * @property int $id
 * @property int|null $subscriber_id
 * @property int|null $campaign_id
 * @property int|null $campaign_delivery_id
 * @property BounceProvider $provider
 * @property string|null $provider_event_id
 * @property BounceType $type
 * @property string $email
 * @property string|null $reason
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscriber|null $subscriber
 * @property-read Campaign|null $campaign
 * @property-read CampaignDelivery|null $delivery
 */
#[Fillable(['subscriber_id', 'campaign_id', 'campaign_delivery_id', 'provider', 'provider_event_id', 'type', 'email', 'reason', 'occurred_at'])]
class BounceEvent extends Model
{
    /** @use HasFactory<BounceEventFactory> */
    use HasFactory, MassPrunable;

    /**
     * An event is put down to a campaign email sent at most this many days before it.
     */
    public const int ATTRIBUTION_DAYS = 14;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => BounceProvider::class,
            'type' => BounceType::class,
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * Record a notification of the provider and apply it to the subscriber with the address. A notification the
     * provider already sent (providers retry until they get an answer) is ignored: null is returned for it.
     *
     * @param  array{email: string, type: BounceType, reason: string|null, event_id: string|null, occurred_at: CarbonInterface}  $notification
     */
    public static function record(BounceProvider $provider, array $notification): ?self
    {
        try {
            return DB::transaction(function () use ($provider, $notification): ?self {
                if (! is_null($notification['event_id']) && self::query()
                    ->where('provider', $provider)
                    ->where('provider_event_id', $notification['event_id'])
                    ->exists()) {
                    return null;
                }

                $subscriber = Subscriber::query()->whereRaw('lower(email) = ?', [$notification['email']])->first();
                $delivery = is_null($subscriber) ? null : self::deliveryBefore($subscriber, $notification['occurred_at']);

                $bounceEvent = self::query()->create([
                    'subscriber_id' => $subscriber?->id,
                    'campaign_id' => $delivery?->campaign_id,
                    'campaign_delivery_id' => $delivery?->id,
                    'provider' => $provider,
                    'provider_event_id' => $notification['event_id'],
                    'type' => $notification['type'],
                    'email' => $notification['email'],
                    'reason' => $notification['reason'],
                    'occurred_at' => $notification['occurred_at'],
                ]);

                $subscriber?->recordBounce($notification['type']);

                $delivery?->announce($notification['type'] === BounceType::Complaint ? WebhookEvent::EmailComplained : WebhookEvent::EmailBounced, [
                    ...($notification['type'] === BounceType::Complaint ? [] : ['bounce_type' => $notification['type']->value]),
                    'reason' => $notification['reason'],
                    'occurred_at' => $notification['occurred_at']->toIso8601String(),
                ]);

                return $bounceEvent;
            });
        } catch (UniqueConstraintViolationException) {
            // The same notification arrived twice at once: the other request recorded it.
            return null;
        }
    }

    /**
     * The campaign email sent to the subscriber last before the event, within ATTRIBUTION_DAYS. A minute of leeway is
     * left for the clock of the provider.
     */
    private static function deliveryBefore(Subscriber $subscriber, CarbonInterface $occurredAt): ?CampaignDelivery
    {
        return CampaignDelivery::query()
            ->whereIn('campaign_recipient_id', CampaignRecipient::query()->where('subscriber_id', $subscriber->id)->select('id'))
            ->where('status', CampaignDeliveryStatus::Sent)
            ->where('sent_at', '<=', $occurredAt->copy()->addMinute())
            ->where('sent_at', '>=', $occurredAt->copy()->subDays(self::ATTRIBUTION_DAYS))
            ->latest('sent_at')
            ->latest('id')
            ->first();
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<CampaignDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(CampaignDelivery::class, 'campaign_delivery_id');
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * The events received before the retention setting, deleted every night (see mailbat:prune). The status they gave
     * the subscribers stays. Providers retry a notification only for a few days, so the old ones are not needed to
     * ignore a repeated one either.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Setting::retentionCutoff(SettingField::RetentionBounceEvents);

        return static::query()
            // Kept forever when the setting is emptied: the query matches nothing.
            ->when(is_null($cutoff), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when(! is_null($cutoff), fn (Builder $query) => $query->where('created_at', '<', $cutoff));
    }
}
