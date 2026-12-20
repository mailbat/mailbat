<?php

namespace App\Models;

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
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy(MailingListSubscriptionObserver::class)]
class MailingListSubscription extends Pivot
{
    protected $table = 'mailing_list_subscriber';

    public $incrementing = true;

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
