<?php

use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Livewire\Livewire;

test('the page needs the view permission', function () {
    $campaign = Campaign::factory()->create();

    $this->get(route('campaigns.stats', $campaign))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions());
    $this->get(route('campaigns.stats', $campaign))->assertForbidden();
});

test('a draft campaign has no statistics yet', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create();

    $this->get(route('campaigns.stats', $campaign))
        ->assertOk()
        ->assertSee(__('campaigns.stats.not_started'));
});

test('the statistics show the recipients, the deliveries per email and the latest sends', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    $welcome = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Welcome', 'position' => 1]);
    $tips = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Tips', 'position' => 2]);

    // Two got the welcome and wait for the tips, one got both, one dropped out after a failed welcome.
    foreach (range(1, 2) as $ignored) {
        $recipient = CampaignRecipient::factory()->for($campaign)->create(['next_campaign_email_id' => $tips->id]);
        CampaignDelivery::factory()->for($welcome, 'email')->for($recipient, 'recipient')->create();
    }
    $finisher = CampaignRecipient::factory()->for($campaign)->completed()
        ->for(Subscriber::factory()->state(['email' => 'finisher@example.com']))->create();
    CampaignDelivery::factory()->for($welcome, 'email')->for($finisher, 'recipient')->create();
    CampaignDelivery::factory()->for($tips, 'email')->for($finisher, 'recipient')->create();
    $dropout = CampaignRecipient::factory()->for($campaign)->cancelled()->create();
    CampaignDelivery::factory()->failed()->for($welcome, 'email')->for($dropout, 'recipient')->create();

    $component = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSet('recipientCounts', ['total' => 4, 'active' => 2, 'completed' => 1, 'cancelled' => 1, 'stopped' => 0])
        ->assertSet('deliveryCounts', ['sent' => 4, 'failed' => 1, 'opened' => 0, 'clicked' => 0])
        ->assertSee(__('campaigns.stats.failure_rate', ['rate' => 20]))
        ->assertSee(__('campaigns.stats.completion_rate', ['rate' => 25]))
        ->assertSee('finisher@example.com');

    expect($component->get('funnel'))->toBe([
        ['position' => 1, 'subject' => 'Welcome', 'waiting' => 0, 'sent' => 3, 'opened' => 0, 'clicked' => 0, 'failed' => 1, 'unsubscribed' => 0, 'bounced' => 0, 'complained' => 0],
        ['position' => 2, 'subject' => 'Tips', 'waiting' => 2, 'sent' => 1, 'opened' => 0, 'clicked' => 0, 'failed' => 0, 'unsubscribed' => 0, 'bounced' => 0, 'complained' => 0],
    ]);

    $today = collect($component->get('daily'))->last();
    expect($today['sent'])->toBe(4)->and($today['failed'])->toBe(1);
});

test('deliveries of a deleted email stay in the statistics', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create(['position' => 1]);
    CampaignDelivery::factory()->for($email, 'email')->create();

    $email->delete();

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSet('deliveryCounts', ['sent' => 1, 'failed' => 0, 'opened' => 0, 'clicked' => 0])
        ->assertSee(__('campaigns.stats.deleted_email'));
});

test('the opens are counted once per delivery, overall and per email', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    $welcome = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Welcome', 'position' => 1]);
    $tips = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Tips', 'position' => 2]);

    CampaignDelivery::factory()->for($welcome, 'email')->opened(times: 3)->create();
    CampaignDelivery::factory()->for($welcome, 'email')->opened()->create();
    CampaignDelivery::factory()->for($welcome, 'email')->create();
    CampaignDelivery::factory()->for($tips, 'email')->create();

    $component = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSet('deliveryCounts', ['sent' => 4, 'failed' => 0, 'opened' => 2, 'clicked' => 0])
        ->assertSee(__('campaigns.stats.open_rate', ['rate' => 50]));

    expect(collect($component->get('funnel'))->pluck('opened', 'subject')->all())->toBe(['Welcome' => 2, 'Tips' => 0]);
});

test('the clicks are counted per delivery, and the most clicked links are listed', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Welcome', 'position' => 1]);
    $clicker = CampaignDelivery::factory()->for($email, 'email')->create();
    $other = CampaignDelivery::factory()->for($email, 'email')->create();
    CampaignDelivery::factory()->for($email, 'email')->create();

    $clicker->recordClick('https://example.com/shop');
    $clicker->recordClick('https://example.com/shop');
    $other->recordClick('https://example.com/shop');
    // A minute later: two links clicked within seconds would be taken for a link scanner.
    $this->travel(1)->minute();
    $other->recordClick('https://example.com/blog');

    $component = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSet('deliveryCounts', ['sent' => 3, 'failed' => 0, 'opened' => 2, 'clicked' => 2])
        ->assertSet('topLinks', [
            ['url' => 'https://example.com/shop', 'clicks' => 3, 'recipients' => 2],
            ['url' => 'https://example.com/blog', 'clicks' => 1, 'recipients' => 1],
        ])
        ->assertSee(__('campaigns.stats.click_rate', ['rate' => 67]));

    expect(collect($component->get('funnel'))->pluck('clicked', 'subject')->all())->toBe(['Welcome' => 2]);
});
