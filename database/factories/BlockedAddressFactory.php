<?php

namespace Database\Factories;

use App\Models\BlockedAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlockedAddress>
 */
class BlockedAddressFactory extends Factory
{
    /**
     * Define the model's default state: a blocked domain.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'value' => fake()->unique()->domainWord().'.example',
            'reason' => null,
        ];
    }
}
