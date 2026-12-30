<?php

namespace App\Enums;

/**
 * The outcome of sending one email of a campaign to one subscriber.
 */
enum CampaignDeliveryStatus: string
{
    /**
     * Being handed over to the mail server: recorded before the sending, so a job retried after an interrupted attempt
     * does not send the email again.
     */
    case Sending = 'sending';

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
