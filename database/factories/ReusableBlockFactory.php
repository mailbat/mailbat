<?php

namespace Database\Factories;

use App\Models\ReusableBlock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReusableBlock>
 */
class ReusableBlockFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => rtrim(fake()->sentence(2, false), '.'),
            'blocks' => [
                ['id' => 'b1', 'type' => 'text', 'text' => 'Best wishes, the team', 'align' => 'left'],
                ['id' => 'b2', 'type' => 'button', 'label' => 'Visit us', 'url' => 'https://example.com', 'align' => 'center'],
            ],
        ];
    }
}
