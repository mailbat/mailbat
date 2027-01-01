<?php

namespace Database\Factories;

use App\Models\Sender;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sender>
 */
class SenderFactory extends Factory
{
    /**
     * Define the model's default state: an active SMTP connection without limits.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'host' => 'smtp.'.fake()->unique()->domainWord().'.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => fake()->userName(),
            'password' => 'secret',
            'is_active' => true,
        ];
    }

    /**
     * A sender that is switched off.
     */
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    /**
     * A sender with sending limits.
     */
    public function limited(?int $perMinute, ?int $perHour = null): static
    {
        return $this->state(['per_minute' => $perMinute, 'per_hour' => $perHour]);
    }
}
