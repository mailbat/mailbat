<?php

namespace Database\Factories;

use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Models\BounceEvent;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BounceEvent>
 */
class BounceEventFactory extends Factory
{
    /**
     * A hard bounce of a subscriber, reported by Amazon SES.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscriber_id' => Subscriber::factory(),
            'provider' => BounceProvider::Ses,
            'provider_event_id' => fake()->uuid(),
            'type' => BounceType::Hard,
            'email' => fn (array $attributes): string => Subscriber::query()->whereKey($attributes['subscriber_id'])->value('email') ?? fake()->safeEmail(),
            'reason' => 'smtp; 550 5.1.1 user unknown',
            'occurred_at' => now(),
        ];
    }

    public function soft(): static
    {
        return $this->state(['type' => BounceType::Soft, 'reason' => 'smtp; 452 4.2.2 mailbox full']);
    }

    public function complaint(): static
    {
        return $this->state(['type' => BounceType::Complaint, 'reason' => 'abuse']);
    }
}
