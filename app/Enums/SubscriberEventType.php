<?php

namespace App\Enums;

/**
 * The kinds of event on the timeline of a subscriber (see BuildSubscriberTimeline).
 */
enum SubscriberEventType: string
{
    /**
     * The subscriber was added to Mailbat.
     */
    case Added = 'added';

    /**
     * Joined a list.
     */
    case Subscribed = 'subscribed';

    /**
     * Confirmed the double opt-in of a list.
     */
    case Confirmed = 'confirmed';

    /**
     * Left lists, without an unsubscribe link: on the preferences page, or by a user of the application.
     */
    case LeftLists = 'left_lists';

    /**
     * Unsubscribed through the link of an email.
     */
    case Unsubscribed = 'unsubscribed';

    case EmailSent = 'email_sent';

    case EmailFailed = 'email_failed';

    /**
     * The first opening of a campaign email, by a person.
     */
    case EmailOpened = 'email_opened';

    /**
     * A click in a campaign email, by a person.
     */
    case LinkClicked = 'link_clicked';

    case Bounced = 'bounced';

    case Complained = 'complained';

    case TransactionalSent = 'transactional_sent';

    case TransactionalFailed = 'transactional_failed';

    public function icon(): string
    {
        return match ($this) {
            self::Added => 'user',
            self::Subscribed => 'plus',
            self::Confirmed => 'check-circle',
            self::LeftLists, self::Unsubscribed => 'user-minus',
            self::EmailSent, self::TransactionalSent => 'paper-airplane',
            self::EmailFailed, self::TransactionalFailed => 'x-circle',
            self::EmailOpened => 'eye',
            self::LinkClicked => 'cursor-arrow-rays',
            self::Bounced => 'arrow-uturn-left',
            self::Complained => 'flag',
        };
    }

    /**
     * The color the icon is shown with: neutral, green, blue, amber or red.
     */
    public function color(): string
    {
        return match ($this) {
            self::Added, self::EmailSent, self::TransactionalSent => 'neutral',
            self::Subscribed, self::Confirmed => 'green',
            self::EmailOpened, self::LinkClicked => 'blue',
            self::LeftLists, self::Unsubscribed => 'amber',
            self::EmailFailed, self::TransactionalFailed, self::Bounced, self::Complained => 'red',
        };
    }

    /**
     * The order of events of the same moment, the earlier ones first: a subscriber is added before they join a list,
     * and an email is sent before it is opened.
     */
    public function sequence(): int
    {
        return match ($this) {
            self::Added => 0,
            self::Subscribed => 1,
            self::Confirmed => 2,
            self::EmailSent, self::EmailFailed, self::TransactionalSent, self::TransactionalFailed => 3,
            self::EmailOpened => 4,
            self::LinkClicked => 5,
            self::Bounced, self::Complained => 6,
            self::Unsubscribed, self::LeftLists => 7,
        };
    }
}
