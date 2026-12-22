<?php

namespace App\Enums;

/**
 * The events outgoing webhooks can subscribe to. The value is the event name sent in the payload and the
 * X-Mailbat-Event header.
 */
enum WebhookEvent: string
{
    case SubscriberCreated = 'subscriber.created';
    case SubscriberSubscribed = 'subscriber.subscribed';
    case SubscriberUnsubscribed = 'subscriber.unsubscribed';
    case SubscriberBounced = 'subscriber.bounced';
    case SubscriberDeleted = 'subscriber.deleted';
    case ListMemberAdded = 'list.member_added';
    case ListMemberRemoved = 'list.member_removed';
    case CampaignStarted = 'campaign.started';
    case CampaignCompleted = 'campaign.completed';

    /**
     * Sent only by the "send a test" button of a webhook; a webhook cannot subscribe to it.
     */
    case Ping = 'ping';

    public function label(): string
    {
        return __('webhooks.events.'.str_replace('.', '_', $this->value));
    }

    /**
     * The events a webhook can subscribe to.
     *
     * @return list<self>
     */
    public static function subscribable(): array
    {
        $events = [];

        foreach (self::cases() as $event) {
            if ($event !== self::Ping) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * The values of the events a webhook can subscribe to.
     *
     * @return list<string>
     */
    public static function subscribableValues(): array
    {
        return array_map(fn (self $event): string => $event->value, self::subscribable());
    }
}
