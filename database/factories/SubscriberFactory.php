<?php

namespace Database\Factories;

use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscriber>
 */
class SubscriberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'status' => SubscriberStatus::Subscribed,
            'attributes' => [
                'company' => fake()->company(),
                'city' => fake()->city(),
            ],
        ];
    }

    /**
     * Indicate that the subscriber has not confirmed the address yet.
     */
    public function unconfirmed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SubscriberStatus::Unconfirmed,
        ]);
    }

    /**
     * Indicate that the subscriber has unsubscribed.
     */
    public function unsubscribed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SubscriberStatus::Unsubscribed,
        ]);
    }

    /**
     * Indicate that mail to the subscriber could not be delivered.
     */
    public function bounced(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SubscriberStatus::Bounced,
        ]);
    }

    /**
     * Indicate that only the email address of the subscriber is known.
     */
    public function withoutDetails(): static
    {
        return $this->state(fn (array $attributes) => [
            'first_name' => null,
            'last_name' => null,
            'attributes' => null,
        ]);
    }
}
