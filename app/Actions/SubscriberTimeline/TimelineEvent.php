<?php

namespace App\Actions\SubscriberTimeline;

use App\Enums\SubscriberEventType;
use Carbon\CarbonInterface;

/**
 * One event on the timeline of a subscriber.
 */
final readonly class TimelineEvent
{
    /**
     * @param  string  $key  Unique among the events of the subscriber, for wire:key.
     * @param  string  $title  What happened, in a sentence.
     * @param  string|null  $detail  More about it: the subject, the link, the reason.
     * @param  string|null  $campaignUuid  The campaign it happened in, to link its statistics.
     */
    public function __construct(
        public string $key,
        public SubscriberEventType $type,
        public CarbonInterface $occurredAt,
        public string $title,
        public ?string $detail = null,
        public ?string $campaignUuid = null,
    ) {}
}
