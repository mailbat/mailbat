<?php

namespace App\Models;

use App\Enums\BounceType;
use App\Enums\CampaignRecipientStatus;
use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Observers\SubscriberObserver;
use Database\Factories\SubscriberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * A recipient of the mail lists.
 *
 * "attributes" holds any custom data about the subscriber as JSON (e.g. company, city). Its name matches Eloquent's
 * internal $attributes property: read and write it as $subscriber->attributes from outside the model, and through
 * getAttribute('attributes') / setAttribute('attributes', ...) inside it.
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $email
 * @property SubscriberStatus $status
 * @property int $soft_bounce_count the soft bounces since the last opening of an email
 * @property array<string, mixed>|null $attributes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, MailingList> $mailingLists
 * @property-read Collection<int, CampaignRecipient> $campaignRecipients
 * @property-read Collection<int, BounceEvent> $bounceEvents
 */
#[Fillable(['first_name', 'last_name', 'email', 'status', 'attributes'])]
#[ObservedBy(SubscriberObserver::class)]
class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use HasFactory, HasUuids;

    /**
     * The number of soft bounces in a row (without an email opened in between) that count as a hard bounce.
     */
    public const int SOFT_BOUNCE_LIMIT = 3;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'subscribed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriberStatus::class,
            'soft_bounce_count' => 'integer',
            'attributes' => 'array',
        ];
    }

    /**
     * The name in Hungarian order ("last first"), or null when neither part is known.
     */
    public function fullName(): ?string
    {
        $fullName = trim("{$this->last_name} {$this->first_name}");

        return $fullName === '' ? null : $fullName;
    }

    /**
     * The lists the subscriber is on.
     *
     * @return BelongsToMany<MailingList, $this, MailingListSubscription>
     */
    public function mailingLists(): BelongsToMany
    {
        return $this->belongsToMany(MailingList::class)
            ->using(MailingListSubscription::class)
            ->withPivot(MailingListSubscription::CONSENT_COLUMNS)
            ->withTimestamps();
    }

    /**
     * The lists the subscriber gets mail from: the memberships they did not unsubscribe from that need no confirmation,
     * or are confirmed on a double opt-in list (see MailingListSubscriptionObserver::creating()).
     *
     * @return BelongsToMany<MailingList, $this, MailingListSubscription>
     */
    public function activeMailingLists(): BelongsToMany
    {
        return $this->mailingLists()
            ->whereNull('mailing_list_subscriber.unsubscribed_at')
            ->where(fn (Builder $query) => $query
                ->where('mailing_list_subscriber.requires_confirmation', false)
                ->orWhereNotNull('mailing_list_subscriber.confirmed_at'));
    }

    /**
     * Put a subscriber a user of the application subscribed again back on every list they had unsubscribed from: the
     * user vouches for the consent. (Signing up on a form only brings back the list of the form.)
     */
    public function resumeMemberships(): void
    {
        MailingListSubscription::query()
            ->where('subscriber_id', $this->getKey())
            ->whereNotNull('unsubscribed_at')
            ->update(['unsubscribed_at' => null]);
    }

    /**
     * The subscriber's places in the campaigns they were enrolled in.
     *
     * @return HasMany<CampaignRecipient, $this>
     */
    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /**
     * The bounces and spam complaints the mail providers reported about the address.
     *
     * @return HasMany<BounceEvent, $this>
     */
    public function bounceEvents(): HasMany
    {
        return $this->hasMany(BounceEvent::class);
    }

    /**
     * The signed link that unsubscribes the subscriber. It does not expire: an old email's link must keep working.
     * The link of a campaign email carries the email, so the campaign statistics count the unsubscription.
     */
    public function unsubscribeUrl(?CampaignEmail $campaignEmail = null): string
    {
        return URL::signedRoute('subscriptions.unsubscribe', array_filter([
            'subscriber' => $this,
            'email' => $campaignEmail?->getKey(),
        ]));
    }

    /**
     * The unsubscriptions through the links of the campaign emails.
     *
     * @return HasMany<Unsubscription, $this>
     */
    public function unsubscriptions(): HasMany
    {
        return $this->hasMany(Unsubscription::class);
    }

    /**
     * The signed link of the subscriber's own preferences page, where they choose their lists, correct their name, and
     * download or delete their data. It does not expire, like the unsubscribe link.
     */
    public function preferencesUrl(): string
    {
        return URL::signedRoute('subscriptions.preferences', ['subscriber' => $this]);
    }

    /**
     * The memberships the subscriber can choose on their preferences page: the ones of the lists that are not archived,
     * by the name of the list.
     *
     * @return Collection<int, MailingListSubscription>
     */
    public function choosableMemberships(): Collection
    {
        return MailingListSubscription::query()
            ->where('subscriber_id', $this->getKey())
            ->whereHas('mailingList', fn (Builder $query) => $query->where('is_archived', false))
            ->with('mailingList')
            ->get()
            ->sortBy(fn (MailingListSubscription $membership): string => mb_strtolower($membership->mailingList->name))
            ->values();
    }

    /**
     * Apply the lists the subscriber chose on their preferences page. A list left out is unsubscribed from; a list
     * they had unsubscribed from and chose again is joined again, with the preferences page as the consent and
     * confirmed, as the page is reached from their mailbox. Leaving out every list unsubscribes them altogether, and
     * choosing one again subscribes them. A bounced address keeps its lists: it cannot get mail.
     *
     * @param  array<int>  $mailingListIds  the ids of the lists chosen
     */
    public function choosePreferredLists(array $mailingListIds, ?string $ipAddress = null): void
    {
        if ($this->status === SubscriberStatus::Bounced) {
            return;
        }

        DB::transaction(function () use ($mailingListIds, $ipAddress): void {
            $memberships = $this->choosableMemberships();
            $chosen = $memberships->filter(fn (MailingListSubscription $membership): bool => in_array($membership->mailing_list_id, $mailingListIds, true));

            if ($chosen->isEmpty()) {
                if ($memberships->isNotEmpty() && $this->status !== SubscriberStatus::Unsubscribed) {
                    $this->unsubscribe();
                }

                return;
            }

            if ($this->status !== SubscriberStatus::Subscribed) {
                $this->update(['status' => SubscriberStatus::Subscribed]);
            }

            foreach ($memberships as $membership) {
                $isChosen = $chosen->contains($membership);

                if (! $isChosen && is_null($membership->unsubscribed_at)) {
                    $membership->update(['unsubscribed_at' => now()]);
                }

                if ($isChosen && ! is_null($membership->unsubscribed_at)) {
                    $membership->forceFill([
                        ...ConsentSource::Preferences->membership(null, $ipAddress),
                        'requires_confirmation' => $membership->mailingList->requires_double_opt_in,
                        'confirmed_at' => $membership->mailingList->requires_double_opt_in ? now() : null,
                        'confirmed_ip_address' => $membership->mailingList->requires_double_opt_in ? $ipAddress : null,
                        'unsubscribed_at' => null,
                        'created_at' => now(),
                    ])->save();
                }
            }
        });
    }

    /**
     * Stop sending mail to the subscriber: they are marked unsubscribed (so are their memberships, see
     * SubscriberObserver) and drop out of every campaign they are on their way in.
     */
    public function unsubscribe(): void
    {
        $this->stopSending(SubscriberStatus::Unsubscribed);
    }

    /**
     * Stop sending mail to an address that cannot receive it: it is marked bounced and drops out of every campaign it
     * is on its way in.
     */
    public function markBounced(): void
    {
        $this->stopSending(SubscriberStatus::Bounced);
    }

    /**
     * Apply a bounce or complaint the mail provider reported. A hard bounce marks the address bounced, and so does the
     * SOFT_BOUNCE_LIMIT-th soft bounce in a row; a spam complaint unsubscribes. Only an address that gets mail
     * (subscribed or waiting for confirmation) changes: an unsubscribed or bounced one keeps its status.
     */
    public function recordBounce(BounceType $type): void
    {
        if (! in_array($this->status, [SubscriberStatus::Subscribed, SubscriberStatus::Unconfirmed], true)) {
            return;
        }

        if ($type === BounceType::Soft) {
            $this->newQuery()->whereKey($this->getKey())->increment('soft_bounce_count');
            $this->refresh();

            if ($this->soft_bounce_count < self::SOFT_BOUNCE_LIMIT) {
                return;
            }
        }

        $type === BounceType::Complaint ? $this->unsubscribe() : $this->markBounced();
    }

    /**
     * Set the status of a subscriber who gets no more mail, and take them out of the campaigns they are on their way in.
     */
    private function stopSending(SubscriberStatus $status): void
    {
        DB::transaction(function () use ($status): void {
            $this->forceFill(['status' => $status, 'soft_bounce_count' => 0])->save();

            $this->campaignRecipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->update([
                    'status' => CampaignRecipientStatus::Cancelled,
                    'next_campaign_email_id' => null,
                    'next_send_at' => null,
                    'finished_at' => now(),
                ]);
        });
    }

    /**
     * Every word of the search has to match the name or the email address, so "Kiss Anna" finds Anna Kiss on any
     * database. The columns are qualified, so the scope also works on queries joining the lists.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        foreach (preg_split('/\s+/', trim($search)) ?: [] as $word) {
            if ($word === '') {
                continue;
            }

            $like = '%'.$word.'%';

            $query->where(fn (Builder $query) => $query
                ->where('subscribers.email', 'like', $like)
                ->orWhere('subscribers.first_name', 'like', $like)
                ->orWhere('subscribers.last_name', 'like', $like));
        }

        return $query;
    }

    /**
     * The uuid is a public identifier (e.g. for unsubscribe links); the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}
