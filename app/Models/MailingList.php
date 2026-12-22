<?php

namespace App\Models;

use App\Enums\SubscriberImportStatus;
use Database\Factories\MailingListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A list subscribers are collected into. ("List" itself is a reserved word in PHP, so it cannot be a class name.)
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string|null $description
 * @property bool $requires_double_opt_in
 * @property bool $is_archived
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Subscriber> $subscribers
 * @property-read Collection<int, Campaign> $campaigns
 * @property-read Collection<int, SubscriptionForm> $subscriptionForms
 */
#[Fillable(['name', 'description', 'requires_double_opt_in', 'is_archived'])]
class MailingList extends Model
{
    /** @use HasFactory<MailingListFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'requires_double_opt_in' => false,
        'is_archived' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requires_double_opt_in' => 'boolean',
            'is_archived' => 'boolean',
        ];
    }

    /**
     * The uuid is a public identifier (e.g. for subscription forms); the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return BelongsToMany<Subscriber, $this, MailingListSubscription>
     */
    public function subscribers(): BelongsToMany
    {
        return $this->belongsToMany(Subscriber::class)
            ->using(MailingListSubscription::class)
            ->withPivot(MailingListSubscription::CONSENT_COLUMNS)
            ->withTimestamps();
    }

    /**
     * The campaigns sent to the list.
     *
     * @return BelongsToMany<Campaign, $this>
     */
    public function campaigns(): BelongsToMany
    {
        return $this->belongsToMany(Campaign::class)->withTimestamps();
    }

    /**
     * The public forms visitors subscribe to the list with.
     *
     * @return HasMany<SubscriptionForm, $this>
     */
    public function subscriptionForms(): HasMany
    {
        return $this->hasMany(SubscriptionForm::class);
    }

    /**
     * Whether the list can be deleted: not while a campaign is sent to it (the campaign and its statistics would lose
     * their audience) or an import that is not finished yet is about to put subscribers on it. Archive it instead.
     */
    public function canBeDeleted(): bool
    {
        return $this->campaigns()->doesntExist()
            && SubscriberImport::query()
                ->whereIn('status', [SubscriberImportStatus::Queued, SubscriberImportStatus::Processing])
                ->whereJsonContains('mailing_list_ids', $this->id)
                ->doesntExist();
    }
}
