<?php

namespace Database\Factories;

use App\Enums\CustomFieldType;
use App\Models\CustomField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomField>
 */
class CustomFieldFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->lexify('field_????????'),
            'label' => fake()->unique()->words(2, true),
            'type' => CustomFieldType::Text,
        ];
    }

    /**
     * A field holding a value of the given type.
     */
    public function ofType(CustomFieldType $type): static
    {
        return $this->state(fn (array $attributes) => ['type' => $type]);
    }
}
