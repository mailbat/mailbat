<?php

namespace Database\Factories;

use App\Enums\CampaignDeliveryStatus;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignDelivery>
 */
class CampaignDeliveryFactory extends Factory
{
    /**
     * Define the model's default state. The campaign and the subject follow the email.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campaign_email_id' => CampaignEmail::factory(),
            'campaign_id' => fn (array $attributes): int => CampaignEmail::query()->whereKey($attributes['campaign_email_id'])->firstOrFail()->campaign_id,
            'campaign_recipient_id' => fn (array $attributes): int => CampaignRecipient::factory()->create(['campaign_id' => $attributes['campaign_id']])->id,
            'subject' => fn (array $attributes): string => CampaignEmail::query()->whereKey($attributes['campaign_email_id'])->firstOrFail()->subject,
            'status' => CampaignDeliveryStatus::Sent,
            // A few minutes ago: an open or a click right after the sending would be taken for a machine's.
            'sent_at' => now()->subMinutes(5),
        ];
    }

    /**
     * Indicate that the recipient opened the email.
     */
    public function opened(int $times = 1): static
    {
        return $this->state(fn (array $attributes) => [
            'opened_at' => now(),
            'open_count' => $times,
        ]);
    }

    /**
     * Indicate that the email is being handed over to the mail server, or that the attempt was interrupted while it was.
     */
    public function sending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CampaignDeliveryStatus::Sending,
        ]);
    }

    /**
     * Indicate that the email could not be sent.
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CampaignDeliveryStatus::Failed,
            'error' => 'Connection refused',
        ]);
    }
}
