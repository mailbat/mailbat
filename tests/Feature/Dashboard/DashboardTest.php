<?php

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use App\Models\User;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
    $response->assertSee('<title>'.__('dashboard.meta.title').' - '.config('app.name').'</title>', false);
});

test('the subscriber card counts the subscribed addresses and those who signed up in the last 30 days', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    Subscriber::factory()->count(2)->create();
    Subscriber::factory()->create(['created_at' => now()->subDays(40)]);
    Subscriber::factory()->unsubscribed()->create();
    Subscriber::factory()->unconfirmed()->create();

    $component = Livewire::test('pages::dashboard-page');

    $component->assertSet('subscriberCounts', ['subscribed' => 3, 'new' => 2]);
});

test('the campaign cards count the running campaigns and the deliveries of the last 30 days', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    Campaign::factory()->count(2)->create(['status' => CampaignStatus::Active]);
    Campaign::factory()->create(['status' => CampaignStatus::Paused]);
    Campaign::factory()->create(['status' => CampaignStatus::Completed]);
    $email = CampaignEmail::factory()->create();
    CampaignDelivery::factory()->for($email, 'email')->opened()->create(['clicked_at' => now()]);
    CampaignDelivery::factory()->for($email, 'email')->opened()->create();
    CampaignDelivery::factory()->for($email, 'email')->count(2)->create();
    CampaignDelivery::factory()->for($email, 'email')->failed()->create();
    CampaignDelivery::factory()->for($email, 'email')->opened()->create(['sent_at' => now()->subDays(31)]);

    $component = Livewire::test('pages::dashboard-page');

    $component
        ->assertSet('campaignCounts', ['active' => 2, 'paused' => 1])
        ->assertSet('deliveryCounts', ['sent' => 4, 'failed' => 1, 'opened' => 2, 'clicked' => 1])
        ->assertSee(__('dashboard.stats.failed', ['count' => 1, 'rate' => 20]))
        ->assertSee('50%')
        ->assertSee(__('dashboard.stats.click_rate', ['rate' => 25]));
});

test('the list shows the running and paused campaigns with their progress', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $running = Campaign::factory()->create(['name' => 'Running campaign', 'status' => CampaignStatus::Active, 'started_at' => now()]);
    Campaign::factory()->create(['name' => 'Paused campaign', 'status' => CampaignStatus::Paused, 'started_at' => now()->subDay()]);
    Campaign::factory()->create(['name' => 'Draft campaign']);
    Campaign::factory()->create(['name' => 'Completed campaign', 'status' => CampaignStatus::Completed]);
    Campaign::factory()->create(['name' => 'Stopped campaign', 'status' => CampaignStatus::Stopped]);
    $email = CampaignEmail::factory()->for($running)->create();
    CampaignRecipient::factory()->for($running)->count(2)->create();
    CampaignRecipient::factory()->for($running)->completed()->create();
    CampaignDelivery::factory()->for($email, 'email')->opened()->create();
    CampaignDelivery::factory()->for($email, 'email')->create();
    CampaignDelivery::factory()->for($email, 'email')->failed()->create();

    $component = Livewire::test('pages::dashboard-page');

    $campaigns = $component->get('runningCampaigns');
    expect($campaigns->pluck('name')->all())->toBe(['Running campaign', 'Paused campaign']);
    // The deliveries' factory enrols a recipient of its own for each delivery: 2 + 3 active, 1 completed.
    expect($campaigns->first())
        ->recipients_in_progress_count->toBe(5)
        ->sent_count->toBe(2)
        ->opened_count->toBe(1)
        ->clicked_count->toBe(0);
    $component->assertDontSee('Draft campaign')->assertDontSee('Completed campaign')->assertDontSee('Stopped campaign');
});

test('the list says so when no campaign is running', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    Campaign::factory()->create(['status' => CampaignStatus::Completed]);

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertSee(__('dashboard.running.empty'));
});

test('the figures and the campaign list are only shown with the matching view permission', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView));

    $response = $this->get(route('dashboard'));

    $response->assertOk()
        ->assertSee('data-test="stat-subscribers"', false)
        ->assertDontSee('data-test="stat-running-campaigns"', false)
        ->assertDontSee('data-test="engagement-chart"', false)
        ->assertDontSee('data-test="running-campaigns"', false);
});

test('a user without view permissions sees no figures', function () {
    $this->actingAs(userWithPermissions());

    $response = $this->get(route('dashboard'));

    $response->assertOk()
        ->assertDontSee('data-test="stat-subscribers"', false)
        ->assertDontSee('data-test="stat-running-campaigns"', false)
        ->assertDontSee('data-test="running-campaigns"', false);
});

test('the chosen period sets the days the figures and the campaign list cover', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::CampaignsView));
    Subscriber::factory()->create();
    Subscriber::factory()->create(['created_at' => now()->subDays(10)]);
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDays(20)]);
    $email = CampaignEmail::factory()->for($campaign)->create();
    CampaignDelivery::factory()->for($email, 'email')->opened()->create();
    CampaignDelivery::factory()->for($email, 'email')->create(['sent_at' => now()->subDays(10)]);

    $component = Livewire::test('pages::dashboard-page')->set('days', 7);

    // The deliveries' factory adds a subscriber of its own for each delivery, signed up today: 2 + 2 subscribed, 1 + 2 new.
    $component
        ->assertSet('periodDays', 7)
        ->assertSet('subscriberCounts', ['subscribed' => 4, 'new' => 3])
        ->assertSet('deliveryCounts', ['sent' => 1, 'failed' => 0, 'opened' => 1, 'clicked' => 0])
        ->assertSee(__('dashboard.description', ['days' => 7]));
    expect($component->get('runningCampaigns')->first())
        ->sent_count->toBe(1)
        ->opened_count->toBe(1);
});

test('the period is read from the URL', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    $response = $this->get(route('dashboard', ['days' => 90]));

    $response->assertOk()->assertSee(__('dashboard.description', ['days' => 90]));
});

test('a period that is not one of the options falls back to 30 days', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    $component = Livewire::test('pages::dashboard-page')->set('days', 45);

    $component
        ->assertSet('periodDays', 30)
        ->assertSee(__('dashboard.description', ['days' => 30]));
});

test('the engagement chart counts the emails first opened and first clicked on each day of the period', function () {
    $this->travelTo('2026-12-21 12:00:00');
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $email = CampaignEmail::factory()->create();
    CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => '2026-12-21 08:00:00', 'clicked_at' => '2026-12-21 08:05:00']);
    CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => '2026-12-21 09:00:00', 'open_count' => 3]);
    CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => '2026-12-19 10:00:00', 'clicked_at' => '2026-12-20 10:00:00']);
    CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => '2026-12-14 23:00:00']);

    $component = Livewire::test('pages::dashboard-page')->set('days', 7);

    $days = collect($component->get('dailyEngagement'))
        ->map(fn (array $day): array => [$day['date']->toDateString(), $day['opened'], $day['clicked']])
        ->all();
    expect($days)->toBe([
        ['2026-12-15', 0, 0],
        ['2026-12-16', 0, 0],
        ['2026-12-17', 0, 0],
        ['2026-12-18', 0, 0],
        ['2026-12-19', 1, 0],
        ['2026-12-20', 0, 1],
        ['2026-12-21', 2, 1],
    ]);
    $component->assertSee('data-test="engagement-chart"', false);
});
