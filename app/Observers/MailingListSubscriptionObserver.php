<?php

namespace App\Observers;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingListSubscription;
use Illuminate\Support\Facades\Mail;

class MailingListSubscriptionObserver
{
    /**
     * Handle the MailingListSubscription "created" event: a subscriber waiting for confirmation who is put on
     * a double opt-in list gets the confirmation mail.
     */
    public function created(MailingListSubscription $subscription): void
    {
        $mailingList = $subscription->mailingList;
        $subscriber = $subscription->subscriber;

        if (! $mailingList?->requires_double_opt_in || $subscriber?->status !== SubscriberStatus::Unconfirmed) {
            return;
        }

        Mail::to($subscriber->email)->queue(new SubscriptionConfirmationMail($subscriber, $mailingList));
    }
}
