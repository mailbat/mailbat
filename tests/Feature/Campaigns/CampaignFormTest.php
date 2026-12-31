<?php

use App\Enums\CampaignType;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\MailingList;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $campaign = Campaign::factory()->create();

    $this->get(route('campaigns.create'))->assertRedirect(route('login'));
    $this->get(route('campaigns.edit', $campaign))->assertRedirect(route('login'));
});

test('the pages need the create and update permissions', function () {
    $campaign = Campaign::factory()->create();
    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    $this->get(route('campaigns.create'))->assertForbidden();
    $this->get(route('campaigns.edit', $campaign))->assertForbidden();
});

test('a campaign can be created for the chosen lists, then the sequence page opens', function () {
    $this->actingAs(superAdmin());
    $newsletter = MailingList::factory()->create(['name' => 'Newsletter']);
    $customers = MailingList::factory()->create(['name' => 'Customers']);
    MailingList::factory()->create(['name' => 'Others']);

    $this->get(route('campaigns.create'))->assertOk()->assertSee(['Newsletter', 'Customers', 'Others']);

    Livewire::test('pages::campaigns.form-page')
        ->set('name', '  Welcome series ')
        ->set('selectedLists', [$newsletter->uuid, $customers->uuid])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('campaigns.show', Campaign::sole()));

    $campaign = Campaign::sole();

    expect($campaign->name)->toBe('Welcome series')
        ->and($campaign->mailingLists->pluck('id')->sort()->values()->all())->toBe([$newsletter->id, $customers->id]);
});

test('the name is required and only offered lists can be chosen', function () {
    $this->actingAs(superAdmin());
    $archived = MailingList::factory()->archived()->create(['name' => 'Old list']);

    Livewire::test('pages::campaigns.form-page')
        ->assertDontSee('Old list')
        ->set('name', '   ')
        ->call('save')
        ->assertHasErrors(['name' => 'required'])
        ->set('name', 'Campaign')
        ->set('selectedLists', [$archived->uuid])
        ->call('save')
        ->assertHasErrors(['selectedLists.0']);

    expect(Campaign::count())->toBe(0);
});

test('a campaign can be edited, keeping an archived list it was already sent to', function () {
    $this->actingAs(superAdmin());
    $archived = MailingList::factory()->archived()->create(['name' => 'Old list']);
    $removed = MailingList::factory()->create();
    $added = MailingList::factory()->create();
    $campaign = Campaign::factory()->create(['name' => 'Welcome']);
    $campaign->mailingLists()->attach([$archived->id, $removed->id]);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSet('name', 'Welcome')
        ->assertSee('Old list')
        ->set('name', 'Welcome series')
        ->set('selectedLists', [$archived->uuid, $added->uuid])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('campaigns.index'));

    $campaign->refresh();

    expect($campaign->name)->toBe('Welcome series')
        ->and($campaign->mailingLists->pluck('id')->sort()->values()->all())->toBe([$archived->id, $added->id]);
});

test('the type is chosen on creation and is drip by default', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::campaigns.form-page')
        ->assertSet('type', CampaignType::Drip->value)
        ->assertSee([CampaignType::Drip->label(), CampaignType::Broadcast->label()])
        ->set('name', 'Black Friday')
        ->set('type', CampaignType::Broadcast->value)
        ->call('save')
        ->assertHasNoErrors();

    expect(Campaign::sole()->type)->toBe(CampaignType::Broadcast);

    Livewire::test('pages::campaigns.form-page')
        ->set('name', 'Invalid')
        ->set('type', 'weekly')
        ->call('save')
        ->assertHasErrors(['type']);
});

test('the type of a started campaign cannot be changed', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => CampaignType::Drip, 'status' => 'active', 'started_at' => now()]);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSee(__('campaigns.form.type_locked'))
        ->set('type', CampaignType::Broadcast->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($campaign->fresh()->type)->toBe(CampaignType::Drip);
});

test('a campaign can be put in the public archive and taken out of it', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast]);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSet('inPublicArchive', false)
        ->set('inPublicArchive', true)
        ->call('save')
        ->assertHasNoErrors();
    expect($campaign->fresh()->in_public_archive)->toBeTrue();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign->fresh()])
        ->assertSet('inPublicArchive', true)
        ->set('inPublicArchive', false)
        ->call('save');
    expect($campaign->fresh()->in_public_archive)->toBeFalse();
});
