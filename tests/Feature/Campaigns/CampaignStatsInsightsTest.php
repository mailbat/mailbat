<?php

use App\Enums\CampaignStatus;
use App\Enums\MachineTrafficReason;
use App\Enums\Permission;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\Unsubscription;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
});

/**
 * A started broadcast (unless the attributes say otherwise) with one email, and deliveries of it: the given number sent, of them the given number opened.
 */
function comparedCampaign(string $name, int $daysAgo, int $sent = 0, int $opened = 0, array $attributes = []): Campaign
{
    $campaign = Campaign::factory()->create($attributes + ['name' => $name, 'type' => 'broadcast', 'status' => CampaignStatus::Completed, 'started_at' => now()->subDays($daysAgo)]);
    $email = CampaignEmail::factory()->for($campaign)->create();

    foreach (range(1, $sent) as $index) {
        if ($sent === 0) {
            break;
        }

        CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => $index <= $opened ? now() : null]);
    }

    return $campaign;
}

test('the opens and clicks are counted by the hours after the sending', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDays(5)]);
    $email = CampaignEmail::factory()->for($campaign)->create();
    $sentAt = now()->subDays(4);

    $soon = CampaignDelivery::factory()->for($email, 'email')->create(['sent_at' => $sentAt, 'opened_at' => $sentAt->copy()->addMinutes(30)]);
    $later = CampaignDelivery::factory()->for($email, 'email')->create(['sent_at' => $sentAt, 'opened_at' => $sentAt->copy()->addHours(5)->addMinutes(10)]);
    CampaignDelivery::factory()->for($email, 'email')->create(['sent_at' => $sentAt, 'opened_at' => $sentAt->copy()->addDays(3)]);
    CampaignDelivery::factory()->for($email, 'email')->create(['sent_at' => $sentAt]);
    CampaignClick::factory()->for($later, 'delivery')->create(['clicked_at' => $sentAt->copy()->addHours(5)->addMinutes(40)]);
    CampaignClick::factory()->for($soon, 'delivery')->create(['clicked_at' => $sentAt->copy()->addHours(47)->addMinutes(59)]);
    CampaignClick::factory()->for($soon, 'delivery')->create(['clicked_at' => $sentAt->copy()->addSeconds(3), 'machine_reason' => MachineTrafficReason::TooFast]);

    $hourly = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])->get('hourly');

    expect($hourly['opens'])->toHaveCount(48)
        ->and([$hourly['opens'][0], $hourly['opens'][5], array_sum($hourly['opens'])])->toBe([1, 1, 2])
        ->and($hourly['later_opens'])->toBe(1)
        ->and([$hourly['clicks'][0], $hourly['clicks'][5], $hourly['clicks'][47], array_sum($hourly['clicks'])])->toBe([0, 1, 1, 2])
        ->and($hourly['later_clicks'])->toBe(0);
});

test('the unsubscriptions, bounces and complaints are counted per email', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()]);
    $first = CampaignEmail::factory()->for($campaign)->create(['position' => 1]);
    $second = CampaignEmail::factory()->for($campaign)->create(['position' => 2]);
    $deliveries = CampaignDelivery::factory()->count(4)->for($first, 'email')->create();
    CampaignDelivery::factory()->for($second, 'email')->create();

    Unsubscription::factory()->create(['campaign_id' => $campaign->id, 'campaign_email_id' => $first->id]);
    BounceEvent::factory()->create(['campaign_id' => $campaign->id, 'campaign_delivery_id' => $deliveries[0]->id]);
    BounceEvent::factory()->soft()->create(['campaign_id' => $campaign->id, 'campaign_delivery_id' => $deliveries[1]->id]);
    BounceEvent::factory()->complaint()->create(['campaign_id' => $campaign->id, 'campaign_delivery_id' => $deliveries[2]->id]);

    $funnel = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])->get('funnel');

    expect(collect($funnel)->map(fn (array $row): array => [$row['unsubscribed'], $row['bounced'], $row['complained']])->all())
        ->toBe([[1, 2, 1], [0, 0, 0]]);

    $this->get(route('campaigns.stats', $campaign))->assertSee('25,00%');
});

test('a campaign is compared with the earlier campaigns of its type', function () {
    comparedCampaign('Half opened', 10, sent: 10, opened: 5);
    $lowOpens = comparedCampaign('Hardly opened', 5, sent: 10, opened: 1);
    Unsubscription::factory()->create(['campaign_id' => $lowOpens->id]);
    comparedCampaign('Nothing sent', 3);
    comparedCampaign('A drip', 4, sent: 10, opened: 10, attributes: ['type' => 'drip']);
    comparedCampaign('A draft', 2, attributes: ['status' => CampaignStatus::Draft]);
    $campaign = comparedCampaign('This one', 1, sent: 10, opened: 6);
    comparedCampaign('A later one', 0, sent: 10, opened: 10);

    $comparison = Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])->get('comparison');

    expect(collect($comparison['previous'])->map(fn (array $row): string => $row['campaign']->name)->all())->toBe(['Nothing sent', 'Hardly opened', 'Half opened'])
        ->and($comparison['current']['open_rate'])->toBe(60.0)
        ->and($comparison['average']['open_rate'])->toEqual(30.0)
        ->and($comparison['average']['unsubscribe_rate'])->toEqual(5.0);

    $this->get(route('campaigns.stats', $campaign))
        ->assertSee('+30,00 pp')
        ->assertSee('Average of the 3 earlier ones');
});

test('a campaign without earlier ones has nothing to be compared with', function () {
    $campaign = comparedCampaign('The first', 1, sent: 2, opened: 1);

    $this->get(route('campaigns.stats', $campaign))->assertSee(__('campaigns.stats.comparison.empty'));
});
