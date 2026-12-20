<?php

use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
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
        ->assertSeeInOrder(['Üdvözlő sorozat', 'Hírlevél', __('campaigns.emails_count', ['count' => 2]), '2 nap 3 óra'])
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
