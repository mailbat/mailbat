<?php

namespace App\Enums;

enum SubscriberStatus: string
{
    /**
     * Signed up, but has not confirmed the address yet (double opt-in).
     */
    case Unconfirmed = 'unconfirmed';

    /**
     * Receives the mail sent to the list.
     */
    case Subscribed = 'subscribed';

    /**
     * Asked not to receive mail any more.
     */
    case Unsubscribed = 'unsubscribed';

    /**
     * Mail to the address could not be delivered.
     */
    case Bounced = 'bounced';

    public function label(): string
    {
        return __('subscribers.statuses.'.$this->value);
    }

    /**
     * The badge color the status is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Subscribed => 'green',
            self::Unconfirmed => 'amber',
            self::Unsubscribed => 'neutral',
            self::Bounced => 'red',
        };
    }
}
