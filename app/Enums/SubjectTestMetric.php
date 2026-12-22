<?php

namespace App\Enums;

/**
 * What decides which subject of a broadcast email's A/B test wins.
 */
enum SubjectTestMetric: string
{
    /**
     * The share of the test emails that were opened.
     */
    case Opens = 'opens';

    /**
     * The share of the test emails in which a link was clicked.
     */
    case Clicks = 'clicks';

    public function label(): string
    {
        return __('campaigns.subject_test.metrics.'.$this->value);
    }

    /**
     * The delivery column whose filled rows count as a success.
     */
    public function deliveryColumn(): string
    {
        return match ($this) {
            self::Opens => 'opened_at',
            self::Clicks => 'clicked_at',
        };
    }
}
