<?php

namespace App\Observers;

use App\Actions\DispatchWebhooks;
use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookEvent;
use App\Http\Resources\V1\MailingListResource;
use App\Http\Resources\V1\SubscriberResource;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingListSubscription;
use Illuminate\Support\Facades\Mail;

class MailingListSubscriptionObserver
{
    public function __construct(private readonly DispatchWebhooks $dispatchWebhooks) {}

    /**
     * Handle the MailingListSubscription "deleted" event: the webhooks hear that the subscriber left the list.
     */
    public function deleted(MailingListSubscription $subscription): void
    {
        $this->announce(WebhookEvent::ListMemberRemoved, $subscription);
    }

    private function announce(WebhookEvent $event, MailingListSubscription $subscription): void
    {
        if (is_null($subscription->subscriber) || is_null($subscription->mailingList)) {
            return;
        }

        ($this->dispatchWebhooks)($event, [
            'list' => MailingListResource::make($subscription->mailingList)->resolve(),
            'subscriber' => SubscriberResource::make($subscription->subscriber)->resolve(),
        ]);
    }

    /**
     * Handle the MailingListSubscription "creating" event: decide whether the membership of a double opt-in list waits
     * for the subscriber's confirmation. It does when the subscriber asked for it themselves (on a form or through the
     * API), as anyone can type in an address there, and when they are still waiting to confirm their address. A user
     * of the application who puts a subscribed address on the list (by hand or with an import) vouches for the
     * consent instead.
     */
    public function creating(MailingListSubscription $subscription): void
    {
        $subscription->requires_confirmation = is_null($subscription->confirmed_at)
            && (bool) $subscription->mailingList?->requires_double_opt_in
            && (in_array($subscription->source, [ConsentSource::Form, ConsentSource::Api], true)
                || $subscription->subscriber?->status === SubscriberStatus::Unconfirmed);
    }

    /**
     * Handle the MailingListSubscription "created" event: a membership waiting for confirmation gets the confirmation
     * mail, unless the subscriber gets no mail at all (unsubscribed or bounced).
     */
    public function created(MailingListSubscription $subscription): void
    {
        $this->announce(WebhookEvent::ListMemberAdded, $subscription);

        $mailingList = $subscription->mailingList;
        $subscriber = $subscription->subscriber;

        if (! $subscription->requires_confirmation || is_null($mailingList) || ! in_array($subscriber?->status, [SubscriberStatus::Unconfirmed, SubscriberStatus::Subscribed], true)) {
            return;
        }

        Mail::to($subscriber->email)->queue(new SubscriptionConfirmationMail($subscriber, $mailingList));
    }
}
