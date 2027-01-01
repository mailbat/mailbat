<?php

namespace App\Models;

use App\Actions\DispatchWebhooks;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookEvent;
use Carbon\CarbonInterface;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A sequence of emails sent to the subscribers of the chosen lists, one after the other, each after its own wait.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property CampaignType $type
 * @property CampaignStatus $status
 * @property int|null $segment_id
 * @property int|null $sender_id The sender its emails go out through; null: the default one of the system settings.
 * @property bool $rotates_senders Whether its emails go out through all the active senders in turn instead (see campaigns:send-due).
 * @property Carbon|null $scheduled_at When a draft broadcast is to be started by itself (stored in UTC).
 * @property Carbon|null $started_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $stopped_at
 * @property bool $tracks_opens Whether the opening of its emails is tracked (when the system settings allow it too).
 * @property bool $adds_utm_parameters Whether the clicked links get UTM parameters (see withUtmParameters()).
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property bool $in_public_archive Whether its sent emails are shown in the public archive (a broadcast only, see CampaignEmail::scopeInPublicArchive()).
 * @property int $paused_seconds The total length of the past pauses; the broadcast schedule is pushed back by it.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Segment|null $segment
 * @property-read Sender|null $sender
 * @property-read Collection<int, MailingList> $mailingLists
 * @property-read Collection<int, CampaignEmail> $emails
 * @property-read Collection<int, CampaignRecipient> $recipients
 * @property-read Collection<int, CampaignDelivery> $deliveries
 * @property-read Collection<int, CampaignClick> $clicks
 */
#[Fillable(['name', 'type', 'segment_id', 'sender_id', 'rotates_senders', 'scheduled_at', 'tracks_opens', 'adds_utm_parameters', 'utm_source', 'utm_medium', 'utm_campaign', 'in_public_archive', 'status', 'started_at', 'paused_at', 'paused_seconds', 'completed_at', 'stopped_at'])]
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use HasFactory, HasUuids;

    /**
     * The utm_source of the clicked links when the campaign sets none.
     */
    public const string DEFAULT_UTM_SOURCE = 'newsletter';

    /**
     * The utm_medium of the clicked links when the campaign sets none.
     */
    public const string DEFAULT_UTM_MEDIUM = 'email';

    /**
     * How many subscriber ids one query of enrollNewSubscribers() looks at.
     */
    private const int ENROLLMENT_ID_RANGE = 10_000;

    /**
     * How many recipients enrollNewSubscribers() inserts at once.
     */
    private const int ENROLLMENT_INSERT_SIZE = 500;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'drip',
        'status' => 'draft',
        'paused_seconds' => 0,
        'tracks_opens' => true,
        'adds_utm_parameters' => false,
        'in_public_archive' => false,
        'rotates_senders' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CampaignType::class,
            'status' => CampaignStatus::class,
            'tracks_opens' => 'boolean',
            'adds_utm_parameters' => 'boolean',
            'in_public_archive' => 'boolean',
            'rotates_senders' => 'boolean',
            'paused_seconds' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'paused_at' => 'datetime',
            'completed_at' => 'datetime',
            'stopped_at' => 'datetime',
        ];
    }

    /**
     * The uuid is the public identifier in the URLs; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The lists whose subscribers receive the campaign.
     *
     * @return BelongsToMany<MailingList, $this>
     */
    public function mailingLists(): BelongsToMany
    {
        return $this->belongsToMany(MailingList::class)->withTimestamps();
    }

    /**
     * The segment that limits the lists' subscribers who receive the campaign; null when every subscriber of the lists does.
     *
     * @return BelongsTo<Segment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    /**
     * @return BelongsTo<Sender, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(Sender::class);
    }

    /**
     * The emails of the campaign in the order they are sent.
     *
     * @return HasMany<CampaignEmail, $this>
     */
    public function emails(): HasMany
    {
        return $this->hasMany(CampaignEmail::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The subscribers enrolled in the campaign.
     *
     * @return HasMany<CampaignRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /**
     * Every email sent (or attempted) by the campaign.
     *
     * @return HasMany<CampaignDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(CampaignDelivery::class);
    }

    /**
     * @return HasMany<CampaignClick, $this>
     */
    public function clicks(): HasMany
    {
        return $this->hasMany(CampaignClick::class);
    }

    /**
     * The unsubscriptions through the links of the campaign's emails.
     *
     * @return HasMany<Unsubscription, $this>
     */
    public function unsubscriptions(): HasMany
    {
        return $this->hasMany(Unsubscription::class);
    }

    /**
     * Whether the campaign has what it needs to be started: emails to send, each with content, and a list to send them to.
     */
    /**
     * Whether the campaign can be deleted: a running one has to be paused or stopped first, so no email is on its
     * way while it goes.
     */
    public function canBeDeleted(): bool
    {
        return $this->status !== CampaignStatus::Active;
    }

    /**
     * A draft copy of the campaign: its name marked as a copy, the same type, lists and emails. Nothing of its sending
     * (recipients, deliveries, statistics) is copied.
     */
    public function duplicate(): self
    {
        return DB::transaction(function (): self {
            $copy = self::query()->create([
                'name' => Str::limit(__('campaigns.duplicate.name', ['name' => $this->name]), 255, ''),
                'type' => $this->type,
                'segment_id' => $this->segment_id,
                'sender_id' => $this->sender_id,
                'rotates_senders' => $this->rotates_senders,
                'tracks_opens' => $this->tracks_opens,
                'adds_utm_parameters' => $this->adds_utm_parameters,
                'utm_source' => $this->utm_source,
                'utm_medium' => $this->utm_medium,
                'utm_campaign' => $this->utm_campaign,
                'status' => CampaignStatus::Draft,
            ]);

            $copy->mailingLists()->attach($this->mailingLists()->pluck('mailing_lists.id'));

            foreach ($this->emails()->get() as $email) {
                $copy->emails()->create([
                    'position' => $email->position,
                    'subject' => $email->subject,
                    'alternative_subjects' => $email->alternative_subjects,
                    'subject_test_percentage' => $email->subject_test_percentage,
                    'subject_test_hours' => $email->subject_test_hours,
                    'subject_test_metric' => $email->subject_test_metric,
                    'body' => $email->body,
                    'format' => $email->format,
                    'blocks' => $email->blocks,
                    'email_layout_id' => $email->email_layout_id,
                    'delay_value' => $email->delay_value,
                    'delay_unit' => $email->delay_unit,
                ]);
            }

            return $copy;
        });
    }

    public function canBeStarted(): bool
    {
        return $this->status === CampaignStatus::Draft
            && $this->emails()->exists()
            && $this->emails()->get()->every(fn (CampaignEmail $email): bool => $email->hasContent())
            && $this->mailingLists()->exists();
    }

    /**
     * Start sending: the current subscribers of the lists are enrolled, and the first email's wait starts now.
     *
     * @return int The number of subscribers enrolled.
     */
    public function start(): int
    {
        $this->update(['status' => CampaignStatus::Active, 'started_at' => now(), 'paused_at' => null, 'scheduled_at' => null]);

        $enrolledCount = $this->enrollNewSubscribers();
        $this->announce(WebhookEvent::CampaignStarted, ['subscribers_count' => $enrolledCount]);

        return $enrolledCount;
    }

    /**
     * Whether the opening of the campaign's emails is tracked: the campaign wants it, and the system settings allow it.
     */
    /**
     * The UTM parameters the clicked links get: the ones set on the campaign, or the defaults (DEFAULT_UTM_SOURCE,
     * DEFAULT_UTM_MEDIUM and the campaign's name as a slug). Empty while they are switched off.
     *
     * @return array{utm_source?: string, utm_medium?: string, utm_campaign?: string}
     */
    public function utmParameters(): array
    {
        if (! $this->adds_utm_parameters) {
            return [];
        }

        return [
            'utm_source' => filled($this->utm_source) ? $this->utm_source : self::DEFAULT_UTM_SOURCE,
            'utm_medium' => filled($this->utm_medium) ? $this->utm_medium : self::DEFAULT_UTM_MEDIUM,
            'utm_campaign' => filled($this->utm_campaign) ? $this->utm_campaign : (Str::slug($this->name) ?: (string) $this->id),
        ];
    }

    /**
     * The address with the UTM parameters of the campaign added, for the analytics of the site it leads to. A UTM
     * parameter the link already has is kept as it is, and so are its other parameters and its fragment.
     */
    public function withUtmParameters(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return $url;
        }

        parse_str($parts['query'] ?? '', $existing);
        $missing = array_diff_key($this->utmParameters(), $existing);

        if ($missing === []) {
            return $url;
        }

        [$withoutFragment] = explode('#', $url, 2);
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';
        $separator = str_contains($withoutFragment, '?') ? (str_ends_with($withoutFragment, '?') || str_ends_with($withoutFragment, '&') ? '' : '&') : '?';

        return $withoutFragment.$separator.http_build_query($missing, encoding_type: PHP_QUERY_RFC3986).$fragment;
    }

    public function tracksOpensNow(): bool
    {
        return $this->tracks_opens && Setting::tracksOpens();
    }

    /**
     * Tell the webhooks about something that happened to the campaign.
     *
     * @param  array<string, mixed>  $extra
     */
    private function announce(WebhookEvent $event, array $extra = []): void
    {
        app(DispatchWebhooks::class)($event, ['campaign' => [
            'id' => $this->uuid,
            'name' => $this->name,
            'type' => $this->type->value,
            'status' => $this->status->value,
            ...$extra,
        ]]);
    }

    /**
     * Whether the campaign waits for its scheduled start: a draft broadcast with a start time.
     */
    public function isScheduled(): bool
    {
        return $this->status === CampaignStatus::Draft && $this->type === CampaignType::Broadcast && ! is_null($this->scheduled_at);
    }

    /**
     * Whether a start time can be set: only a broadcast that could be started now (a drip campaign runs from each
     * subscriber's own enrollment, so it has no fixed time to start at).
     */
    public function canBeScheduled(): bool
    {
        return $this->type === CampaignType::Broadcast && $this->canBeStarted();
    }

    /**
     * Start the campaign by itself at the given time, in the background (see campaigns:send-due).
     */
    public function schedule(CarbonInterface $startAt): void
    {
        $this->update(['scheduled_at' => $startAt->copy()->utc()]);
    }

    public function cancelSchedule(): void
    {
        $this->update(['scheduled_at' => null]);
    }

    /**
     * The scheduled start as people read it: in the timezone of the system settings, with its name.
     */
    public function scheduledAtLabel(): ?string
    {
        if (is_null($this->scheduled_at)) {
            return null;
        }

        $timezone = Setting::timezone();

        return $this->scheduled_at->copy()->setTimezone($timezone)->translatedFormat(__('formats.datetime')).' ('.$timezone.')';
    }

    /**
     * Start the campaign if its scheduled time has come. A campaign that can no longer be started (an email lost its
     * content, the lists were removed) is not started: its schedule is cleared, so it does not fail again every minute.
     *
     * @return bool|null Whether it started; null when it is not due yet or not scheduled.
     */
    public function startIfDue(): ?bool
    {
        if (! $this->isScheduled() || $this->scheduled_at->isFuture()) {
            return null;
        }

        if (! $this->canBeStarted()) {
            $this->cancelSchedule();

            return false;
        }

        $this->start();

        return true;
    }

    /**
     * Stop sending for a while. The waits stand still until the campaign is resumed.
     */
    public function pause(): void
    {
        $this->update(['status' => CampaignStatus::Paused, 'paused_at' => now()]);
    }

    /**
     * Continue sending after a pause. Every waiting recipient's schedule (and the broadcast schedule) is pushed back
     * by the length of the pause, so nobody gets a pile of overdue emails at once.
     */
    public function resume(): void
    {
        $pausedSeconds = (int) ($this->paused_at?->diffInSeconds(now()) ?? 0);

        if ($pausedSeconds > 0) {
            $this->recipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->chunkById(500, function (Collection $recipients) use ($pausedSeconds): void {
                    foreach ($recipients as $recipient) {
                        $recipient->update([
                            'waiting_since' => $recipient->waiting_since?->copy()->addSeconds($pausedSeconds),
                            'next_send_at' => $recipient->next_send_at?->copy()->addSeconds($pausedSeconds),
                        ]);
                    }
                });
        }

        $this->update([
            'status' => CampaignStatus::Active,
            'paused_at' => null,
            'paused_seconds' => $this->paused_seconds + $pausedSeconds,
        ]);

        $this->enrollNewSubscribers();
    }

    /**
     * End a running or paused campaign by hand. Nothing more is sent: the recipients still on their way are stopped,
     * and nobody new is enrolled.
     */
    public function stop(): void
    {
        DB::transaction(function (): void {
            $this->recipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->update([
                    'status' => CampaignRecipientStatus::Stopped,
                    'next_campaign_email_id' => null,
                    'next_send_at' => null,
                    'awaits_subject_winner' => false,
                    'finished_at' => now(),
                ]);

            $this->update(['status' => CampaignStatus::Stopped, 'stopped_at' => now(), 'paused_at' => null]);
        });
    }

    /**
     * Whether emails may still be added to the sequence: only before the campaign is started.
     */
    public function acceptsNewEmails(): bool
    {
        return $this->status === CampaignStatus::Draft;
    }

    /**
     * Whether the sequence may still be changed (emails edited, moved or deleted): until the campaign is completed.
     */
    public function hasEditableSequence(): bool
    {
        return ! $this->status->hasEnded();
    }

    /**
     * Whether an email can no longer be edited, moved or deleted: in a broadcast once it has gone out.
     */
    public function isEmailLocked(CampaignEmail $email): bool
    {
        return $this->type === CampaignType::Broadcast && ! is_null($email->dispatched_at);
    }

    /**
     * Mark a running broadcast completed once its last email has gone out to everyone. A drip campaign keeps
     * running (new subscribers may still join) until it is stopped.
     *
     * @return bool Whether the campaign got completed now.
     */
    public function completeIfFinished(): bool
    {
        $isFinished = $this->type === CampaignType::Broadcast
            && $this->status === CampaignStatus::Active
            && is_null($this->nextBroadcastEmail())
            && $this->recipients()->where('status', CampaignRecipientStatus::Active)->doesntExist();

        if ($isFinished) {
            $this->update(['status' => CampaignStatus::Completed, 'completed_at' => now()]);
            $this->announce(WebhookEvent::CampaignCompleted);
        }

        return $isFinished;
    }

    /**
     * The first email of a broadcast that has not gone out yet.
     */
    public function nextBroadcastEmail(): ?CampaignEmail
    {
        return $this->emails()->whereNull('dispatched_at')->first();
    }

    /**
     * When an email of the broadcast goes out: its place in the schedule counted from the start, pushed back by the
     * pauses (the current one included). Null before the start.
     */
    public function broadcastTimeOf(CampaignEmail $email): ?CarbonInterface
    {
        if (is_null($this->started_at)) {
            return null;
        }

        $offsetInMinutes = 0;

        foreach ($this->emails()->get() as $sequenceEmail) {
            $offsetInMinutes += $sequenceEmail->delayInMinutes();

            if ($sequenceEmail->is($email)) {
                break;
            }
        }

        $pausedSeconds = $this->paused_seconds + (int) ($this->paused_at?->diffInSeconds(now()) ?? 0);

        return $this->started_at->copy()->addMinutes($offsetInMinutes)->addSeconds($pausedSeconds);
    }

    /**
     * Send the next email of the broadcast if its time has come: everyone on the lists right now gets it (or, with a
     * subject test that picks a winner, the test share of them; see CampaignEmail::startSubjectTest()). An email is
     * only let go once the one before it has gone out to everyone, so the emails always arrive in order.
     *
     * @return bool Whether an email was let go.
     */
    public function releaseDueBroadcastEmail(): bool
    {
        if ($this->type !== CampaignType::Broadcast || $this->status !== CampaignStatus::Active || $this->hasBroadcastInProgress()) {
            return false;
        }

        $email = $this->nextBroadcastEmail();

        if (is_null($email) || $this->broadcastTimeOf($email)->isFuture()) {
            return false;
        }

        // The ones who joined since the last run get this email too.
        $this->enrollNewSubscribers();

        DB::transaction(function () use ($email): void {
            $email->update(['dispatched_at' => now()]);

            if ($email->setRelation('campaign', $this)->picksSubjectWinner()) {
                $email->startSubjectTest();

                return;
            }

            $this->recipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->update(['next_campaign_email_id' => $email->id, 'next_send_at' => now()]);
        });

        return true;
    }

    /**
     * Choose the winner of the broadcast email's subject test once its test hours are over, and send it to the
     * recipients who waited for it.
     *
     * @return bool Whether a winner was chosen.
     */
    public function chooseDueSubjectWinner(): bool
    {
        if ($this->type !== CampaignType::Broadcast || $this->status !== CampaignStatus::Active) {
            return false;
        }

        $email = $this->emails()
            ->whereNotNull('dispatched_at')
            ->whereNotNull('subject_test_percentage')
            ->whereNull('winning_subject_variant')
            ->get()
            ->map(fn (CampaignEmail $email): CampaignEmail => $email->setRelation('campaign', $this))
            ->first(fn (CampaignEmail $email): bool => $email->awaitsSubjectWinner() && ! $email->subjectWinnerDueAt()->isFuture());

        if (is_null($email)) {
            return false;
        }

        $email->chooseSubjectWinner();

        return true;
    }

    /**
     * Whether an email of the broadcast has gone out but has not reached every recipient yet.
     */
    public function hasBroadcastInProgress(): bool
    {
        return $this->recipients()
            ->where('status', CampaignRecipientStatus::Active)
            ->whereIn('next_campaign_email_id', $this->emails()->getQuery()->whereNotNull('dispatched_at')->select('id'))
            ->exists();
    }

    /**
     * Enroll the subscribed members of the campaign's lists who are not in it yet. Subscribers who were in the
     * campaign before (even if they dropped out) are not enrolled again.
     *
     * In a drip campaign they start from the first email, whose wait starts now. In a broadcast they wait for the
     * next email that has not gone out yet; the broadcast schedule decides when it does.
     *
     * @return int The number of subscribers enrolled.
     */
    public function enrollNewSubscribers(): int
    {
        $isBroadcast = $this->type === CampaignType::Broadcast;
        $firstEmail = $isBroadcast ? $this->nextBroadcastEmail() : $this->emails()->first();

        if (is_null($firstEmail)) {
            return 0;
        }

        $now = now();
        $nextSendAt = $isBroadcast ? null : $now->copy()->addMinutes($firstEmail->delayInMinutes());
        $lastSubscriberId = (int) Subscriber::query()->max('id');
        $enrolledCount = 0;

        // The subscribers are looked for in ranges of their ids: each query only weighs the subscribers of its range,
        // so the whole run costs about one pass over them (paging with a limit ran the full query again for every page).
        for ($fromId = 1; $fromId <= $lastSubscriberId; $fromId += self::ENROLLMENT_ID_RANGE) {
            $subscriberIds = $this->eligibleSubscribers()
                ->whereBetween('subscribers.id', [$fromId, $fromId + self::ENROLLMENT_ID_RANGE - 1])
                ->whereNotExists(fn ($recipients) => $recipients
                    ->from('campaign_recipients')
                    ->whereColumn('campaign_recipients.subscriber_id', 'subscribers.id')
                    ->where('campaign_recipients.campaign_id', $this->id))
                ->pluck('subscribers.id')
                ->all();

            foreach (array_chunk($subscriberIds, self::ENROLLMENT_INSERT_SIZE) as $chunk) {
                $enrolledCount += CampaignRecipient::query()->insertOrIgnore(array_map(fn (int $subscriberId): array => [
                    'campaign_id' => $this->id,
                    'subscriber_id' => $subscriberId,
                    'status' => CampaignRecipientStatus::Active->value,
                    'next_campaign_email_id' => $firstEmail->id,
                    'next_send_at' => $nextSendAt,
                    'waiting_since' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
        }

        return $enrolledCount;
    }

    /**
     * The subscribers the campaign is meant for: subscribed members of at least one of its lists (who did not
     * unsubscribe from it, and confirmed it, on a double opt-in list), who also belong to the segment when the campaign
     * has one.
     *
     * @return Builder<Subscriber>
     */
    public function eligibleSubscribers(): Builder
    {
        return Subscriber::query()
            ->where('status', SubscriberStatus::Subscribed)
            ->whereHas('activeMailingLists', fn (Builder $query) => $query->whereIn('mailing_lists.id', $this->mailingLists()->select('mailing_lists.id')))
            ->when($this->segment, fn (Builder $query, Segment $segment) => $segment->constrain($query));
    }

    /**
     * Work out every waiting recipient's next email again, after the sequence changed (an email was added, edited,
     * moved or deleted). Recipients whose email is being sent right now are left alone.
     */
    public function rescheduleRecipients(): void
    {
        $this->recipients()
            ->where('status', CampaignRecipientStatus::Active)
            ->when(
                $this->type === CampaignType::Broadcast,
                fn ($query) => $query->where(fn ($query) => $query
                    ->whereNull('next_campaign_email_id')
                    ->orWhereNotIn('next_campaign_email_id', $this->emails()->getQuery()->whereNotNull('dispatched_at')->select('id'))),
                fn ($query) => $query->whereNotNull('next_send_at'),
            )
            ->chunkById(500, function (Collection $recipients): void {
                foreach ($recipients as $recipient) {
                    $recipient->setRelation('campaign', $this)->scheduleNextEmail();
                }
            });
    }

    /**
     * Move an email of the campaign to the given zero-based place of the sequence, renumbering the others.
     */
    public function moveEmail(CampaignEmail $email, int $position): void
    {
        $emailIds = $this->emails()->pluck('id')->reject(fn (int $id): bool => $id === $email->id)->values()->all();

        array_splice($emailIds, max(0, min($position, count($emailIds))), 0, [$email->id]);

        $this->renumberEmails($emailIds);
    }

    /**
     * Number the emails 1, 2, 3… in their current order, e.g. to close the gap a deleted one left.
     *
     * @param  list<int>|null  $emailIds  The ids in the wanted order; the current order when null.
     */
    public function renumberEmails(?array $emailIds = null): void
    {
        $emailIds ??= $this->emails()->pluck('id')->all();

        DB::transaction(function () use ($emailIds): void {
            foreach (array_values($emailIds) as $index => $emailId) {
                $this->emails()->getQuery()->whereKey($emailId)->update(['position' => $index + 1]);
            }
        });
    }
}
