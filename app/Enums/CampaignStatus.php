<?php

namespace App\Enums;

enum CampaignStatus: string
{
    /**
     * Being put together; nothing is sent yet.
     */
    case Draft = 'draft';

    /**
     * Running: the subscribers of its lists are enrolled and get its emails when they are due.
     */
    case Active = 'active';

    /**
     * Stopped for a while: nothing is sent and the waits stand still until it is resumed.
     */
    case Paused = 'paused';

    /**
     * Finished: every recipient has got every email (or dropped out). Nothing more is sent and nobody new is enrolled.
     */
    case Completed = 'completed';

    /**
     * Stopped by hand before the end: nothing more is sent, the recipients still on their way get no more emails.
     */
    case Stopped = 'stopped';

    /**
     * Whether the campaign has ended, completed or stopped: nothing is sent and nothing can be changed any more.
     */
    public function hasEnded(): bool
    {
        return in_array($this, [self::Completed, self::Stopped], true);
    }

    /**
     * Whether the campaign can be stopped by hand: while it is running or paused.
     */
    public function canBeStopped(): bool
    {
        return in_array($this, [self::Active, self::Paused], true);
    }

    public function label(): string
    {
        return __('campaigns.statuses.'.$this->value);
    }

    /**
     * The badge color the status is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Active => 'green',
            self::Paused => 'amber',
            self::Completed => 'accent',
            self::Stopped => 'red',
        };
    }
}
