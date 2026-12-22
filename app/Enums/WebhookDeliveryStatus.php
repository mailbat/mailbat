<?php

namespace App\Enums;

enum WebhookDeliveryStatus: string
{
    /**
     * Waiting to be sent, or to be sent again after a failed attempt.
     */
    case Pending = 'pending';

    /**
     * The receiver answered with a 2xx status.
     */
    case Succeeded = 'succeeded';

    /**
     * Every attempt failed.
     */
    case Failed = 'failed';

    public function label(): string
    {
        return __('webhooks.delivery_statuses.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'amber',
            self::Succeeded => 'green',
            self::Failed => 'red',
        };
    }
}
