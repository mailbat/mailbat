<?php

namespace Database\Factories;

use App\Enums\ApiAbility;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApiToken>
 */
class ApiTokenFactory extends Factory
{
    /**
     * Define the model's default state: a token with every ability. Its plain text is not known; issue one with
     * ApiToken::issue() to call the API with.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainText = ApiToken::PREFIX.Str::random(40);

        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'token_hash' => ApiToken::hash($plainText),
            'token_hint' => substr($plainText, -4),
            'abilities' => ApiAbility::values(),
            'expires_at' => null,
            'last_used_at' => null,
        ];
    }

    /**
     * A token that is expired.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => ['expires_at' => now()->subMinute()]);
    }
}
