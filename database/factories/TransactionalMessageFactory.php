<?php

namespace Database\Factories;

use App\Enums\TransactionalMessageStatus;
use App\Models\EmailTemplate;
use App\Models\TransactionalMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransactionalMessage>
 */
class TransactionalMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email_template_id' => EmailTemplate::factory(),
            'to' => fake()->unique()->safeEmail(),
            'data' => [],
            'status' => TransactionalMessageStatus::Queued,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => ['status' => TransactionalMessageStatus::Sent, 'sent_at' => now(), 'data' => null]);
    }
}
