<?php

namespace Database\Factories;

use App\Models\EmailLayout;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailLayout>
 */
class EmailLayoutFactory extends Factory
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
            'html' => '<!DOCTYPE html><html><head><style>.frame { background-color: #fafafa; }</style></head><body><div class="frame">'.EmailLayout::CONTENT_TAG.'</div></body></html>',
            'is_default' => false,
        ];
    }

    /**
     * Indicate that the layout is the one of the emails that choose none.
     */
    public function default(): static
    {
        return $this->state(fn (array $attributes) => ['is_default' => true]);
    }
}
