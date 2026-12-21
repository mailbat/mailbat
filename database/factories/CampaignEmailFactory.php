<?php

namespace Database\Factories;

use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignEmail>
 */
class CampaignEmailFactory extends Factory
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
            'position' => fn (array $attributes): int => CampaignEmail::query()
                ->where('campaign_id', $attributes['campaign_id'])
                ->max('position') + 1,
            'subject' => rtrim(fake()->sentence(4), '.'),
            'body' => fake()->paragraphs(2, true),
            'delay_value' => fake()->numberBetween(1, 7),
            'delay_unit' => DelayUnit::Days,
        ];
    }

    /**
     * Indicate that the email is put together from blocks in the drag and drop editor.
     *
     * @param  list<array<string, mixed>>|null  $blocks
     */
    public function blocks(?array $blocks = null): static
    {
        return $this->state(fn (array $attributes) => [
            'format' => EmailFormat::Blocks,
            'body' => '',
            'blocks' => $blocks ?? [
                ['id' => 'b1', 'type' => 'heading', 'text' => 'Welcome!', 'level' => 1, 'align' => 'left'],
                ['id' => 'b2', 'type' => 'text', 'text' => 'Glad to have you **here**.', 'align' => 'left'],
                ['id' => 'b3', 'type' => 'button', 'label' => 'Visit the shop', 'url' => 'https://example.com/shop', 'align' => 'center'],
            ],
        ]);
    }

    /**
     * Indicate that the email is sent after the given wait.
     */
    public function after(int $amount, DelayUnit $unit): static
    {
        return $this->state(fn (array $attributes) => [
            'delay_value' => $amount,
            'delay_unit' => $unit,
        ]);
    }
}
