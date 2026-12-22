<?php

namespace App\Observers;

use App\Actions\DispatchWebhooks;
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
     * Handle the MailingListSubscription "created" event: a subscriber waiting for confirmation who is put on
     * a double opt-in list gets the confirmation mail.
     */
    public function created(MailingListSubscription $subscription): void
    {
        $this->announce(WebhookEvent::ListMemberAdded, $subscription);

        $mailingList = $subscription->mailingList;
        $subscriber = $subscription->subscriber;

        if (! $mailingList?->requires_double_opt_in || $subscriber?->status !== SubscriberStatus::Unconfirmed) {
            return;
        }

        Mail::to($subscriber->email)->queue(new SubscriptionConfirmationMail($subscriber, $mailingList));
    }
}
