<?php

namespace Database\Factories;

use App\Enums\ImportDuplicateStrategy;
use App\Enums\SubscriberImportStatus;
use App\Models\SubscriberImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriberImport>
 */
class SubscriberImportFactory extends Factory
{
    /**
     * Define the model's default state: a queued import of a file with an email and a first name column, onto no list.
     * Give it a file_path pointing to a file on SubscriberImport::DISK to run it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'status' => SubscriberImportStatus::Queued,
            'file_name' => 'subscribers.csv',
            'file_path' => null,
            'delimiter' => ',',
            'columns' => [
                ['header' => 'email', 'target' => 'email'],
                ['header' => 'first_name', 'target' => 'first_name'],
            ],
            'mailing_list_ids' => [],
            'duplicate_strategy' => ImportDuplicateStrategy::Skip,
            'sends_confirmation' => false,
            'total_rows' => 0,
        ];
    }

    /**
     * Indicate that the import has finished.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SubscriberImportStatus::Completed,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
