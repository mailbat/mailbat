<?php

namespace App\Models;

use App\Actions\ApplySegment;
use App\Enums\SegmentMatch;
use App\Enums\SubscriberStatus;
use Database\Factories\SegmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A saved filter of the subscribers: conditions on their data (name, email, custom attributes, lists) and behaviour
 * (opened or clicked a campaign), combined with "all" or "any". A campaign can be limited to a segment of its lists.
 *
 * A condition is an array of "field" (a SegmentField value), "key" (the attribute's name, for the attribute field only),
 * "operator" (a SegmentOperator value) and "value" (a string; null where the operator needs none).
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property SegmentMatch $match
 * @property list<array{field: string, key?: string|null, operator: string, value?: string|null}> $conditions
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Campaign> $campaigns
 */
#[Fillable(['name', 'match', 'conditions'])]
class Segment extends Model
{
    /** @use HasFactory<SegmentFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'match' => 'all',
        'conditions' => '[]',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'match' => SegmentMatch::class,
            'conditions' => 'array',
        ];
    }

    /**
     * The uuid is the public identifier in the URLs; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The campaigns limited to the segment.
     *
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    /**
     * The subscribed subscribers who meet the conditions right now.
     *
     * @return Builder<Subscriber>
     */
    public function subscribers(): Builder
    {
        return $this->constrain(Subscriber::query()->where('subscribers.status', SubscriberStatus::Subscribed));
    }

    /**
     * Narrow a query of subscribers down to those who meet the conditions.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    public function constrain(Builder $query): Builder
    {
        return app(ApplySegment::class)($query, $this);
    }

    /**
     * Whether the segment can be deleted: not while a campaign is limited to it, as that campaign would reach everyone
     * on its lists.
     */
    public function canBeDeleted(): bool
    {
        return $this->campaigns()->doesntExist();
    }
}
