<?php

use App\Actions\MeasureDeliverability;
use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Records a notification of the type for the address, as the webhooks and the bounce mailbox do.
 */
function recordComplaintRateNotification(string $email, BounceType $type = BounceType::Complaint): ?BounceEvent
{
    return BounceEvent::record(BounceProvider::Mailgun, ['email' => $email, 'type' => $type, 'reason' => null, 'event_id' => (string) Str::uuid(), 'occurred_at' => now()]);
}

/**
 * A campaign with the given number of sent emails, each to a subscriber of its own.
 *
 * @return array{0: Campaign, 1: Collection<int, CampaignDelivery>}
 */
function campaignWithSentEmails(int $count): array
{
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create();

    $deliveries = CampaignDelivery::factory()->count($count)->for($email, 'email')->create();

    return [$campaign, $deliveries];
}

test('a complaint is put down to the campaign email the subscriber got last before it', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $older = CampaignDelivery::factory()->create([
        'campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id,
        'sent_at' => now()->subDays(3),
    ]);
    $latest = CampaignDelivery::factory()->create([
        'campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id,
        'sent_at' => now()->subHours(2),
    ]);
    // Sent after the complaint, and one that failed: neither was complained about.
    CampaignDelivery::factory()->create(['campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id, 'sent_at' => now()->addHour()]);
    CampaignDelivery::factory()->create(['campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id, 'sent_at' => now()->subHour(), 'status' => CampaignDeliveryStatus::Failed]);

    $event = recordComplaintRateNotification('anna@example.com');

    expect($event)->campaign_delivery_id->toBe($latest->id)->campaign_id->toBe($latest->campaign_id)
        ->and($older->campaign_id)->not->toBe($latest->campaign_id);
});

test('an event is not put down to any campaign without a recent email to the subscriber', function (Closure $arrange) {
    $arrange();

    expect(recordComplaintRateNotification('anna@example.com'))->campaign_id->toBeNull()->campaign_delivery_id->toBeNull();
})->with([
    'no subscriber with the address' => fn () => fn () => null,
    'the last email is too old' => fn () => function () {
        $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
        CampaignDelivery::factory()->create([
            'campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id,
            'sent_at' => now()->subDays(BounceEvent::ATTRIBUTION_DAYS + 1),
        ]);
    },
]);

test('the rates and their level come from the sent emails and the events of the campaign', function (int $sent, int $complaints, int $hardBounces, array $expected) {
    [$campaign, $deliveries] = campaignWithSentEmails($sent);
    $deliveries->take($complaints)->each(fn (CampaignDelivery $delivery) => BounceEvent::factory()->create(['campaign_id' => $campaign->id, 'type' => BounceType::Complaint]));
    $deliveries->take($hardBounces)->each(fn (CampaignDelivery $delivery) => BounceEvent::factory()->create(['campaign_id' => $campaign->id, 'type' => BounceType::Hard]));
    BounceEvent::factory()->create(['campaign_id' => $campaign->id, 'type' => BounceType::Soft]);
    // Another campaign's complaint does not count.
    BounceEvent::factory()->create(['campaign_id' => Campaign::factory()->create()->id, 'type' => BounceType::Complaint]);

    expect(app(MeasureDeliverability::class)->forCampaign($campaign))->toMatchArray($expected + ['sent' => $sent, 'soft_bounces' => 1]);
})->with([
    'under the target' => [1000, 1, 0, ['complaint_rate' => 0.1, 'complaint_level' => 'ok', 'bounce_level' => 'ok']],
    'between the target and the limit' => [1000, 2, 30, ['complaint_rate' => 0.2, 'complaint_level' => 'warning', 'bounce_rate' => 3.0, 'bounce_level' => 'warning']],
    'at the limit' => [1000, 3, 50, ['complaint_rate' => 0.3, 'complaint_level' => 'danger', 'bounce_rate' => 5.0, 'bounce_level' => 'danger']],
    'too few emails to tell' => [50, 5, 5, ['complaint_rate' => 10.0, 'complaint_level' => 'ok', 'bounce_level' => 'ok']],
]);

test('the statistics page shows the rates and warns over the limit', function () {
    $this->actingAs(superAdmin());
    [$campaign] = campaignWithSentEmails(MeasureDeliverability::MIN_SENT_FOR_WARNING);

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-level="ok"')
        ->assertDontSeeHtml('data-test="deliverability-warning"');

    BounceEvent::factory()->count(2)->create(['campaign_id' => $campaign->id, 'type' => BounceType::Complaint]);

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-level="danger"')
        ->assertSee(__('campaigns.deliverability.complaint_warning', ['rate' => '1,00%', 'limit' => '0,30%']));
});

test('the dashboard shows the rates of the period and warns about a running campaign over the limit', function () {
    $this->actingAs(superAdmin());
    [$campaign] = campaignWithSentEmails(MeasureDeliverability::MIN_SENT_FOR_WARNING);
    BounceEvent::factory()->count(2)->create(['campaign_id' => $campaign->id, 'type' => BounceType::Complaint]);
    // Before the period: left out of the rates of the dashboard.
    BounceEvent::factory()->create(['type' => BounceType::Complaint, 'occurred_at' => now()->subDays(40)]);

    Livewire::test('pages::dashboard-page')
        ->assertSet('deliverability.complaints', 2)
        ->assertSet('deliverability.complaint_rate', 1.0)
        ->assertSee(__('dashboard.deliverability.campaign_warning', ['campaign' => $campaign->name, 'complaint_rate' => '1,00%', 'bounce_rate' => '0,00%']));
});
