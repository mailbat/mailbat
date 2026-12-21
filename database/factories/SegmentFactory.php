<?php

namespace Database\Factories;

use App\Enums\SegmentField;
use App\Enums\SegmentMatch;
use App\Enums\SegmentOperator;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Segment>
 */
class SegmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => rtrim(fake()->unique()->sentence(2), '.'),
            'match' => SegmentMatch::All,
            'conditions' => [
                ['field' => SegmentField::Email->value, 'operator' => SegmentOperator::Contains->value, 'value' => '@'],
            ],
        ];
    }

    /**
     * A segment that needs only one of its conditions to be met.
     */
    public function matchingAny(): static
    {
        return $this->state(fn (array $attributes) => ['match' => SegmentMatch::Any]);
    }

    /**
     * Set the conditions of the segment.
     *
     * @param  list<array{field: string, key?: string|null, operator: string, value?: string|null}>  $conditions
     */
    public function withConditions(array $conditions): static
    {
        return $this->state(fn (array $attributes) => ['conditions' => $conditions]);
    }
}
