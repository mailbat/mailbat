<?php

use App\Enums\CampaignStatus;
use App\Enums\SubscriberStatus;
use App\Jobs\SendWebhook;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

test('the benchmark data has the welcome series in its steady state and a broadcast ready to start, calling no webhook', function () {
    $this->freezeTime();
    Queue::fake([SendWebhook::class]);

    $this->artisan('mailbat:benchmark-seed', ['--subscribers' => 300, '--campaigns' => 3])->assertSuccessful();

    $welcomeSeries = Campaign::query()->where('name', 'Welcome series')->sole();
    $broadcast = Campaign::query()->where('name', 'Benchmark broadcast')->sole();
    $broadcastAudience = DB::table('subscribers')
        ->where('status', SubscriberStatus::Subscribed->value)
        ->whereExists(fn ($query) => $query->from('mailing_list_subscriber')
            ->join('mailing_lists', 'mailing_lists.id', '=', 'mailing_list_subscriber.mailing_list_id')
            ->whereColumn('mailing_list_subscriber.subscriber_id', 'subscribers.id')
            ->whereIn('mailing_lists.name', ['Newsletter', 'Customers'])
            ->whereNull('mailing_list_subscriber.unsubscribed_at'))
        ->count();
    expect(Subscriber::query()->count())->toBe(300)
        ->and(CampaignRecipient::query()->whereNotNull('queued_at')->count())->toBe(0)
        ->and(Campaign::query()->where('status', CampaignStatus::Completed)->count())->toBe(3)
        ->and($welcomeSeries->status)->toBe(CampaignStatus::Active)
        ->and($welcomeSeries->enrollNewSubscribers())->toBe(0)
        ->and($broadcast->status)->toBe(CampaignStatus::Draft)
        ->and($broadcast->start())->toBe($broadcastAudience)
        ->and($broadcastAudience)->toBeGreaterThan(0);
    Queue::assertNotPushed(SendWebhook::class);
});

test('the benchmark data is not created on a database that has subscribers', function () {
    Subscriber::factory()->create();

    $this->artisan('mailbat:benchmark-seed', ['--subscribers' => 10])
        ->expectsOutputToContain('Run php artisan migrate:fresh first')
        ->assertFailed();

    expect(Subscriber::query()->count())->toBe(1);
});

test('the benchmark data is not created in production', function () {
    $this->app->detectEnvironment(fn (): string => 'production');

    $this->artisan('mailbat:benchmark-seed', ['--subscribers' => 10])->assertFailed();

    expect(Subscriber::query()->count())->toBe(0);
});

test('the benchmark data is not created with a wrong size', function (string $option, string $value) {
    $this->artisan('mailbat:benchmark-seed', [$option => $value])
        ->expectsOutputToContain("{$option} must be a whole number")
        ->assertFailed();

    expect(Subscriber::query()->count())->toBe(0);
})->with([
    'no subscribers' => ['--subscribers', '0'],
    'too many subscribers' => ['--subscribers', '5000001'],
    'not a number' => ['--campaigns', 'many'],
]);
