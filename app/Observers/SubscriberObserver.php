<?php

namespace App\Observers;

use App\Actions\DispatchWebhooks;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookEvent;
use App\Http\Resources\V1\SubscriberResource;
use App\Models\BounceEvent;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;

/**
 * Erases what is kept about a subscriber beyond their own row. The list memberships (with the record of consent), the
 * campaign places, deliveries, opens and clicks go with the subscriber through foreign keys; bounce events are kept
 * after their subscriber by design, but carry the address and the provider's message, so they are deleted here, the
 * ones that matched the subscriber and the ones that only reported the same address.
 */
class SubscriberObserver
{
    public function __construct(private readonly DispatchWebhooks $dispatchWebhooks) {}

    /**
     * Handle the Subscriber "created" event: the webhooks hear about the new subscriber, and about them being
     * subscribed when they are from the start.
     */
    public function created(Subscriber $subscriber): void
    {
        $this->announce(WebhookEvent::SubscriberCreated, $subscriber);

        if ($subscriber->status === SubscriberStatus::Subscribed) {
            $this->announce(WebhookEvent::SubscriberSubscribed, $subscriber);
        }
    }

    /**
     * Handle the Subscriber "updated" event: the webhooks hear when the status changes to subscribed, unsubscribed or
     * bounced. Unsubscribing marks every membership unsubscribed too, however it happened (a link, a complaint, a user
     * of the application), so signing up for one list later does not bring back the others.
     */
    public function updated(Subscriber $subscriber): void
    {
        if (! $subscriber->wasChanged('status')) {
            return;
        }

        if ($subscriber->status === SubscriberStatus::Unsubscribed) {
            MailingListSubscription::query()
                ->where('subscriber_id', $subscriber->getKey())
                ->whereNull('unsubscribed_at')
                ->update(['unsubscribed_at' => now()]);
        }

        $event = match ($subscriber->status) {
            SubscriberStatus::Subscribed => WebhookEvent::SubscriberSubscribed,
            SubscriberStatus::Unsubscribed => WebhookEvent::SubscriberUnsubscribed,
            SubscriberStatus::Bounced => WebhookEvent::SubscriberBounced,
            SubscriberStatus::Unconfirmed => null,
        };

        if ($event) {
            $this->announce($event, $subscriber);
        }
    }

    /**
     * Handle the Subscriber "deleted" event. Only the identifiers are sent: the data of the subscriber is erased.
     */
    public function deleted(Subscriber $subscriber): void
    {
        ($this->dispatchWebhooks)(WebhookEvent::SubscriberDeleted, ['subscriber' => ['id' => $subscriber->uuid, 'email' => $subscriber->email]]);
    }

    /**
     * The subscriber is sent as the API shows them, always with the lists they are on at the time of the event.
     */
    private function announce(WebhookEvent $event, Subscriber $subscriber): void
    {
        ($this->dispatchWebhooks)($event, fn (): array => [
            'subscriber' => SubscriberResource::make($subscriber->withoutRelations()->load('mailingLists'))->resolve(),
        ]);
    }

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
