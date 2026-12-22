<?php

namespace Database\Factories;

use App\Enums\WebhookEvent;
use App\Models\Webhook;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Webhook>
 */
class WebhookFactory extends Factory
{
    /**
     * Define the model's default state: an active webhook for every event.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'url' => 'https://hooks.example.com/'.fake()->unique()->lexify('????????'),
            'secret' => Webhook::generateSecret(),
            'events' => WebhookEvent::subscribableValues(),
            'is_active' => true,
        ];
    }

    /**
     * A webhook for the given events only.
     */
    public function forEvents(WebhookEvent ...$events): static
    {
        return $this->state(fn (array $attributes) => ['events' => array_map(fn (WebhookEvent $event): string => $event->value, $events)]);
    }

    /**
     * A webhook that is switched off.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
