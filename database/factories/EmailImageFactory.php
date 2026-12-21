<?php

namespace Database\Factories;

use App\Models\EmailImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailImage>
 */
class EmailImageFactory extends Factory
{
    /**
     * Define the model's default state. Only the record: tests that need the file use storeUpload().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'disk' => EmailImage::DISK,
            'path' => EmailImage::DIRECTORY.'/'.fake()->unique()->regexify('[a-zA-Z0-9]{40}').'.png',
            'name' => fake()->words(2, true),
            'mime_type' => 'image/png',
            'size' => fake()->numberBetween(10_000, 900_000),
            'width' => 600,
            'height' => 300,
        ];
    }
}
