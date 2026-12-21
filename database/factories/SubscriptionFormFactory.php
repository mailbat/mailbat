<?php

namespace Database\Factories;

use App\Enums\SubscriptionFormType;
use App\Models\MailingList;
use App\Models\SubscriptionForm;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionForm>
 */
class SubscriptionFormFactory extends Factory
{
    /**
     * Define the model's default state: an active hosted form that asks for the name too.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mailing_list_id' => MailingList::factory(),
            'name' => rtrim(fake()->unique()->sentence(3), '.'),
            'type' => SubscriptionFormType::Hosted,
            'heading' => fake()->sentence(4),
            'description' => fake()->optional()->sentence(),
            'button_label' => 'Feliratkozom',
            'success_message' => null,
            'collects_names' => true,
            'redirect_url' => null,
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the form is embedded into another website.
     */
    public function embedded(?string $redirectUrl = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => SubscriptionFormType::Embedded,
            'redirect_url' => $redirectUrl,
        ]);
    }

    /**
     * Indicate that the form is switched off.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }

    /**
     * Indicate that the form asks for the email address only.
     */
    public function withoutNames(): static
    {
        return $this->state(fn (array $attributes) => [
            'collects_names' => false,
        ]);
    }
}
