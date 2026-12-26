<?php

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use Livewire\Livewire;

/**
 * A campaign that has sent an email: one recipient with an opened and clicked delivery.
 */
function campaignWithStatistics(CampaignStatus $status = CampaignStatus::Completed): Campaign
{
    $campaign = Campaign::factory()->create(['name' => 'Őszi akció', 'type' => CampaignType::Broadcast, 'status' => $status, 'started_at' => now()->subWeek()]);
    $campaign->mailingLists()->attach(MailingList::factory()->count(2)->create());
    $email = CampaignEmail::factory()->for($campaign)->after(2, DelayUnit::Days)->blocks()->create(['subject' => 'Első', 'position' => 1, 'dispatched_at' => now()->subWeek()]);
    CampaignEmail::factory()->for($campaign)->create(['subject' => 'Második', 'position' => 2, 'body' => '# Szia {{ first_name }}']);
    CampaignDelivery::factory()->opened()->create(['campaign_email_id' => $email->id])->recordClick('https://example.com');

    return $campaign;
}

test('a copy is a draft with the same type, lists and emails, but nothing of the sending', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsCreate));
    $campaign = campaignWithStatistics();

    Livewire::test('pages::campaigns.index-page')
        ->call('duplicateCampaign', $campaign->uuid)
        ->assertRedirect(route('campaigns.show', $copy = Campaign::query()->latest('id')->first()));

    expect($copy)
        ->name->toBe(__('campaigns.duplicate.name', ['name' => 'Őszi akció']))
        ->type->toBe(CampaignType::Broadcast)
        ->status->toBe(CampaignStatus::Draft)
        ->started_at->toBeNull();
    expect($copy->mailingLists->pluck('id')->sort()->values()->all())->toBe($campaign->mailingLists->pluck('id')->sort()->values()->all());

    $emails = $copy->emails()->orderBy('position')->get();
    $originals = $campaign->emails()->orderBy('position')->get();
    expect($emails)->toHaveCount(2)
        ->and($emails->map->only(['position', 'subject', 'body', 'format', 'blocks', 'delay_value', 'delay_unit'])->all())
        ->toEqual($originals->map->only(['position', 'subject', 'body', 'format', 'blocks', 'delay_value', 'delay_unit'])->all())
        ->and($emails->pluck('dispatched_at')->filter())->toBeEmpty();

    expect($copy->recipients()->count())->toBe(0)
        ->and($copy->deliveries()->count())->toBe(0)
        // The original is untouched.
        ->and($campaign->emails()->count())->toBe(2)
        ->and($campaign->deliveries()->count())->toBe(1);
});

test('copying needs the create permission', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.index-page')
        ->assertDontSeeHtml('data-test="duplicate-campaign"')
        ->call('duplicateCampaign', $campaign->uuid)
        ->assertForbidden();

    expect(Campaign::query()->count())->toBe(1);
});

test('deleting warns about the statistics that go with the campaign', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsDelete));
    $campaign = campaignWithStatistics();

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmDelete', $campaign->uuid)
        ->assertDispatched('open-modal', name: 'delete-campaign')
        ->assertSee(__('campaigns.delete.message', ['name' => 'Őszi akció']))
        ->assertSee(__('campaigns.delete.stats_warning', ['sent' => 1, 'opened' => 1, 'clicks' => 1]))
        ->call('deleteCampaign')
        ->assertDontSee('Őszi akció');

    expect(Campaign::query()->count())->toBe(0)
        ->and(CampaignEmail::query()->count())->toBe(0)
        ->and(CampaignRecipient::query()->count())->toBe(0)
        ->and(CampaignDelivery::query()->count())->toBe(0)
        ->and(CampaignClick::query()->count())->toBe(0)
        ->and(MailingList::query()->count())->toBe(2);
});

test('a campaign that sent nothing is deleted without the statistics warning', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsDelete));
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmDelete', $campaign->uuid)
        ->assertDontSeeHtml('data-test="delete-stats-warning"')
        ->call('deleteCampaign');

    expect(Campaign::query()->count())->toBe(0);
});

test('a running campaign cannot be deleted until it is paused or stopped', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsDelete));
    $campaign = campaignWithStatistics(CampaignStatus::Active);

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmDelete', $campaign->uuid)
        ->assertNotDispatched('open-modal')
        ->set('campaignToDelete', $campaign->uuid)
        ->call('deleteCampaign');

    expect($campaign->fresh())->not->toBeNull();

    $campaign->pause();

    Livewire::test('pages::campaigns.index-page')
        ->call('confirmDelete', $campaign->uuid)
        ->call('deleteCampaign');

    expect($campaign->fresh())->toBeNull();
});

test('deleting needs the delete permission', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate, Permission::CampaignsCreate));
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.index-page')
        ->assertDontSeeHtml('data-test="delete-campaign"')
        ->call('confirmDelete', $campaign->uuid)
        ->assertForbidden();

    Livewire::test('pages::campaigns.index-page')
        ->set('campaignToDelete', $campaign->uuid)
        ->call('deleteCampaign')
        ->assertForbidden();

    expect($campaign->fresh())->not->toBeNull();
});
