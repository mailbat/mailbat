<?php

namespace Database\Factories;

use App\Models\MailingList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailingList>
 */
class MailingListFactory extends Factory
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
            'description' => fake()->optional()->sentence(),
            'requires_double_opt_in' => false,
            'is_archived' => false,
        ];
    }

    /**
     * Indicate that subscribing to the list has to be confirmed by email.
     */
    public function doubleOptIn(): static
    {
        return $this->state(fn (array $attributes) => [
            'requires_double_opt_in' => true,
        ]);
    }

    /**
     * Indicate that the list is archived.
     */
    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_archived' => true,
        ]);
    }
}
