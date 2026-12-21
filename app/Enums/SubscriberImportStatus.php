<?php

namespace App\Enums;

enum SubscriberImportStatus: string
{
    /**
     * Waiting for a queue worker.
     */
    case Queued = 'queued';

    /**
     * The rows are being read and stored.
     */
    case Processing = 'processing';

    /**
     * Every row was handled; the counts tell how.
     */
    case Completed = 'completed';

    /**
     * Stopped by an error; the rows handled before it are kept.
     */
    case Failed = 'failed';

    /**
     * Whether the import has not finished yet, so its page keeps polling.
     */
    public function isRunning(): bool
    {
        return in_array($this, [self::Queued, self::Processing], true);
    }

    public function label(): string
    {
        return __('subscriber_imports.statuses.'.$this->value);
    }

    /**
     * The badge color the status is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Queued => 'neutral',
            self::Processing => 'amber',
            self::Completed => 'green',
            self::Failed => 'red',
        };
    }
}
