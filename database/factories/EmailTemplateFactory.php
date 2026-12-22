<?php

namespace Database\Factories;

use App\Enums\EmailFormat;
use App\Models\EmailTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailTemplate>
 */
class EmailTemplateFactory extends Factory
{
    /**
     * Define the model's default state: a template put together from blocks.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => rtrim(fake()->sentence(3, false), '.'),
            'description' => fake()->sentence(),
            'subject' => rtrim(fake()->sentence(4), '.'),
            'format' => EmailFormat::Blocks,
            'body' => '',
            'blocks' => [
                ['id' => 'b1', 'type' => 'heading', 'text' => 'Hello!', 'level' => 1, 'align' => 'left'],
                ['id' => 'b2', 'type' => 'text', 'text' => 'Some **news** for you.', 'align' => 'left'],
            ],
        ];
    }

    /**
     * Indicate that the template is written in Markdown.
     */
    public function markdown(string $body = "# Hello!\n\nSome news for you."): static
    {
        return $this->state(fn (array $attributes) => [
            'format' => EmailFormat::Markdown,
            'body' => $body,
            'blocks' => null,
        ]);
    }
}
