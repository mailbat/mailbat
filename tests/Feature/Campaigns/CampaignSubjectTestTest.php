<?php

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Enums\SubjectTestMetric;
use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * A campaign for one list with the given number of subscribers, its first email testing the subjects "A" and "B".
 *
 * @param  array<string, mixed>  $emailAttributes
 * @return array{0: Campaign, 1: CampaignEmail}
 */
function campaignWithSubjectTest(CampaignType $type, int $subscriberCount, array $emailAttributes = []): array
{
    $mailingList = MailingList::factory()->create();
    $mailingList->subscribers()->attach(Subscriber::factory()->count($subscriberCount)->create());

    $campaign = Campaign::factory()->create(['type' => $type]);
    $campaign->mailingLists()->attach($mailingList);
    $email = CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create([
        'subject' => 'A',
        'alternative_subjects' => ['B'],
        'position' => 1,
        ...$emailAttributes,
    ]);

    return [$campaign, $email];
}

test('without a winner test the recipients are split between the subjects, and each delivery records its variant', function () {
    Mail::fake();
    [$campaign] = campaignWithSubjectTest(CampaignType::Drip, 4);

    $campaign->start();
    $this->artisan('campaigns:send-due')->assertSuccessful();

    $deliveries = $campaign->deliveries()->with('recipient')->get();
    expect($deliveries)->toHaveCount(4);

    foreach ($deliveries as $delivery) {
        $expectedVariant = $delivery->recipient->id % 2;

        expect($delivery->subject_variant)->toBe($expectedVariant)
            ->and($delivery->subject)->toBe(['A', 'B'][$expectedVariant]);
    }

    expect($deliveries->pluck('subject_variant')->unique()->sort()->values()->all())->toBe([0, 1]);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->envelope()->subject === 'B');
});

test('a drip campaign ignores the winner settings and sends every subject', function () {
    Mail::fake();
    [$campaign] = campaignWithSubjectTest(CampaignType::Drip, 4, ['subject_test_percentage' => 10, 'subject_test_hours' => 2]);

    $campaign->start();
    $this->artisan('campaigns:send-due');

    expect($campaign->deliveries()->count())->toBe(4)
        ->and($campaign->recipients()->where('awaits_subject_winner', true)->exists())->toBeFalse();
});

test('a broadcast winner test goes to the test share first, then the best subject goes to the rest', function () {
    Mail::fake();
    $this->freezeSecond();
    [$campaign, $email] = campaignWithSubjectTest(CampaignType::Broadcast, 20, [
        'subject_test_percentage' => 20,
        'subject_test_hours' => 4,
        'subject_test_metric' => SubjectTestMetric::Opens,
    ]);
    CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create(['subject' => 'Next', 'position' => 2]);

    $campaign->start();
    $this->artisan('campaigns:send-due');

    // 20% of 20: two of each subject.
    $testDeliveries = $campaign->deliveries()->get();
    expect($testDeliveries)->toHaveCount(4)
        ->and($testDeliveries->where('subject_variant', 0))->toHaveCount(2)
        ->and($testDeliveries->where('subject_variant', 1))->toHaveCount(2)
        ->and($campaign->recipients()->where('awaits_subject_winner', true)->count())->toBe(16);

    // B is opened more often.
    $testDeliveries->firstWhere('subject_variant', 1)->recordOpen();

    $this->travel(3)->hours();
    $this->artisan('campaigns:send-due');
    expect($campaign->deliveries()->count())->toBe(4)
        ->and($campaign->deliveries()->where('subject', 'Next')->exists())->toBeFalse();

    $this->travel(1)->hours();
    $this->artisan('campaigns:send-due');

    $email->refresh();
    $winnerDeliveries = $campaign->deliveries()->where('campaign_email_id', $email->id)->whereNull('subject_variant')->get();
    expect($email->winning_subject_variant)->toBe(1)
        ->and($email->subject_winner_chosen_at->equalTo(now()))->toBeTrue()
        ->and($winnerDeliveries)->toHaveCount(16)
        ->and($winnerDeliveries->pluck('subject')->unique()->all())->toBe(['B'])
        ->and($campaign->recipients()->where('awaits_subject_winner', true)->exists())->toBeFalse();

    // The next email only went out once everyone had the first one.
    $this->artisan('campaigns:send-due');
    expect($campaign->deliveries()->where('subject', 'Next')->count())->toBe(20)
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Completed);
});

test('the winner is picked by clicks when asked, and the first subject wins a tie', function (array $clickedVariants, int $expectedWinner) {
    Mail::fake();
    $this->freezeSecond();
    [$campaign, $email] = campaignWithSubjectTest(CampaignType::Broadcast, 10, [
        'subject_test_percentage' => 40,
        'subject_test_hours' => 1,
        'subject_test_metric' => SubjectTestMetric::Clicks,
    ]);

    $campaign->start();
    $this->artisan('campaigns:send-due');

    $deliveries = $campaign->deliveries()->get();
    // An open of A does not count for the clicks.
    $deliveries->firstWhere('subject_variant', 0)->recordOpen();
    foreach ($clickedVariants as $variant) {
        $deliveries->firstWhere('subject_variant', $variant)->recordClick('https://example.com');
    }

    $this->travel(1)->hours();
    $this->artisan('campaigns:send-due');

    expect($email->fresh()->winning_subject_variant)->toBe($expectedWinner);
})->with([
    'B clicked' => [[1], 1],
    'nobody clicked' => [[], 0],
    'both clicked' => [[0, 1], 0],
]);

test('no winner is chosen while the broadcast is paused, and stopping it releases nobody', function () {
    Mail::fake();
    $this->freezeSecond();
    [$campaign, $email] = campaignWithSubjectTest(CampaignType::Broadcast, 10, [
        'subject_test_percentage' => 20,
        'subject_test_hours' => 1,
        'subject_test_metric' => SubjectTestMetric::Opens,
    ]);

    $campaign->start();
    $this->artisan('campaigns:send-due');
    $campaign->pause();

    $this->travel(2)->hours();
    $this->artisan('campaigns:send-due');
    expect($email->fresh()->winning_subject_variant)->toBeNull();

    $campaign->stop();
    $this->artisan('campaigns:send-due');

    expect($campaign->deliveries()->count())->toBe(2)
        ->and($campaign->recipients()->where('awaits_subject_winner', true)->exists())->toBeFalse()
        ->and($campaign->recipients()->where('status', CampaignRecipientStatus::Stopped)->count())->toBe(8);
});

test('the editor saves the subjects and the winner settings of a broadcast', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'A']);

    Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $campaign, 'email' => $email])
        ->call('addAlternativeSubject')
        ->set('alternativeSubjects.0', ' B ')
        ->call('addAlternativeSubject')
        ->set('alternativeSubjects.1', 'C')
        ->set('picksSubjectWinner', true)
        ->set('subjectTestPercentage', '30')
        ->set('subjectTestHours', '6')
        ->set('subjectTestMetric', SubjectTestMetric::Clicks->value)
        ->assertSee(__('campaigns.editor.unsaved'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee(__('campaigns.editor.unsaved'));

    expect($email->fresh())
        ->alternative_subjects->toBe(['B', 'C'])
        ->subject_test_percentage->toBe(30)
        ->subject_test_hours->toBe(6)
        ->subject_test_metric->toBe(SubjectTestMetric::Clicks);
});

test('the editor checks the subjects and the winner settings', function (array $changes, string $invalidField) {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'A']);

    $editor = Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $campaign, 'email' => $email])
        ->call('addAlternativeSubject')
        ->set('alternativeSubjects.0', 'B')
        ->set('picksSubjectWinner', true);

    foreach ($changes as $property => $value) {
        $editor->set($property, $value);
    }

    $editor->call('save')->assertHasErrors($invalidField);

    expect($email->fresh()->alternative_subjects)->toBeNull();
})->with([
    'empty subject' => [['alternativeSubjects.0' => ' '], 'alternativeSubjects.0'],
    'same as the subject' => [['alternativeSubjects.0' => 'A'], 'alternativeSubjects.0'],
    'too small a test group' => [['subjectTestPercentage' => 4], 'subjectTestPercentage'],
    'too large a test group' => [['subjectTestPercentage' => 51], 'subjectTestPercentage'],
    'too long a test' => [['subjectTestHours' => 73], 'subjectTestHours'],
    'no test length' => [['subjectTestHours' => 0], 'subjectTestHours'],
]);

test('the editor does not let the opens decide while they are not tracked', function () {
    $this->actingAs(superAdmin());
    Setting::setValue(SettingField::TrackingOpens->value, 'disabled');
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'A']);

    Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $campaign, 'email' => $email])
        ->call('addAlternativeSubject')
        ->set('alternativeSubjects.0', 'B')
        ->set('picksSubjectWinner', true)
        ->assertSet('subjectTestMetric', SubjectTestMetric::Clicks->value)
        ->set('subjectTestMetric', SubjectTestMetric::Opens->value)
        ->call('save')
        ->assertHasErrors('subjectTestMetric');
});

test('a drip email keeps no winner settings, and removing the alternatives ends the test', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => CampaignType::Drip]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'A', 'alternative_subjects' => ['B']]);

    $editor = Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $campaign, 'email' => $email])
        ->assertDontSee(__('campaigns.subject_test.picks_winner'))
        ->set('picksSubjectWinner', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($email->fresh())->alternative_subjects->toBe(['B'])->subject_test_percentage->toBeNull();

    $editor->call('removeAlternativeSubject', 0)->call('save');

    expect($email->fresh()->alternative_subjects)->toBeNull();
});

test('the statistics show the results of the subject test and its winner', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast, 'status' => 'completed', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create([
        'subject' => 'Spring sale',
        'alternative_subjects' => ['Last chance'],
        'subject_test_percentage' => 20,
        'subject_test_hours' => 4,
        'subject_test_metric' => SubjectTestMetric::Opens,
        'winning_subject_variant' => 1,
        'dispatched_at' => now(),
        'subject_winner_chosen_at' => now(),
    ]);
    $recipient = CampaignRecipient::factory()->for($campaign)->create();
    CampaignDelivery::factory()->for($email, 'email')->for($recipient, 'recipient')->create(['subject_variant' => 1, 'opened_at' => now(), 'status' => CampaignDeliveryStatus::Sent]);

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])
        ->assertSeeHtml('data-test="subject-test-results"')
        ->assertSee('Spring sale')
        ->assertSee('Last chance')
        ->assertSeeHtml('data-test="subject-test-winner"')
        ->assertSee('(100%)');
});

test('a duplicated campaign keeps the subject test but not its outcome', function () {
    [$campaign] = campaignWithSubjectTest(CampaignType::Broadcast, 0, [
        'subject_test_percentage' => 20,
        'subject_test_hours' => 4,
        'subject_test_metric' => SubjectTestMetric::Clicks,
        'winning_subject_variant' => 1,
        'subject_winner_chosen_at' => now(),
    ]);

    expect($campaign->duplicate()->emails()->sole())
        ->alternative_subjects->toBe(['B'])
        ->subject_test_percentage->toBe(20)
        ->subject_test_hours->toBe(4)
        ->subject_test_metric->toBe(SubjectTestMetric::Clicks)
        ->winning_subject_variant->toBeNull();
});
