<?php

use App\Enums\CampaignStatus;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('campaigns.index'))->assertRedirect(route('login'));
});

test('users without the view permission cannot open the page or see it in the sidebar', function () {
    $this->actingAs(userWithPermissions());

    $this->get(route('campaigns.index'))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee(route('campaigns.index'));
});

test('users with the view permission see the campaigns with their lists, emails and duration', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create(['name' => 'Üdvözlő sorozat']);
    $campaign->mailingLists()->attach(MailingList::factory()->create(['name' => 'Hírlevél']));
    CampaignEmail::factory()->for($campaign)->after(2, DelayUnit::Days)->create(['position' => 1]);
    CampaignEmail::factory()->for($campaign)->after(3, DelayUnit::Hours)->create(['position' => 2]);

    $this->get(route('dashboard'))->assertSee(route('campaigns.index'));

    $this->get(route('campaigns.index'))
        ->assertOk()
        ->assertSee('<title>'.__('campaigns.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSeeInOrder(['Üdvözlő sorozat', 'Hírlevél', __('campaigns.emails_count', ['count' => 2]), DelayUnit::describeMinutes(3060)])
        ->assertSee(route('campaigns.show', $campaign))
        ->assertDontSee(route('campaigns.create'))
        ->assertDontSee(route('campaigns.edit', $campaign));
});

test('the campaigns can be searched by name', function () {
    $this->actingAs(superAdmin());
    Campaign::factory()->create(['name' => 'Welcome series']);
    Campaign::factory()->create(['name' => 'Black Friday']);

    Livewire::test('pages::campaigns.index-page')
        ->set('search', 'welcome')
        ->assertSee('Welcome series')
        ->assertDontSee('Black Friday');
});

/**
 * A draft campaign that can be started: one email, one list with the given number of subscribers.
 */
function startableCampaign(string $name, int $subscriberCount = 1): Campaign
{
    $mailingList = MailingList::factory()->create();
    $mailingList->subscribers()->attach(Subscriber::factory()->count($subscriberCount)->create());

    $campaign = Campaign::factory()->create(['name' => $name]);
    $campaign->mailingLists()->attach($mailingList);
    CampaignEmail::factory()->for($campaign)->create(['position' => 1]);

    return $campaign;
}

test('a campaign can be started from the table after confirming', function () {
    $this->actingAs(superAdmin());
    $campaign = startableCampaign('Welcome series', 3);

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmStart', $campaign->uuid)
        ->assertDispatched('open-modal', name: 'start-campaign')
        ->assertSee(__('campaigns.lifecycle.start_message.drip', ['count' => 3]))
        ->call('startCampaign')
        ->assertSee(__('campaigns.statuses.active'))
        ->assertSee(__('campaigns.lifecycle.pause'));

    $campaign->refresh();

    expect($campaign->status)->toBe(CampaignStatus::Active)
        ->and($campaign->recipients()->count())->toBe(3);
});

test('a campaign without emails or lists cannot be started from the table', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.index-page')
        ->assertSee(__('campaigns.lifecycle.start_requirements'))
        ->call('confirmStart', $campaign->uuid)
        ->call('startCampaign');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

test('a running campaign can be paused and resumed from the table', function () {
    $this->actingAs(superAdmin());
    $campaign = startableCampaign('Welcome series');
    $campaign->start();

    $component = Livewire::test('pages::campaigns.index-page')
        ->call('pauseCampaign', $campaign->uuid)
        ->assertSee(__('campaigns.lifecycle.resume'));

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Paused);

    $component->call('resumeCampaign', $campaign->uuid);

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
});

test('the table actions need the send permission', function () {
    $campaign = startableCampaign('Welcome series');
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));

    Livewire::test('pages::campaigns.index-page')
        ->assertDontSee(__('campaigns.lifecycle.start_short'))
        ->call('confirmStart', $campaign->uuid)
        ->assertForbidden();

    Livewire::test('pages::campaigns.index-page')
        ->call('pauseCampaign', $campaign->uuid)
        ->assertForbidden();

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

test('a running campaign can be stopped from the table after confirming', function () {
    $this->actingAs(superAdmin());
    $campaign = startableCampaign('Welcome series', 2);
    $campaign->start();

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmStop', $campaign->uuid)
        ->assertDispatched('open-modal', name: 'stop-campaign')
        ->assertSee(__('campaigns.lifecycle.stop_message', ['name' => 'Welcome series', 'count' => 2]))
        ->call('stopCampaign')
        ->assertSee(__('campaigns.statuses.stopped'));

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Stopped);
});
