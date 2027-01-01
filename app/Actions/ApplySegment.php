<?php

namespace App\Actions;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\SegmentField;
use App\Enums\SegmentMatch;
use App\Enums\SegmentOperator;
use App\Enums\SubscriberStatus;
use App\Models\Campaign;
use App\Models\Segment;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Grammar;

/**
 * Narrows a query of subscribers down to the members of a segment.
 *
 * A segment without conditions, and a condition that cannot be understood (an unknown field, an operator that does
 * not fit the field, a missing value), match nobody: a damaged segment must narrow a campaign's audience, never
 * widen it.
 */
class ApplySegment
{
    /**
     * The character that escapes "%" and "_" in the patterns of the "like" comparisons.
     */
    private const string LIKE_ESCAPE = '!';

    /**
     * The most days a relative condition can look back.
     */
    public const int MAX_DAYS = 36500;

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    public function __invoke(Builder $query, Segment $segment): Builder
    {
        $conditions = $segment->conditions;

        if ($conditions === []) {
            return $query->whereRaw('1 = 0');
        }

        $boolean = $segment->match === SegmentMatch::Any ? 'or' : 'and';

        return $query->where(function (Builder $group) use ($conditions, $boolean): void {
            foreach ($conditions as $condition) {
                $group->where(fn (Builder $conditionQuery) => $this->applyCondition($conditionQuery, $condition), null, null, $boolean);
            }
        });
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @param  array<string, mixed>  $condition
     */
    private function applyCondition(Builder $query, array $condition): void
    {
        $field = SegmentField::tryFrom((string) ($condition['field'] ?? ''));
        $operator = SegmentOperator::tryFrom((string) ($condition['operator'] ?? ''));
        $value = isset($condition['value']) ? trim((string) $condition['value']) : '';

        $isUnderstood = $field && $operator
            && in_array($operator, $field->operators(), true)
            && ($operator->isWithoutValue() || $value !== '')
            && self::valueFits($field, $operator, $value);

        if (! $isUnderstood) {
            $query->whereRaw('1 = 0');

            return;
        }

        match (true) {
            $field === SegmentField::Attribute && ($operator->takesNumber() || $operator->takesDate() || $operator->takesDays()) => $this->applyAttributeComparison($query, $operator, $value, (string) ($condition['key'] ?? '')),
            $field->isText() => $this->applyTextCondition($query, $field, $operator, $value, (string) ($condition['key'] ?? '')),
            $field === SegmentField::List => $this->applyListCondition($query, $operator, $value),
            $field === SegmentField::Campaign => $this->applyCampaignCondition($query, $operator, $value),
            $field === SegmentField::Status => $operator === SegmentOperator::Equals
                ? $query->where('subscribers.status', $value)
                : $query->where('subscribers.status', '!=', $value),
            $field === SegmentField::Activity => $this->applyActivityCondition($query, $operator, (int) $value),
            default => $this->applyDateCondition($query, $operator, $value),
        };
    }

    /**
     * Whether the value is of the kind the operator compares with: a number, a number of days, a date, a status.
     */
    public static function valueFits(SegmentField $field, SegmentOperator $operator, string $value): bool
    {
        return match (true) {
            $operator->isWithoutValue() => true,
            $operator->takesDays() => preg_match('/^\d{1,5}$/', $value) === 1 && (int) $value >= 1 && (int) $value <= self::MAX_DAYS,
            $operator->takesNumber() => is_numeric($value),
            $operator->takesDate() => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
            $field === SegmentField::Status => SubscriberStatus::tryFrom($value) !== null,
            default => true,
        };
    }

    /**
     * @param  Builder<Subscriber>  $query
     */
    private function applyTextCondition(Builder $query, SegmentField $field, SegmentOperator $operator, string $value, string $key): void
    {
        if ($field === SegmentField::Attribute) {
            if (! self::isValidAttributeKey($key)) {
                $query->whereRaw('1 = 0');

                return;
            }

            $column = 'subscribers.attributes->'.$key;
        } else {
            $column = 'subscribers.'.$field->value;
        }

        match ($operator) {
            SegmentOperator::Equals => $query->where($column, $value),
            SegmentOperator::NotEquals => $query->where(fn (Builder $inner) => $inner->where($column, '!=', $value)->orWhereNull($column)),
            SegmentOperator::Contains => $this->whereLike($query, $column, '%'.$this->escapeLike($value).'%'),
            SegmentOperator::NotContains => $query->where(fn (Builder $inner) => $this->whereLike($inner, $column, '%'.$this->escapeLike($value).'%', negate: true)->orWhereNull($column)),
            SegmentOperator::StartsWith => $this->whereLike($query, $column, $this->escapeLike($value).'%'),
            SegmentOperator::IsSet => $query->whereNotNull($column)->where($column, '!=', ''),
            SegmentOperator::IsNotSet => $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhere($column, '')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * @param  Builder<Subscriber>  $query
     */
    private function applyListCondition(Builder $query, SegmentOperator $operator, string $listUuid): void
    {
        $isOnList = fn (Builder $lists) => $lists->where('mailing_lists.uuid', $listUuid);

        match ($operator) {
            SegmentOperator::Member => $query->whereHas('mailingLists', $isOnList),
            default => $query->whereDoesntHave('mailingLists', $isOnList),
        };
    }

    /**
     * "Opened" and "clicked" look at every email of the campaign the subscriber got; the "not" versions only apply to
     * those who did get at least one, so a subscriber the campaign never reached is not "a non-opener". A campaign that
     * no longer exists reached nobody.
     *
     * The campaign is looked up first, so the database finds the subscriber's recipient row by the unique index of the
     * campaign and the subscriber, instead of reading every campaign the subscriber was ever sent: on a hundred
     * thousand subscribers that halves the time.
     *
     * @param  Builder<Subscriber>  $query
     */
    private function applyCampaignCondition(Builder $query, SegmentOperator $operator, string $campaignUuid): void
    {
        $campaignId = Campaign::query()->where('uuid', $campaignUuid)->value('id');

        if ($campaignId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $trackedColumn = in_array($operator, [SegmentOperator::Opened, SegmentOperator::NotOpened], true) ? 'opened_at' : 'clicked_at';
        $didIt = in_array($operator, [SegmentOperator::Opened, SegmentOperator::Clicked], true);

        $query->whereHas('campaignRecipients', function (Builder $recipients) use ($campaignId, $trackedColumn, $didIt): void {
            $recipients->where('campaign_recipients.campaign_id', $campaignId);

            if ($didIt) {
                $recipients->whereHas('deliveries', fn (Builder $deliveries) => $deliveries->whereNotNull($trackedColumn));

                return;
            }

            $recipients
                ->whereHas('deliveries', fn (Builder $deliveries) => $deliveries->where('status', CampaignDeliveryStatus::Sent))
                ->whereDoesntHave('deliveries', fn (Builder $deliveries) => $deliveries->whereNotNull($trackedColumn));
        });
    }

    /**
     * When the subscriber was added: before or after a date, within the last days or more days ago.
     *
     * @param  Builder<Subscriber>  $query
     */
    private function applyDateCondition(Builder $query, SegmentOperator $operator, string $value): void
    {
        match ($operator) {
            SegmentOperator::Before => $query->whereDate('subscribers.created_at', '<', $value),
            SegmentOperator::After => $query->whereDate('subscribers.created_at', '>', $value),
            SegmentOperator::WithinLastDays => $query->where('subscribers.created_at', '>=', now()->subDays((int) $value)),
            default => $query->where('subscribers.created_at', '<', now()->subDays((int) $value)),
        };
    }

    /**
     * A custom attribute compared as a number, or as a date written as Y-m-d (the way date fields keep it). A value
     * that is not a number (or not such a date) matches none of these conditions.
     *
     * @param  Builder<Subscriber>  $query
     */
    private function applyAttributeComparison(Builder $query, SegmentOperator $operator, string $value, string $key): void
    {
        if (! self::isValidAttributeKey($key)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $column = 'subscribers.attributes->'.$key;

        if ($operator->takesNumber()) {
            // The bound value is cast too: SQLite binds it as text, which it would order after every number.
            $this->whereNumber($query, $column, $operator === SegmentOperator::GreaterThan ? '>' : '<', $value);

            return;
        }

        // Only a Y-m-d date (possibly with a time after it) is compared: as text, which orders such dates rightly.
        $this->whereLike($query, $column, '____-__-__%');
        $today = today(Setting::timezone())->toDateString();
        $daysAgo = fn (): string => today(Setting::timezone())->subDays((int) $value)->toDateString();

        match ($operator) {
            SegmentOperator::Before => $query->where($column, '<', $value),
            SegmentOperator::After => $query->where($column, '>', $value.'~'),
            SegmentOperator::WithinLastDays => $query->where($column, '>=', $daysAgo())->where($column, '<=', $today.'~'),
            default => $query->where($column, '<', $daysAgo()),
        };
    }

    /**
     * Whether the subscriber opened (or clicked in) a campaign email within the last days. The "not" versions only count
     * those who got an email before that time: they had the time to open it. The first opening of each email counts.
     *
     * @param  Builder<Subscriber>  $query
     */
    private function applyActivityCondition(Builder $query, SegmentOperator $operator, int $days): void
    {
        $since = now()->subDays($days);
        $column = in_array($operator, [SegmentOperator::OpenedWithinDays, SegmentOperator::NotOpenedWithinDays], true) ? 'opened_at' : 'clicked_at';
        $didItSince = fn (Builder $recipients) => $recipients->whereHas('deliveries', fn (Builder $deliveries) => $deliveries->where($column, '>=', $since));

        if (in_array($operator, [SegmentOperator::OpenedWithinDays, SegmentOperator::ClickedWithinDays], true)) {
            $query->whereHas('campaignRecipients', $didItSince);

            return;
        }

        $query
            ->whereHas('campaignRecipients', fn (Builder $recipients) => $recipients->whereHas('deliveries', fn (Builder $deliveries) => $deliveries
                ->where('status', CampaignDeliveryStatus::Sent)
                ->where('sent_at', '<', $since)))
            ->whereDoesntHave('campaignRecipients', $didItSince);
    }

    /**
     * Compare a JSON attribute as a number; one that holds no number matches neither way. Only the column, wrapped by
     * the query's own grammar (the key was checked by isValidAttributeKey()), and constant SQL are put into the
     * condition; the number is a binding, cast too, as SQLite binds it as text, which it orders after every number.
     *
     * @param  Builder<Subscriber>  $query
     * @param  '>'|'<'  $comparison
     */
    private function whereNumber(Builder $query, string $column, string $comparison, string $number): void
    {
        $driver = $query->getModel()->getConnection()->getDriverName();

        $condition = new class($column, $comparison, $driver) implements Expression
        {
            public function __construct(private string $column, private string $comparison, private string $driver) {}

            public function getValue(Grammar $grammar): string
            {
                $value = $grammar->wrap($this->column);

                // MySQL reads a backslash in a string as an escape, so the one of the pattern is doubled there.
                return match ($this->driver) {
                    'mysql', 'mariadb' => "(case when {$value} regexp '^-?[0-9]+(\\\\.[0-9]+)?$' then cast({$value} as decimal(30, 10)) end) {$this->comparison} cast(? as decimal(30, 10))",
                    'pgsql' => "(case when {$value} ~ '^-?[0-9]+(\\.[0-9]+)?$' then cast({$value} as numeric) end) {$this->comparison} cast(? as numeric)",
                    default => "(case when trim({$value}) <> '' and trim({$value}) not glob '*[^0-9.-]*' and trim({$value}) glob '*[0-9]*' then cast({$value} as real) end) {$this->comparison} cast(? as real)",
                };
            }
        };

        $query->whereRaw($condition, [$number]);
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function whereLike(Builder $query, string $column, string $pattern, bool $negate = false): Builder
    {
        // Only the column, wrapped by the query's own grammar, and constants are put into the SQL; the pattern is a
        // binding. The escape character is set explicitly, as the databases differ in their default.
        $condition = new class($column, $negate, self::LIKE_ESCAPE) implements Expression
        {
            public function __construct(private string $column, private bool $negate, private string $escape) {}

            public function getValue(Grammar $grammar): string
            {
                return $grammar->wrap($this->column).($this->negate ? ' not' : '')." like ? escape '{$this->escape}'";
            }
        };

        return $query->whereRaw($condition, [$pattern]);
    }

    private function escapeLike(string $value): string
    {
        return str_replace([self::LIKE_ESCAPE, '%', '_'], [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'], $value);
    }

    /**
     * Whether the name of a custom attribute is safe to put into a JSON path.
     */
    public static function isValidAttributeKey(string $key): bool
    {
        return preg_match('/^[\p{L}\p{N} _-]{1,64}$/u', $key) === 1;
    }
}
