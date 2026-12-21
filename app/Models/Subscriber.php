<?php

namespace App\Models;

use App\Enums\CampaignRecipientStatus;
use App\Enums\SubscriberStatus;
use Database\Factories\SubscriberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property array<string, mixed>|null $attributes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, MailingList> $mailingLists
 * @property-read Collection<int, CampaignRecipient> $campaignRecipients
 */
#[Fillable(['first_name', 'last_name', 'email', 'status', 'attributes'])]
class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use HasFactory, HasUuids;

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
            ->withPivot('id')
            ->withTimestamps();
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
     * The signed link that unsubscribes the subscriber. It does not expire: an old email's link must keep working.
     */
    public function unsubscribeUrl(): string
    {
        return URL::signedRoute('subscriptions.unsubscribe', ['subscriber' => $this]);
    }

    /**
     * Stop sending mail to the subscriber: they are marked unsubscribed and drop out of every campaign they are on
     * their way in.
     */
    public function unsubscribe(): void
    {
        DB::transaction(function (): void {
            $this->update(['status' => SubscriberStatus::Unsubscribed]);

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
