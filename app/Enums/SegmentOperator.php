<?php

namespace App\Enums;

/**
 * How a condition of a segment compares its field with its value.
 */
enum SegmentOperator: string
{
    case Equals = 'equals';

    case NotEquals = 'not_equals';

    case Contains = 'contains';

    case NotContains = 'not_contains';

    case StartsWith = 'starts_with';

    case IsSet = 'is_set';

    case IsNotSet = 'is_not_set';

    case Member = 'member';

    case NotMember = 'not_member';

    /**
     * Received an email of the campaign and opened at least one.
     */
    case Opened = 'opened';

    /**
     * Received an email of the campaign and opened none.
     */
    case NotOpened = 'not_opened';

    case Clicked = 'clicked';

    case NotClicked = 'not_clicked';

    case Before = 'before';

    case After = 'after';

    public function label(): string
    {
        return __('segments.operators.'.$this->value);
    }

    /**
     * Whether the condition has no value to compare with.
     */
    public function isWithoutValue(): bool
    {
        return in_array($this, [self::IsSet, self::IsNotSet], true);
    }
}
