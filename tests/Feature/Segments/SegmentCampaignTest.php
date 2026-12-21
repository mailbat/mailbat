<?php

use App\Enums\CampaignStatus;
use App\Enums\SegmentField;
use App\Enums\SegmentOperator;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;
use Livewire\Livewire;

/**
 * A draft campaign with one email, sent to a list of an Anna and a Béla, limited to the segment of the Annas.
 *
 * @return array{0: Campaign, 1: Segment, 2: Subscriber, 3: Subscriber}
 */
function campaignForAnnas(): array
{
    $list = MailingList::factory()->create();
    $anna = Subscriber::factory()->create(['first_name' => 'Anna']);
    $bela = Subscriber::factory()->create(['first_name' => 'Béla']);
    $list->subscribers()->attach([$anna->id, $bela->id]);

    $segment = Segment::factory()->withConditions([
        ['field' => SegmentField::FirstName->value, 'key' => null, 'operator' => SegmentOperator::Equals->value, 'value' => 'Anna'],
    ])->create();

    $campaign = Campaign::factory()->create(['segment_id' => $segment->id]);
    $campaign->mailingLists()->attach($list);
    CampaignEmail::factory()->for($campaign)->create(['position' => 1]);

    return [$campaign, $segment, $anna, $bela];
}

test('only the members of the segment are enrolled when the campaign starts', function () {
    [$campaign, , $anna] = campaignForAnnas();

    expect($campaign->start())->toBe(1)
        ->and($campaign->recipients()->pluck('subscriber_id')->all())->toBe([$anna->id]);
});

test('someone who joins the segment later is enrolled by the next run', function () {
    [$campaign, , , $bela] = campaignForAnnas();
    $campaign->start();

    $bela->update(['first_name' => 'Anna']);

    expect($campaign->enrollNewSubscribers())->toBe(1)
        ->and($campaign->recipients()->count())->toBe(2);
});

test('a campaign without a segment goes to everyone on its lists', function () {
    [$campaign] = campaignForAnnas();
    $campaign->update(['segment_id' => null]);

    expect($campaign->start())->toBe(2);
});

test('a duplicated campaign keeps the segment', function () {
    [$campaign, $segment] = campaignForAnnas();

    expect($campaign->duplicate()->segment_id)->toBe($segment->id);
});

test('the segment can be chosen on the campaign form', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create(['name' => 'Annas']);
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSee('Annas')
        ->set('selectedSegment', $segment->uuid)
        ->call('save')
        ->assertHasNoErrors();

    expect($campaign->fresh()->segment_id)->toBe($segment->id);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign->fresh()])
        ->assertSet('selectedSegment', $segment->uuid)
        ->set('selectedSegment', '')
        ->call('save');

    expect($campaign->fresh()->segment_id)->toBeNull();
});

test('a segment that does not exist cannot be chosen', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->set('selectedSegment', 'not-a-segment')
        ->call('save')
        ->assertHasErrors('selectedSegment');
});

test('the segment of an ended campaign cannot be changed', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create();
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Completed]);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->set('selectedSegment', $segment->uuid)
        ->call('save');

    expect($campaign->fresh()->segment_id)->toBeNull();
});

test('the sequence page shows the segment of the campaign', function () {
    $this->actingAs(superAdmin());
    [$campaign, $segment] = campaignForAnnas();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-test="campaign-segment"')
        ->assertSee($segment->name);
});
