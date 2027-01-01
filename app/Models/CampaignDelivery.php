<?php

namespace App\Models;

use App\Enums\CampaignDeliveryStatus;
use Database\Factories\CampaignDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The record of sending one email of a campaign to one recipient. The subject is copied, so the statistics stay
 * readable after the email is edited or deleted.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $campaign_recipient_id
 * @property int|null $campaign_email_id
 * @property string $subject
 * @property int|null $subject_variant The variant of the subject's A/B test it was sent with (0 = A); null outside a test.
 * @property CampaignDeliveryStatus $status
 * @property int|null $sender_id the sender it went out through; null: the default one (or one deleted since)
 * @property string|null $error
 * @property Carbon $sent_at
 * @property Carbon|null $opened_at
 * @property int $open_count
 * @property Carbon|null $clicked_at
 * @property int $click_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Campaign $campaign
 * @property-read CampaignRecipient $recipient
 * @property-read CampaignEmail|null $email
 * @property-read Collection<int, CampaignClick> $clicks
 */
#[Fillable(['campaign_id', 'campaign_email_id', 'sender_id', 'subject', 'subject_variant', 'status', 'error', 'sent_at', 'opened_at', 'open_count', 'clicked_at', 'click_count'])]
class CampaignDelivery extends Model
{
    /** @use HasFactory<CampaignDeliveryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CampaignDeliveryStatus::class,
            'sent_at' => 'datetime',
            'opened_at' => 'datetime',
            'subject_variant' => 'integer',
            'open_count' => 'integer',
            'clicked_at' => 'datetime',
            'click_count' => 'integer',
        ];
    }

    /**
     * The email was opened (its tracking pixel was loaded): count it, and keep the time of the first opening.
     */
    public function recordOpen(): void
    {
        $this->newQuery()->whereKey($this->getKey())->whereNull('opened_at')->update(['opened_at' => now()]);
        $this->newQuery()->whereKey($this->getKey())->increment('open_count');
        $this->resetSoftBounces();

        $this->refresh();
    }

    /**
     * A link of the email was clicked: the click is kept with its address. Clicking also means the email was opened,
     * even if its tracking image was blocked.
     */
    public function recordClick(string $url): void
    {
        DB::transaction(function () use ($url): void {
            $this->clicks()->create(['campaign_id' => $this->campaign_id, 'url' => $url, 'clicked_at' => now()]);

            $this->newQuery()->whereKey($this->getKey())->whereNull('clicked_at')->update(['clicked_at' => now()]);
            $this->newQuery()->whereKey($this->getKey())->increment('click_count');
            $this->newQuery()->whereKey($this->getKey())->whereNull('opened_at')->update(['opened_at' => now(), 'open_count' => 1]);
            $this->resetSoftBounces();
        });

        $this->refresh();
    }

    /**
     * An opened email reached its recipient: the soft bounces of the address before it no longer count.
     */
    private function resetSoftBounces(): void
    {
        Subscriber::query()
            ->whereIn('id', CampaignRecipient::query()->whereKey($this->campaign_recipient_id)->select('subscriber_id'))
            ->where('soft_bounce_count', '>', 0)
            ->update(['soft_bounce_count' => 0]);
    }

    public function wasClicked(): bool
    {
        return ! is_null($this->clicked_at);
    }

    public function wasOpened(): bool
    {
        return ! is_null($this->opened_at);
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
     * @return BelongsTo<CampaignRecipient, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(CampaignRecipient::class, 'campaign_recipient_id');
    }

    /**
     * @return HasMany<CampaignClick, $this>
     */
    public function clicks(): HasMany
    {
        return $this->hasMany(CampaignClick::class);
    }

    /**
     * @return BelongsTo<CampaignEmail, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(CampaignEmail::class, 'campaign_email_id');
    }
}
