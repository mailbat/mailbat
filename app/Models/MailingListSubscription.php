<?php

namespace App\Models;

use App\Enums\ConsentSource;
use App\Observers\MailingListSubscriptionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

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
    public const array CONSENT_COLUMNS = ['id', 'source', 'source_name', 'ip_address', 'requires_confirmation', 'confirmed_at', 'confirmed_ip_address'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => ConsentSource::class,
            'requires_confirmation' => 'boolean',
            'confirmed_at' => 'datetime',
        ];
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
