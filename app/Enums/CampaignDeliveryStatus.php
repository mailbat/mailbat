<?php

namespace App\Enums;

/**
 * The outcome of sending one email of a campaign to one subscriber.
 */
enum CampaignDeliveryStatus: string
{
    /**
     * Handed over to the mail server.
     */
    case Sent = 'sent';

    /**
     * Could not be sent, even after the retries.
     */
    case Failed = 'failed';

    public function label(): string
    {
        return __('campaigns.delivery_statuses.'.$this->value);
    }
}
