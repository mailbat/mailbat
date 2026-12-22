<?php

namespace Database\Factories;

use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignClick>
 */
class CampaignClickFactory extends Factory
{
    /**
     * Define the model's default state. The campaign follows the delivery.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campaign_delivery_id' => CampaignDelivery::factory(),
            'campaign_id' => fn (array $attributes): int => CampaignDelivery::query()->whereKey($attributes['campaign_delivery_id'])->firstOrFail()->campaign_id,
            'url' => fake()->url(),
            'clicked_at' => now(),
        ];
    }
}
