<?php

namespace App\Enums;

/**
 * Where a subscriber enrolled in a campaign stands.
 */
enum CampaignRecipientStatus: string
{
    /**
     * Waiting for the next email of the sequence.
     */
    case Active = 'active';

    /**
     * Has got every email of the sequence.
     */
    case Completed = 'completed';

    /**
     * Dropped out: unsubscribed, bounced or left the campaign's lists.
     */
    case Cancelled = 'cancelled';

    /**
     * Was still on their way when the campaign was stopped by hand.
     */
    case Stopped = 'stopped';

    public function label(): string
    {
        return __('campaigns.recipient_statuses.'.$this->value);
    }

    /**
     * The badge color the status is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Active => 'accent',
            self::Completed => 'green',
            self::Cancelled => 'neutral',
            self::Stopped => 'red',
        };
    }
}
