<?php

namespace App\Enums;

/**
 * What a condition of a segment looks at.
 */
enum SegmentField: string
{
    case Email = 'email';

    case FirstName = 'first_name';

    case LastName = 'last_name';

    /**
     * A custom attribute of the subscriber (e.g. city), named by the condition's key.
     */
    case Attribute = 'attribute';

    /**
     * The mailing lists the subscriber is on; the value is the uuid of a list.
     */
    case List = 'list';

    /**
     * What the subscriber did with a campaign's emails; the value is the uuid of a campaign.
     */
    case Campaign = 'campaign';

    /**
     * When the subscriber was added; the value is a date.
     */
    case CreatedAt = 'created_at';

    /**
     * The status of the subscriber; the value is a SubscriberStatus. In a campaign only the subscribed ones count
     * anyway, so it is for the segment filter of the subscriber list.
     */
    case Status = 'status';

    /**
     * Whether the subscriber opened or clicked any campaign email lately; the value is a number of days.
     */
    case Activity = 'activity';

    /**
     * The operators of a plain text.
     *
     * @var list<SegmentOperator>
     */
    private const array TEXT_OPERATORS = [
        SegmentOperator::Equals,
        SegmentOperator::NotEquals,
        SegmentOperator::Contains,
        SegmentOperator::NotContains,
        SegmentOperator::StartsWith,
        SegmentOperator::IsSet,
        SegmentOperator::IsNotSet,
    ];

    public function label(): string
    {
        return __('segments.fields.'.$this->value);
    }

    /**
     * The operators that make sense for the field.
     *
     * @return list<SegmentOperator>
     */
    public function operators(): array
    {
        return match ($this) {
            self::Email, self::FirstName, self::LastName => self::TEXT_OPERATORS,
            // A custom attribute may hold a text, a number or a date (see CustomFieldType).
            self::Attribute => [
                ...self::TEXT_OPERATORS,
                SegmentOperator::GreaterThan,
                SegmentOperator::LessThan,
                SegmentOperator::Before,
                SegmentOperator::After,
                SegmentOperator::WithinLastDays,
                SegmentOperator::MoreThanDaysAgo,
            ],
            self::List => [SegmentOperator::Member, SegmentOperator::NotMember],
            self::Campaign => [
                SegmentOperator::Opened,
                SegmentOperator::NotOpened,
                SegmentOperator::Clicked,
                SegmentOperator::NotClicked,
            ],
            self::CreatedAt => [SegmentOperator::Before, SegmentOperator::After, SegmentOperator::WithinLastDays, SegmentOperator::MoreThanDaysAgo],
            self::Status => [SegmentOperator::Equals, SegmentOperator::NotEquals],
            self::Activity => [
                SegmentOperator::OpenedWithinDays,
                SegmentOperator::NotOpenedWithinDays,
                SegmentOperator::ClickedWithinDays,
                SegmentOperator::NotClickedWithinDays,
            ],
        };
    }

    /**
     * Whether the condition needs a key besides the value (the name of the attribute).
     */
    public function hasKey(): bool
    {
        return $this === self::Attribute;
    }

    /**
     * Whether the field is a plain text of the subscriber.
     */
    public function isText(): bool
    {
        return in_array($this, [self::Email, self::FirstName, self::LastName, self::Attribute], true);
    }
}
