<?php

namespace App\Observers;

use App\Models\BounceEvent;
use App\Models\Subscriber;

/**
 * Erases what is kept about a subscriber beyond their own row. The list memberships (with the record of consent), the
 * campaign places, deliveries, opens and clicks go with the subscriber through foreign keys; bounce events are kept
 * after their subscriber by design, but carry the address and the provider's message, so they are deleted here, the
 * ones that matched the subscriber and the ones that only reported the same address.
 */
class SubscriberObserver
{
    /**
     * Handle the Subscriber "deleting" event, before the foreign keys let go of the bounce events.
     */
    public function deleting(Subscriber $subscriber): void
    {
        BounceEvent::query()
            ->where('subscriber_id', $subscriber->getKey())
            ->orWhere('email', $subscriber->email)
            ->delete();
    }
}
