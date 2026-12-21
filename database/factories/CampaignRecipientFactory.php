<?php

namespace Database\Factories;

use App\Enums\CampaignRecipientStatus;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignRecipient>
 */
class CampaignRecipientFactory extends Factory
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
            'subscriber_id' => Subscriber::factory(),
            'status' => CampaignRecipientStatus::Active,
            'waiting_since' => now(),
        ];
    }

    /**
     * Indicate that the recipient has got every email.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CampaignRecipientStatus::Completed,
            'finished_at' => now(),
        ]);
    }

    /**
     * Indicate that the recipient dropped out of the campaign.
     */
    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CampaignRecipientStatus::Cancelled,
            'finished_at' => now(),
        ]);
    }
}
