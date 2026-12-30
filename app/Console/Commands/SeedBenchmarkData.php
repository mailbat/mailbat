<?php

namespace App\Console\Commands;

use App\Models\Subscriber;
use Database\Seeders\BenchmarkSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills an empty database with the data of a large installation (see BenchmarkSeeder), to measure the speed of Mailbat
 * on it. It refuses to run in production and on a database that already has subscribers, so it never mixes made-up
 * subscribers into real ones: run php artisan migrate:fresh first.
 */
#[Signature('mailbat:benchmark-seed
    {--subscribers=100000 : The number of subscribers}
    {--campaigns=24 : The number of past newsletters, one every two weeks}
    {--seed=1 : The random seed: the same seed and sizes give the same data}')]
#[Description('Fill an empty database with the data of a large installation, for performance tests')]
class SeedBenchmarkData extends Command
{
    private const int MAX_SUBSCRIBERS = 5_000_000;

    private const int MAX_CAMPAIGNS = 200;

    /**
     * The tables whose row counts are reported at the end.
     */
    private const array COUNTED_TABLES = ['subscribers', 'mailing_list_subscriber', 'campaign_recipients', 'campaign_deliveries', 'campaign_clicks', 'bounce_events', 'webhook_deliveries'];

    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('The benchmark data is not created in production.');

            return self::FAILURE;
        }

        $subscriberCount = $this->integerOption('subscribers', 1, self::MAX_SUBSCRIBERS);
        $campaignCount = $this->integerOption('campaigns', 0, self::MAX_CAMPAIGNS);
        $randomSeed = $this->integerOption('seed', 0, PHP_INT_MAX);

        if (is_null($subscriberCount) || is_null($campaignCount) || is_null($randomSeed)) {
            return self::FAILURE;
        }

        if (Subscriber::query()->exists()) {
            $this->components->error('The database already has subscribers. Run php artisan migrate:fresh first.');

            return self::FAILURE;
        }

        $startedAt = microtime(true);

        $seeder = new BenchmarkSeeder($subscriberCount, $campaignCount, $randomSeed);
        $seeder->setContainer($this->laravel)->setCommand($this);
        $seeder->__invoke();

        $this->newLine();

        foreach (self::COUNTED_TABLES as $table) {
            $this->components->twoColumnDetail($table, number_format(DB::table($table)->count()));
        }

        $this->components->twoColumnDetail('Time', sprintf('%.1f s', microtime(true) - $startedAt));
        $this->components->twoColumnDetail('Peak memory', sprintf('%.0f MB', memory_get_peak_usage(true) / 1024 / 1024));
        $this->components->info('The benchmark data is ready. Sign in as admin@admin.com with the password admin.');

        return self::SUCCESS;
    }

    /**
     * The value of a whole-number option within the given range, or null after reporting a wrong value.
     */
    private function integerOption(string $name, int $min, int $max): ?int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        if ($value === false) {
            $this->components->error("--{$name} must be a whole number from {$min} to ".number_format($max).'.');

            return null;
        }

        return $value;
    }
}
