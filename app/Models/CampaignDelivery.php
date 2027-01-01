<?php

namespace App\Models;

use App\Actions\DetectMachineTraffic;
use App\Actions\DispatchWebhooks;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\MachineTrafficReason;
use App\Enums\WebhookEvent;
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
 * @property int $machine_open_count the loads of the tracking image taken for a machine's (see DetectMachineTraffic), not counted as opens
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
            'machine_open_count' => 'integer',
            'clicked_at' => 'datetime',
            'click_count' => 'integer',
        ];
    }

    /**
     * The tracking image was loaded. An open of a machine (see DetectMachineTraffic) is only counted as such: it does
     * not make the email opened. The webhooks hear of the first opening of the email (email.opened).
     */
    public function recordOpen(?MachineTrafficReason $machineReason = null): void
    {
        if (! is_null($machineReason)) {
            $this->newQuery()->whereKey($this->getKey())->increment('machine_open_count');
            $this->refresh();

            return;
        }

        $isFirstOpen = $this->newQuery()->whereKey($this->getKey())->whereNull('opened_at')->update(['opened_at' => now()]) > 0;
        $this->newQuery()->whereKey($this->getKey())->increment('open_count');
        $this->resetSoftBounces();

        $this->refresh();

        if ($isFirstOpen) {
            $this->announce(WebhookEvent::EmailOpened, ['opened_at' => $this->opened_at?->toIso8601String()]);
        }
    }

    /**
     * A link of the email was clicked: the click is kept with its address. Clicking also means the email was opened,
     * even if its tracking image was blocked.
     *
     * A click of a machine (see DetectMachineTraffic) is kept too, marked with the reason, but it does not make the
     * email clicked or opened. A click on another link than one clicked within BURST_SECONDS is a scanner following the
     * links: it is marked, and so are the clicks of that burst taken for the recipient's before, whose counts are taken
     * back. (The open such a click counted is kept: the tracking image may have been loaded as well.)
     *
     * The webhooks hear of a person's click (email.clicked), and of the opening it meant when the email was not opened
     * yet (email.opened). A click announced before a burst showed it to be a scanner's is not taken back.
     */
    public function recordClick(string $url, ?MachineTrafficReason $machineReason = null): void
    {
        // Null for a click of a machine; for a person's, whether it opened the email too.
        $opensEmail = DB::transaction(function () use ($url, $machineReason): ?bool {
            $burst = $this->clicks()
                ->where('clicked_at', '>=', now()->subSeconds(DetectMachineTraffic::BURST_SECONDS))
                ->where('url', '!=', $url);

            if (is_null($machineReason) && Setting::filtersMachineTraffic() && $burst->exists()) {
                $machineReason = MachineTrafficReason::Burst;
            }

            $this->clicks()->create(['campaign_id' => $this->campaign_id, 'url' => $url, 'clicked_at' => now(), 'machine_reason' => $machineReason]);

            if ($machineReason === MachineTrafficReason::Burst) {
                $this->clicks()
                    ->whereNull('machine_reason')
                    ->where('clicked_at', '>=', now()->subSeconds(DetectMachineTraffic::BURST_SECONDS))
                    ->update(['machine_reason' => MachineTrafficReason::Burst]);

                $this->recountClicks();

                return null;
            }

            if (! is_null($machineReason)) {
                return null;
            }

            $this->newQuery()->whereKey($this->getKey())->whereNull('clicked_at')->update(['clicked_at' => now()]);
            $this->newQuery()->whereKey($this->getKey())->increment('click_count');
            $opensEmail = $this->newQuery()->whereKey($this->getKey())->whereNull('opened_at')->update(['opened_at' => now(), 'open_count' => 1]) > 0;
            $this->resetSoftBounces();

            return $opensEmail;
        });

        $this->refresh();

        if (is_null($opensEmail)) {
            return;
        }

        if ($opensEmail) {
            $this->announce(WebhookEvent::EmailOpened, ['opened_at' => $this->opened_at?->toIso8601String()]);
        }

        $this->announce(WebhookEvent::EmailClicked, ['url' => $url, 'clicked_at' => now()->toIso8601String()]);
    }

    /**
     * Count the clicks taken for the recipient's again, after some of them turned out to be a machine's.
     */
    private function recountClicks(): void
    {
        $humanClicks = $this->clicks()->whereNull('machine_reason');

        $this->newQuery()->whereKey($this->getKey())->update([
            'click_count' => (clone $humanClicks)->count(),
            'clicked_at' => (clone $humanClicks)->min('clicked_at'),
        ]);
    }

    /**
     * Tell the webhooks about the email (see WebhookEvent): the campaign, the email of the sequence and the subscriber
     * it went to, with what the event adds (e.g. the clicked link). The data is only built when a webhook listens.
     *
     * @param  array<string, mixed>  $extra
     */
    public function announce(WebhookEvent $event, array $extra = []): void
    {
        app(DispatchWebhooks::class)($event, function () use ($extra): array {
            $this->loadMissing(['campaign', 'email', 'recipient.subscriber']);
            $subscriber = $this->recipient->subscriber;

            return [
                'email' => [
                    'campaign' => ['id' => $this->campaign->uuid, 'name' => $this->campaign->name, 'type' => $this->campaign->type->value],
                    'position' => $this->email?->position,
                    'subject' => $this->subject,
                    'status' => $this->status->value,
                    'sent_at' => $this->sent_at->toIso8601String(),
                    'subscriber' => ['id' => $subscriber->uuid, 'email' => $subscriber->email],
                    ...$extra,
                ],
            ];
        });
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
