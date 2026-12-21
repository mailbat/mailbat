<?php

namespace App\Enums;

/**
 * How a campaign walks its subscribers through the sequence.
 */
enum CampaignType: string
{
    /**
     * Every subscriber goes through the whole sequence from the first email, at their own pace, counted from when
     * they were enrolled; subscribers who join the lists later start from the beginning too. Runs until stopped.
     */
    case Drip = 'drip';

    /**
     * The emails go out at fixed times counted from the start of the campaign, to everyone on the lists at that time;
     * later subscribers only get the emails still to come. Completed after the last email.
     */
    case Broadcast = 'broadcast';

    public function label(): string
    {
        return __('campaigns.types.'.$this->value.'.label');
    }

    public function description(): string
    {
        return __('campaigns.types.'.$this->value.'.description');
    }
}
