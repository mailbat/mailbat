<?php

namespace App\Enums;

/**
 * How the conditions of a segment combine.
 */
enum SegmentMatch: string
{
    /**
     * A subscriber has to meet every condition.
     */
    case All = 'all';

    /**
     * A subscriber has to meet at least one condition.
     */
    case Any = 'any';

    public function label(): string
    {
        return __('segments.match.'.$this->value);
    }
}
