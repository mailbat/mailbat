<?php

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Mail\FailureAlertMail;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
    Setting::setValue(SettingField::SiteTimezone->value, 'Europe/Budapest');
});

/**
 * A startable draft broadcast with one subscriber on its list.
 */
function scheduledBroadcast(CampaignType $type = CampaignType::Broadcast): Campaign
{
    $mailingList = MailingList::factory()->create();
    $campaign = Campaign::factory()->create(['type' => $type]);
    $campaign->mailingLists()->attach($mailingList);
    CampaignEmail::factory()->for($campaign)->after(1, DelayUnit::Hours)->create(['position' => 1]);
    $mailingList->subscribers()->attach(Subscriber::factory()->create());

    return $campaign;
}

test('the start time is read in the timezone of the settings and stored in UTC', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->set('scheduledAt', now()->setTimezone('Europe/Budapest')->addDays(2)->setTime(9, 30)->format('Y-m-d\TH:i'))
        ->call('scheduleCampaign')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="scheduled-at"');

    $campaign->refresh();

    expect($campaign->status)->toBe(CampaignStatus::Draft)
        ->and($campaign->isScheduled())->toBeTrue()
        ->and($campaign->scheduled_at->timezoneName)->toBe('UTC')
        ->and($campaign->scheduled_at->equalTo(now()->setTimezone('Europe/Budapest')->addDays(2)->setTime(9, 30)))->toBeTrue()
        ->and($campaign->scheduledAtLabel())->toContain('09:30')->toContain('Europe/Budapest');
});

test('another timezone shifts the stored time', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    Setting::setValue(SettingField::SiteTimezone->value, 'America/New_York');
    $campaign = scheduledBroadcast();
    $local = now()->setTimezone('America/New_York')->addDay()->setTime(8, 0);

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->set('scheduledAt', $local->format('Y-m-d\TH:i'))
        ->call('scheduleCampaign')
        ->assertHasNoErrors();

    expect($campaign->refresh()->scheduled_at->equalTo($local))->toBeTrue()
        ->and($campaign->scheduled_at->format('H'))->not->toBe('08');
});

test('the start time has to be set and in the future', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();
    $page = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign]);

    $page->set('scheduledAt', '')->call('scheduleCampaign')->assertHasErrors('scheduledAt');
    $page->set('scheduledAt', 'tomorrow')->call('scheduleCampaign')->assertHasErrors('scheduledAt');
    $page->set('scheduledAt', now()->setTimezone('Europe/Budapest')->subHour()->format('Y-m-d\TH:i'))->call('scheduleCampaign')->assertHasErrors('scheduledAt');

    expect($campaign->refresh()->scheduled_at)->toBeNull();
});

test('only a startable broadcast can be scheduled', function () {
    $this->actingAs(superAdmin());
    $future = now()->addDay()->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i');

    $drip = scheduledBroadcast(CampaignType::Drip);
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $drip])->set('scheduledAt', $future)->call('scheduleCampaign');

    $empty = Campaign::factory()->create(['type' => CampaignType::Broadcast]);
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $empty])->set('scheduledAt', $future)->call('scheduleCampaign');

    expect($drip->refresh()->scheduled_at)->toBeNull()->and($empty->refresh()->scheduled_at)->toBeNull();
});

test('scheduling needs the send permission', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));
    $campaign = scheduledBroadcast();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertDontSeeHtml('data-test="schedule-button"')
        ->set('scheduledAt', now()->addDay()->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i'))
        ->call('scheduleCampaign')
        ->assertForbidden();

    expect($campaign->refresh()->scheduled_at)->toBeNull();
});

test('the schedule can be cancelled, and starting by hand clears it', function () {
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();
    $campaign->schedule(now()->addDay());

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])->call('cancelSchedule');
    expect($campaign->refresh()->isScheduled())->toBeFalse()->and($campaign->status)->toBe(CampaignStatus::Draft);

    $campaign->schedule(now()->addDay());
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])->call('startCampaign');

    expect($campaign->refresh()->status)->toBe(CampaignStatus::Active)->and($campaign->scheduled_at)->toBeNull();
});

test('the command starts a campaign when its time has come, and not before', function () {
    $this->freezeSecond();
    $campaign = scheduledBroadcast();
    $campaign->schedule(now()->addMinutes(10));

    $this->artisan('campaigns:send-due')->assertSuccessful();
    expect($campaign->refresh()->status)->toBe(CampaignStatus::Draft);

    $this->travel(11)->minutes();
    $this->artisan('campaigns:send-due')->assertSuccessful();

    $campaign->refresh();
    expect($campaign->status)->toBe(CampaignStatus::Active)
        ->and($campaign->started_at)->not->toBeNull()
        ->and($campaign->scheduled_at)->toBeNull()
        ->and($campaign->recipients()->count())->toBe(1);
});

test('a scheduled campaign that cannot start any more stays a draft and the admins are told', function () {
    $this->freezeSecond();
    superAdmin();
    $campaign = scheduledBroadcast();
    $campaign->schedule(now()->addMinute());
    $campaign->emails()->delete();

    $this->travel(2)->minutes();
    $this->artisan('campaigns:send-due')->assertSuccessful();

    expect($campaign->refresh()->status)->toBe(CampaignStatus::Draft)->and($campaign->scheduled_at)->toBeNull();
    Mail::assertSent(FailureAlertMail::class);
});

test('the campaigns list shows the scheduled start', function () {
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();
    $campaign->schedule(Carbon::parse('2027-03-04 08:30:00', 'UTC'));

    Livewire::test('pages::campaigns.index-page')
        ->assertSee(__('campaigns.schedule.badge'))
        ->assertSee('2027. 03. 04. 09:30 (Europe/Budapest)');
});

test('the timezone is a setting with a sensible default and only accepts real timezones', function () {
    Setting::forget(SettingField::SiteTimezone->value);
    expect(Setting::timezone())->toBe('Europe/Budapest');

    Setting::setValue(SettingField::SiteTimezone->value, 'Not/AZone');
    expect(Setting::timezone())->toBe('Europe/Budapest');

    Setting::setValue(SettingField::SiteTimezone->value, 'Asia/Tokyo');
    expect(Setting::timezone())->toBe('Asia/Tokyo');
});

test('the campaigns list has an actions menu with the edit and schedule items', function () {
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();

    $this->get(route('campaigns.index'))
        ->assertOk()
        ->assertSeeHtml('data-test="campaign-actions"')
        ->assertSeeHtml('data-test="schedule-campaign"')
        ->assertSeeHtml('href="'.route('campaigns.edit', $campaign).'"');
});

test('a drip campaign has no schedule item, and a user without the send permission neither', function () {
    $this->actingAs(superAdmin());
    scheduledBroadcast(CampaignType::Drip);

    $this->get(route('campaigns.index'))->assertSeeHtml('data-test="campaign-actions"')->assertDontSeeHtml('data-test="schedule-campaign"');

    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));
    scheduledBroadcast();

    $this->get(route('campaigns.index'))->assertSeeHtml('data-test="campaign-actions"')->assertDontSeeHtml('data-test="schedule-campaign"');
});

test('a campaign can be scheduled and unscheduled from the list', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    $campaign = scheduledBroadcast();
    $local = now()->setTimezone('Europe/Budapest')->addDays(3)->setTime(18, 0);

    Livewire::test('pages::campaigns.index-page')
        ->call('openScheduleDialog', $campaign->uuid)
        ->assertSet('campaignToSchedule', $campaign->uuid)
        ->set('scheduledAt', $local->copy()->subDays(5)->format('Y-m-d\TH:i'))
        ->call('scheduleCampaign')
        ->assertHasErrors('scheduledAt')
        ->set('scheduledAt', $local->format('Y-m-d\TH:i'))
        ->call('scheduleCampaign')
        ->assertHasNoErrors()
        ->assertSee('18:00 (Europe/Budapest)');

    expect($campaign->refresh()->scheduled_at->equalTo($local))->toBeTrue();

    Livewire::test('pages::campaigns.index-page')->call('cancelSchedule', $campaign->uuid);

    expect($campaign->refresh()->isScheduled())->toBeFalse();
});

test('scheduling from the list needs the send permission and a schedulable campaign', function () {
    $campaign = scheduledBroadcast();
    $drip = scheduledBroadcast(CampaignType::Drip);

    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));
    Livewire::test('pages::campaigns.index-page')->call('openScheduleDialog', $campaign->uuid)->assertForbidden();

    $this->actingAs(superAdmin());
    Livewire::test('pages::campaigns.index-page')
        ->call('openScheduleDialog', $drip->uuid)
        ->assertSet('campaignToSchedule', null);

    expect($campaign->refresh()->scheduled_at)->toBeNull();
});

test('the duplicate and delete items are in the actions menu, each with its permission', function () {
    scheduledBroadcast();

    $this->actingAs(superAdmin());
    $this->get(route('campaigns.index'))
        ->assertSeeHtml('data-test="duplicate-campaign"')
        ->assertSeeHtml('data-test="delete-campaign"');

    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsDelete));
    $this->get(route('campaigns.index'))
        ->assertSeeHtml('data-test="campaign-actions"')
        ->assertDontSeeHtml('data-test="duplicate-campaign"')
        ->assertSeeHtml('data-test="delete-campaign"');

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get(route('campaigns.index'))->assertDontSeeHtml('data-test="campaign-actions"');
});

test('the sequence page keeps the edit and schedule items in an actions menu', function () {
    $campaign = scheduledBroadcast();

    $this->actingAs(superAdmin());
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-test="campaign-actions"')
        ->assertSeeHtml('data-test="edit-campaign"')
        ->assertSeeHtml('data-test="schedule-button"')
        ->assertDontSeeHtml('data-test="cancel-schedule"');

    $campaign->schedule(now()->addDay());
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->refresh()])->assertSeeHtml('data-test="cancel-schedule"');

    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-test="edit-campaign"')
        ->assertDontSeeHtml('data-test="schedule-button"');

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])->assertDontSeeHtml('data-test="campaign-actions"');
});
