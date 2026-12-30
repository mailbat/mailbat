<?php

use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Livewire\Livewire;

/**
 * Create a campaign with emails of the given subjects, in this order, each waiting one day.
 */
function campaignWithEmails(string ...$subjects): Campaign
{
    $campaign = Campaign::factory()->create();

    foreach ($subjects as $index => $subject) {
        CampaignEmail::factory()->for($campaign)->after(1, DelayUnit::Days)->create([
            'subject' => $subject,
            'position' => $index + 1,
        ]);
    }

    return $campaign;
}

/**
 * The subjects of the campaign's emails in sending order.
 *
 * @return list<string>
 */
function emailSubjects(Campaign $campaign): array
{
    return $campaign->emails()->pluck('subject')->all();
}

test('the sequence page is addressed by the uuid and needs the view permission', function () {
    $campaign = Campaign::factory()->create();

    $this->get(route('campaigns.show', $campaign))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions());
    $this->get(route('campaigns.show', $campaign))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get("/campaigns/{$campaign->id}")->assertNotFound();
    $this->get(route('campaigns.show', $campaign))->assertOk();
});

test('the emails are shown in order with their waits and the time passed since the start', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create(['name' => 'Welcome series']);
    CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create(['subject' => 'Welcome', 'position' => 1]);
    CampaignEmail::factory()->for($campaign)->after(2, DelayUnit::Days)->create(['subject' => 'Tips', 'position' => 2]);
    CampaignEmail::factory()->for($campaign)->after(90, DelayUnit::Minutes)->create(['subject' => 'Offer', 'position' => 3]);

    $this->get(route('campaigns.show', $campaign))
        ->assertOk()
        ->assertSeeInOrder([
            __('campaigns.timeline.start'),
            __('campaigns.timeline.immediately'), __('campaigns.timeline.sent_at_start'), 'Welcome',
            __('campaigns.timeline.wait', ['delay' => DelayUnit::Days->describe(2)]), __('campaigns.timeline.sent_at', ['offset' => DelayUnit::Days->describe(2)]), 'Tips',
            __('campaigns.timeline.wait', ['delay' => DelayUnit::Minutes->describe(90)]), __('campaigns.timeline.sent_at', ['offset' => DelayUnit::describeMinutes(2970)]), 'Offer',
            __('campaigns.timeline.end'),
        ])
        ->assertDontSee(__('campaigns.email.add'));
});

test('an email can be added to the end of the sequence, and its content is written in the editor', function () {
    $this->actingAs(superAdmin());
    $campaign = campaignWithEmails('First');

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog')
        ->assertDispatched('open-modal', name: 'campaign-email')
        ->set('subject', ' Second ')
        ->set('newEmailFormat', EmailFormat::Blocks->value)
        ->set('delayValue', 6)
        ->set('delayUnit', DelayUnit::Hours->value)
        ->call('saveEmail')
        ->assertHasNoErrors()
        ->assertRedirect(route('campaigns.emails.edit', [$campaign, $campaign->emails()->get()->last()]));

    $email = $campaign->emails()->get()->last();

    expect(emailSubjects($campaign))->toBe(['First', 'Second'])
        ->and($email->format)->toBe(EmailFormat::Blocks)
        ->and($email->hasContent())->toBeFalse()
        ->and($email->position)->toBe(2)
        ->and($email->delay_value)->toBe(6)
        ->and($email->delay_unit)->toBe(DelayUnit::Hours)
        ->and($email->delayInMinutes())->toBe(360);
});

test('the first email defaults to being sent right away', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog')
        ->assertSet('delayValue', '0')
        ->assertSet('delayUnit', DelayUnit::Minutes->value);
});

test('the email fields are validated', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog')
        ->set('subject', '  ')
        ->set('newEmailFormat', 'pdf')
        ->set('delayValue', -1)
        ->set('delayUnit', 'weeks')
        ->call('saveEmail')
        ->assertHasErrors(['subject' => 'required', 'newEmailFormat', 'delayValue' => 'min', 'delayUnit'])
        ->set('delayValue', '')
        ->call('saveEmail')
        ->assertHasErrors(['delayValue' => 'required'])
        ->set('delayValue', 10000)
        ->call('saveEmail')
        ->assertHasErrors(['delayValue' => 'max']);

    expect($campaign->emails()->count())->toBe(0);
});

test('an email can be edited', function () {
    $this->actingAs(superAdmin());
    $campaign = campaignWithEmails('First');
    $email = $campaign->emails()->sole();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog', $email->id)
        ->assertSet('subject', 'First')
        ->assertSet('delayValue', '1')
        ->assertSet('delayUnit', DelayUnit::Days->value)
        ->set('subject', 'Renamed')
        ->set('delayValue', 15)
        ->set('delayUnit', DelayUnit::Minutes->value)
        ->call('saveEmail')
        ->assertHasNoErrors();

    $email->refresh();

    expect($email->subject)->toBe('Renamed')
        ->and($email->delayInMinutes())->toBe(15)
        ->and($email->position)->toBe(1);
});

test('the emails can be reordered by dragging and by the move buttons', function () {
    $this->actingAs(superAdmin());
    $campaign = campaignWithEmails('A', 'B', 'C', 'D');
    $emailIds = $campaign->emails()->pluck('id', 'subject');

    $component = Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('sortEmail', $emailIds['D'], 0);

    expect(emailSubjects($campaign))->toBe(['D', 'A', 'B', 'C'])
        ->and($campaign->emails()->pluck('position')->all())->toBe([1, 2, 3, 4]);

    $component->call('sortEmail', $emailIds['D'], 99);
    expect(emailSubjects($campaign))->toBe(['A', 'B', 'C', 'D']);

    $component->call('moveEmail', $emailIds['B'], -1);
    expect(emailSubjects($campaign))->toBe(['B', 'A', 'C', 'D']);

    $component->call('moveEmail', $emailIds['C'], 1);
    expect(emailSubjects($campaign))->toBe(['B', 'A', 'D', 'C']);
});

test('deleting an email closes the gap in the numbering', function () {
    $this->actingAs(superAdmin());
    $campaign = campaignWithEmails('A', 'B', 'C');
    $emailB = $campaign->emails()->where('subject', 'B')->sole();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('confirmDelete', $emailB->id)
        ->assertDispatched('open-modal', name: 'delete-campaign-email')
        ->assertSee('B')
        ->call('deleteEmail');

    expect(emailSubjects($campaign))->toBe(['A', 'C'])
        ->and($campaign->emails()->pluck('position')->all())->toBe([1, 2]);
});

test('emails of another campaign cannot be touched', function () {
    $this->actingAs(superAdmin());
    $campaign = campaignWithEmails('Mine');
    $otherEmail = campaignWithEmails('Theirs')->emails()->sole();

    foreach ([['openEmailDialog', $otherEmail->id], ['sortEmail', $otherEmail->id, 0], ['confirmDelete', $otherEmail->id]] as $call) {
        Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
            ->call(...$call)
            ->assertNotFound();
    }

    expect($otherEmail->fresh()->subject)->toBe('Theirs');
});

test('users without the update permission cannot change the sequence', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = campaignWithEmails('A', 'B');
    $email = $campaign->emails()->first();

    foreach ([['openEmailDialog'], ['sortEmail', $email->id, 1], ['confirmDelete', $email->id]] as $call) {
        Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
            ->call(...$call)
            ->assertForbidden();
    }

    expect(emailSubjects($campaign))->toBe(['A', 'B']);
});
