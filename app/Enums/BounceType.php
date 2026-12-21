<?php

namespace App\Enums;

/**
 * What a mail provider reported about an email it could not deliver, or that its recipient marked as spam.
 */
enum BounceType: string
{
    /**
     * The address does not exist or refuses mail for good: no more mail is sent to it.
     */
    case Hard = 'hard';

    /**
     * A temporary failure, e.g. a full mailbox. A few in a row (see Subscriber::SOFT_BOUNCE_LIMIT) count as a hard one.
     */
    case Soft = 'soft';

    /**
     * The recipient marked the email as spam: they are unsubscribed.
     */
    case Complaint = 'complaint';

    public function label(): string
    {
        return __('bounces.types.'.$this->value);
    }

    /**
     * The badge color the type is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Hard => 'red',
            self::Soft => 'amber',
            self::Complaint => 'neutral',
        };
    }
}
