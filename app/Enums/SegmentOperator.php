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

    /**
     * A number greater than the value (a custom attribute).
     */
    case GreaterThan = 'greater_than';

    case LessThan = 'less_than';

    /**
     * A date within the last given number of days, today included.
     */
    case WithinLastDays = 'within_last_days';

    /**
     * A date more than the given number of days ago.
     */
    case MoreThanDaysAgo = 'more_than_days_ago';

    /**
     * Opened a campaign email within the last given number of days.
     */
    case OpenedWithinDays = 'opened_within_days';

    /**
     * Got a campaign email before the last given number of days, and opened none since: an inactive subscriber. One who
     * got their first email since then is not counted, as they have not had the time to open one.
     */
    case NotOpenedWithinDays = 'not_opened_within_days';

    case ClickedWithinDays = 'clicked_within_days';

    case NotClickedWithinDays = 'not_clicked_within_days';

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

    /**
     * Whether the value is a number of days.
     */
    public function takesDays(): bool
    {
        return in_array($this, [
            self::WithinLastDays, self::MoreThanDaysAgo, self::OpenedWithinDays, self::NotOpenedWithinDays,
            self::ClickedWithinDays, self::NotClickedWithinDays,
        ], true);
    }

    /**
     * Whether the value is a number to compare with.
     */
    public function takesNumber(): bool
    {
        return in_array($this, [self::GreaterThan, self::LessThan], true);
    }

    /**
     * Whether the value is a date (Y-m-d).
     */
    public function takesDate(): bool
    {
        return in_array($this, [self::Before, self::After], true);
    }
}
