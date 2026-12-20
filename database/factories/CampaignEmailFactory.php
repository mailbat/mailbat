<?php

namespace Database\Factories;

use App\Enums\DelayUnit;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignEmail>
 */
class CampaignEmailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campaign_id' => Campaign::factory(),
            'position' => fn (array $attributes): int => CampaignEmail::query()
                ->where('campaign_id', $attributes['campaign_id'])
                ->max('position') + 1,
            'subject' => rtrim(fake()->sentence(4), '.'),
            'body' => fake()->paragraphs(2, true),
            'delay_value' => fake()->numberBetween(1, 7),
            'delay_unit' => DelayUnit::Days,
        ];
    }

    /**
     * Indicate that the email is sent after the given wait.
     */
    public function after(int $amount, DelayUnit $unit): static
    {
        return $this->state(fn (array $attributes) => [
            'delay_value' => $amount,
            'delay_unit' => $unit,
        ]);
    }
}
