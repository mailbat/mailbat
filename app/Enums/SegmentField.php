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
            self::Email, self::FirstName, self::LastName, self::Attribute => [
                SegmentOperator::Equals,
                SegmentOperator::NotEquals,
                SegmentOperator::Contains,
                SegmentOperator::NotContains,
                SegmentOperator::StartsWith,
                SegmentOperator::IsSet,
                SegmentOperator::IsNotSet,
            ],
            self::List => [SegmentOperator::Member, SegmentOperator::NotMember],
            self::Campaign => [
                SegmentOperator::Opened,
                SegmentOperator::NotOpened,
                SegmentOperator::Clicked,
                SegmentOperator::NotClicked,
            ],
            self::CreatedAt => [SegmentOperator::Before, SegmentOperator::After],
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
