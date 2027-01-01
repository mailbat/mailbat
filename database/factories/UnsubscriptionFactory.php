<?php

namespace Database\Factories;

use App\Models\Subscriber;
use App\Models\Unsubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unsubscription>
 */
class UnsubscriptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscriber_id' => Subscriber::factory(),
        ];
    }
}
