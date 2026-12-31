<?php

use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

/**
 * A draft campaign for one list, with a first email after one hour and a second one two days later.
 *
 * @return array{0: Campaign, 1: MailingList}
 */
function draftCampaign(CampaignType $type = CampaignType::Drip): array
{
    $mailingList = MailingList::factory()->create();
    $campaign = Campaign::factory()->create(['type' => $type]);
    $campaign->mailingLists()->attach($mailingList);

    CampaignEmail::factory()->for($campaign)->after(1, DelayUnit::Hours)->create(['subject' => 'First', 'position' => 1]);
    CampaignEmail::factory()->for($campaign)->after(2, DelayUnit::Days)->create(['subject' => 'Second', 'position' => 2]);

    return [$campaign, $mailingList];
}

test('starting enrolls the subscribed members of the lists and schedules their first email', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $otherList = MailingList::factory()->create();
    $campaign->mailingLists()->attach($otherList);

    $onBothLists = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($onBothLists);
    $otherList->subscribers()->attach($onBothLists);
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['status' => SubscriberStatus::Unconfirmed]));
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['status' => SubscriberStatus::Unsubscribed]));
    Subscriber::factory()->create();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('confirmStart')
        ->assertDispatched('open-modal', name: 'start-campaign')
        ->assertSee(__('campaigns.lifecycle.start_message.drip', ['count' => 2]))
        ->call('startCampaign')
        ->assertSee(__('campaigns.statuses.active'))
        ->assertSee(__('campaigns.progress.waiting', ['count' => 2]));

    $campaign->refresh();
    $firstEmail = $campaign->emails()->first();

    expect($campaign->status)->toBe(CampaignStatus::Active)
        ->and($campaign->started_at->equalTo(now()))->toBeTrue()
        ->and($campaign->recipients()->count())->toBe(2);

    $campaign->recipients->each(function ($recipient) use ($firstEmail) {
        expect($recipient->status)->toBe(CampaignRecipientStatus::Active)
            ->and($recipient->next_campaign_email_id)->toBe($firstEmail->id)
            ->and($recipient->next_send_at->equalTo(now()->addHour()))->toBeTrue();
    });
});

test('starting enrolls the members of a large list far apart in it, and a later run only the new ones', function () {
    [$campaign, $mailingList] = draftCampaign();
    $subscribers = collect([1, 9_999, 10_000, 10_001, 25_000])
        ->map(fn (int $id): Subscriber => Subscriber::factory()->create(['id' => $id]));
    $mailingList->subscribers()->attach($subscribers->pluck('id'));

    $enrolledAtStart = $campaign->start();
    $joinedLater = Subscriber::factory()->create(['id' => 40_000]);
    $mailingList->subscribers()->attach($joinedLater);

    expect($enrolledAtStart)->toBe(5)
        ->and($campaign->enrollNewSubscribers())->toBe(1)
        ->and($campaign->recipients()->pluck('subscriber_id')->sort()->values()->all())->toBe([1, 9_999, 10_000, 10_001, 25_000, 40_000]);
});

test('a campaign cannot be started without an email, a list, or with an email without content', function () {
    $this->actingAs(superAdmin());
    $withoutEmails = Campaign::factory()->create();
    $withoutEmails->mailingLists()->attach(MailingList::factory()->create());
    $withoutLists = Campaign::factory()->create();
    CampaignEmail::factory()->for($withoutLists)->create(['position' => 1]);
    [$withEmptyEmail] = draftCampaign();
    CampaignEmail::factory()->for($withEmptyEmail)->create(['format' => 'blocks', 'blocks' => null]);

    foreach ([$withoutEmails, $withoutLists, $withEmptyEmail] as $campaign) {
        Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
            ->assertSee(__('campaigns.lifecycle.start_requirements'))
            ->call('startCampaign');

        expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
    }
});

test('starting and pausing need the send permission', function () {
    [$campaign] = draftCampaign();
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertDontSee(__('campaigns.lifecycle.start'))
        ->call('startCampaign')
        ->assertForbidden();

    $campaign->start();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('pauseCampaign')
        ->assertForbidden();

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
});

test('pausing stops the clock: on resume the waits continue where they stood', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $campaign->start();
    $scheduledAt = $campaign->recipients()->sole()->next_send_at;

    $this->travel(30)->minutes();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('pauseCampaign')
        ->assertSee(__('campaigns.statuses.paused'))
        ->assertSee(__('campaigns.lifecycle.resume'));

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Paused);

    $this->travel(3)->days();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('resumeCampaign')
        ->assertSee(__('campaigns.lifecycle.pause'));

    $campaign->refresh();

    expect($campaign->status)->toBe(CampaignStatus::Active)
        ->and($campaign->paused_at)->toBeNull()
        ->and($campaign->recipients()->sole()->next_send_at->equalTo($scheduledAt->copy()->addDays(3)))->toBeTrue();
});

test('changing the sequence of a running campaign moves the waiting recipients along', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $campaign->start();
    [$first, $second] = $campaign->emails()->get()->all();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('sortEmail', $second->id, 0);

    $recipient = $campaign->recipients()->sole();
    expect($recipient->next_campaign_email_id)->toBe($second->id)
        ->and($recipient->next_send_at->equalTo(now()->addDays(2)))->toBeTrue();

    $component->call('confirmDelete', $second->id)->call('deleteEmail');

    $recipient->refresh();
    expect($recipient->next_campaign_email_id)->toBe($first->id)
        ->and($recipient->next_send_at->equalTo(now()->addHour()))->toBeTrue();

    $component->call('confirmDelete', $first->id)->call('deleteEmail');

    expect($recipient->fresh()->status)->toBe(CampaignRecipientStatus::Completed);
});

test('no email can be added once the campaign is started, but the existing ones can still be edited', function () {
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $mailingList->subscribers()->attach(Subscriber::factory()->create());

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSeeHtml('wire:click="openEmailDialog"');

    $campaign->start();
    $firstEmail = $campaign->emails()->first();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->assertDontSeeHtml('wire:click="openEmailDialog"')
        ->assertSee(__('campaigns.timeline.adding_locked'))
        ->call('openEmailDialog')
        ->assertNotDispatched('open-modal')
        ->set('subject', 'Sneaked in')
        ->call('saveEmail');

    expect($campaign->emails()->count())->toBe(2);

    $component->call('openEmailDialog', $firstEmail->id)
        ->assertDispatched('open-modal', name: 'campaign-email')
        ->set('subject', 'Renamed')
        ->call('saveEmail')
        ->assertHasNoErrors();

    expect($firstEmail->fresh()->subject)->toBe('Renamed')
        ->and($campaign->emails()->count())->toBe(2);
});

test('a page opened before the start cannot add an email afterwards', function () {
    $this->actingAs(superAdmin());
    [$campaign] = draftCampaign();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog')
        ->set('subject', 'Late addition');

    $campaign->start();

    $component->call('saveEmail');

    expect($campaign->emails()->count())->toBe(2);
});

test('the sequence of a completed campaign cannot be changed', function () {
    $this->actingAs(superAdmin());
    [$campaign] = draftCampaign();
    $campaign->update(['status' => CampaignStatus::Completed, 'started_at' => now(), 'completed_at' => now()]);
    [$first, $second] = $campaign->emails()->get()->all();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSee(__('campaigns.statuses.completed'))
        ->assertSee(__('campaigns.lifecycle.completed_help'))
        ->assertDontSee(__('campaigns.email.edit'))
        ->assertDontSee(__('campaigns.lifecycle.pause'));

    $component->call('openEmailDialog', $first->id)->assertNotDispatched('open-modal');
    $component->call('sortEmail', $second->id, 0);
    $component->call('confirmDelete', $first->id)->assertNotDispatched('open-modal');

    expect($campaign->emails()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

test('deleting the broadcast emails the recipients still wait for completes the broadcast', function () {
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign(CampaignType::Broadcast);
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $campaign->start();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()]);

    foreach ($campaign->emails()->pluck('id') as $emailId) {
        $component->call('confirmDelete', $emailId)->call('deleteEmail');
    }

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Completed);
});

test('the emails of a broadcast that have gone out can no longer be changed or preceded', function () {
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign(CampaignType::Broadcast);
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    CampaignEmail::factory()->for($campaign)->create(['subject' => 'Third', 'position' => 3]);
    $campaign->start();
    [$first, $second, $third] = $campaign->emails()->get()->all();
    $first->update(['dispatched_at' => now()]);

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->assertSee(__('campaigns.timeline.dispatched_at', ['date' => now()->translatedFormat(__('formats.datetime'))]))
        ->assertSee(__('campaigns.timeline.locked'));

    $component->call('openEmailDialog', $first->id)->assertNotDispatched('open-modal');
    $component->call('confirmDelete', $first->id)->assertNotDispatched('open-modal');
    $component->call('sortEmail', $third->id, 0);
    $component->call('sortEmail', $first->id, 2);

    expect($campaign->emails()->pluck('id')->all())->toBe([$first->id, $second->id, $third->id]);

    // The emails still to come can be moved among themselves.
    $component->call('sortEmail', $third->id, 1);

    expect($campaign->emails()->pluck('id')->all())->toBe([$first->id, $third->id, $second->id]);
});

test('the start confirmation of a broadcast explains how it is sent', function () {
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign(CampaignType::Broadcast);
    $mailingList->subscribers()->attach(Subscriber::factory()->create());

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertSee(__('campaigns.types.broadcast.short'))
        ->assertSee(__('campaigns.timeline.start_help.broadcast'))
        ->call('confirmStart')
        ->assertSee(__('campaigns.lifecycle.start_message.broadcast', ['count' => 1]));
});

test('a running drip campaign can be stopped: the recipients on their way get no more emails', function () {
    $this->freezeSecond();
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $mailingList->subscribers()->attach(Subscriber::factory()->count(2)->create());
    $campaign->start();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('confirmStop')
        ->assertDispatched('open-modal', name: 'stop-campaign')
        ->assertSee(__('campaigns.lifecycle.stop_message', ['name' => $campaign->name, 'count' => 2]))
        ->call('stopCampaign')
        ->assertSee(__('campaigns.statuses.stopped'))
        ->assertSee(__('campaigns.lifecycle.stopped_help'))
        ->assertDontSee(__('campaigns.lifecycle.pause'))
        ->assertDontSee(__('campaigns.lifecycle.resume'));

    $campaign->refresh();

    expect($campaign->status)->toBe(CampaignStatus::Stopped)
        ->and($campaign->stopped_at->equalTo(now()))->toBeTrue()
        ->and($campaign->recipients()->pluck('status')->unique()->all())->toBe([CampaignRecipientStatus::Stopped])
        ->and($campaign->recipients()->whereNotNull('next_send_at')->exists())->toBeFalse();

    // Nothing is sent and nobody new is enrolled after the stop.
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $this->travel(3)->days();
    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
    expect($campaign->recipients()->count())->toBe(2);
});

test('a paused campaign can be stopped too, and a stopped one cannot be resumed or changed', function () {
    $this->actingAs(superAdmin());
    [$campaign, $mailingList] = draftCampaign();
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $campaign->start();
    $campaign->pause();

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('stopCampaign')
        ->call('resumeCampaign');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Stopped);

    $email = $campaign->emails()->first();
    $component->call('openEmailDialog', $email->id)->assertNotDispatched('open-modal');
    $component->call('confirmDelete', $email->id)->assertNotDispatched('open-modal');

    expect($campaign->emails()->count())->toBe(2);
});

test('a draft campaign cannot be stopped', function () {
    $this->actingAs(superAdmin());
    [$campaign] = draftCampaign();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->assertDontSee(__('campaigns.lifecycle.stop'))
        ->call('stopCampaign');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

test('stopping needs the send permission', function () {
    [$campaign] = draftCampaign();
    $campaign->start();
    $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign->fresh()])
        ->call('stopCampaign')
        ->assertForbidden();

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
});
