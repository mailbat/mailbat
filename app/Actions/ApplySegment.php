<?php

namespace App\Actions;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\SegmentField;
use App\Enums\SegmentMatch;
use App\Enums\SegmentOperator;
use App\Models\Campaign;
use App\Models\Segment;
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
            && ($operator->isWithoutValue() || $value !== '');

        if (! $isUnderstood) {
            $query->whereRaw('1 = 0');

            return;
        }

        match (true) {
            $field->isText() => $this->applyTextCondition($query, $field, $operator, $value, (string) ($condition['key'] ?? '')),
            $field === SegmentField::List => $this->applyListCondition($query, $operator, $value),
            $field === SegmentField::Campaign => $this->applyCampaignCondition($query, $operator, $value),
            default => $this->applyDateCondition($query, $operator, $value),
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
     * @param  Builder<Subscriber>  $query
     */
    private function applyDateCondition(Builder $query, SegmentOperator $operator, string $date): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $query->whereRaw('1 = 0');

            return;
        }

        match ($operator) {
            SegmentOperator::Before => $query->whereDate('subscribers.created_at', '<', $date),
            default => $query->whereDate('subscribers.created_at', '>', $date),
        };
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
