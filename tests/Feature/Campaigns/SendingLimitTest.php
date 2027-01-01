<?php

use App\Enums\CampaignStatus;
use App\Enums\SettingField;
use App\Jobs\SendCampaignEmail;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Recipients of a running campaign waiting for its email, due the given minutes ago.
 *
 * @return list<CampaignRecipient>
 */
function dueRecipients(int $count, int $dueMinutesAgo, ?Campaign $campaign = null): array
{
    $campaign ??= Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDay()]);
    $email = $campaign->emails()->first() ?? CampaignEmail::factory()->for($campaign)->create(['position' => 1]);

    return CampaignRecipient::factory()->count($count)->for($campaign)->create([
        'next_campaign_email_id' => $email->id,
        'next_send_at' => now()->subMinutes($dueMinutesAgo),
    ])->all();
}

/**
 * Recipients of another running campaign whose emails were queued and wait for the worker. Inserted in bulk, as the
 * queue holds a thousand of them before it is full.
 */
function waitingInQueue(int $count): void
{
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDay()]);

    DB::table('subscribers')->insert(array_map(fn (int $index): array => [
        'uuid' => (string) Str::uuid7(),
        'email' => "waiting{$index}@example.com",
        'status' => 'subscribed',
        'created_at' => now(),
        'updated_at' => now(),
    ], range(1, $count)));

    DB::table('campaign_recipients')->insertUsing(
        ['campaign_id', 'subscriber_id', 'status', 'queued_at', 'created_at', 'updated_at'],
        DB::table('subscribers')->where('email', 'like', 'waiting%@example.com')
            ->selectRaw('?, id, ?, ?, ?, ?', [$campaign->id, 'active', now(), now(), now()]),
    );
}

/**
 * Emails sent the given seconds ago, inserted in bulk.
 */
function sentEmails(int $count, int $secondsAgo): void
{
    $recipient = CampaignRecipient::factory()->create();

    DB::table('campaign_deliveries')->insert(array_map(fn (): array => [
        'campaign_id' => $recipient->campaign_id,
        'campaign_recipient_id' => $recipient->id,
        'subject' => 'Sent',
        'status' => 'sent',
        'sent_at' => now()->subSeconds($secondsAgo),
        'created_at' => now(),
        'updated_at' => now(),
    ], range(1, $count)));
}

/**
 * @return list<int>
 */
function queuedRecipientIds(): array
{
    return Queue::pushed(SendCampaignEmail::class)->map(fn (SendCampaignEmail $job): int => $job->recipient->id)->values()->all();
}

test('the per minute limit holds back the emails while the queued ones wait for the worker', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 2);
    $recipients = dueRecipients(5, 1);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 2 (sending limit reached)')->assertSuccessful();
    expect(queuedRecipientIds())->toBe([$recipients[0]->id, $recipients[1]->id]);

    // The worker has not taken them yet: nothing more is queued.
    $this->artisan('campaigns:send-due');
    expect(queuedRecipientIds())->toHaveCount(2);

    // It took one of them.
    $recipients[0]->update(['queued_at' => null]);
    $this->artisan('campaigns:send-due');
    expect(queuedRecipientIds())->toBe([$recipients[0]->id, $recipients[1]->id, $recipients[2]->id])
        ->and($recipients[4]->refresh()->next_send_at)->not->toBeNull();
});

test('the per hour limit counts the emails sent in the last hour', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerHour->value, 10);
    CampaignDelivery::factory()->count(7)->create(['sent_at' => now()->subMinutes(50)]);
    CampaignDelivery::factory()->count(5)->create(['sent_at' => now()->subMinutes(61)]);
    dueRecipients(1, 1)[0]->update(['next_send_at' => null, 'queued_at' => now()->subMinute()]);
    dueRecipients(5, 1);

    $this->artisan('campaigns:send-due');

    expect(queuedRecipientIds())->toHaveCount(2);
});

test('the stricter of the two limits applies', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 100);
    Setting::setValue(SettingField::SendingPerHour->value, 3);
    dueRecipients(5, 1);

    $this->artisan('campaigns:send-due');

    expect(queuedRecipientIds())->toHaveCount(3);
});

test('the campaigns share the limit: the longest due emails go first', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 3);
    $first = dueRecipients(3, 1);
    $second = dueRecipients(2, 30);

    $this->artisan('campaigns:send-due');

    expect(queuedRecipientIds())->toBe([$second[0]->id, $second[1]->id, $first[0]->id]);
});

test('emails lost from the queue long ago do not hold back the limits', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 2);
    dueRecipients(1, 1)[0]->update(['next_send_at' => null, 'queued_at' => now()->subHours(25)]);
    dueRecipients(2, 1);

    $this->artisan('campaigns:send-due');

    expect(queuedRecipientIds())->toHaveCount(2);
});

test('without limits every due email is queued', function () {
    Queue::fake();
    dueRecipients(3, 1);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 3.');

    expect(queuedRecipientIds())->toHaveCount(3);
});

test('without limits the queue is filled up to a thousand emails', function () {
    Queue::fake();
    waitingInQueue(998);
    $recipients = dueRecipients(3, 1);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 2 (queue full)');

    expect(queuedRecipientIds())->toBe([$recipients[0]->id, $recipients[1]->id])
        ->and($recipients[2]->refresh()->next_send_at)->not->toBeNull();
});

test('the queue grows to twice the emails sent in the last minute', function () {
    Queue::fake();
    sentEmails(700, secondsAgo: 30);
    sentEmails(300, secondsAgo: 90);
    waitingInQueue(1397);
    dueRecipients(5, 1);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 3 (queue full)');

    expect(queuedRecipientIds())->toHaveCount(3);
});

test('a sending limit above what fits in the queue leaves the rest for the next run', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 5000);
    waitingInQueue(999);
    dueRecipients(2, 1);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 1 (queue full)');

    expect(queuedRecipientIds())->toHaveCount(1);
});

test('a job taken by the worker no longer counts as waiting in the queue', function () {
    Mail::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 1);
    [$recipient] = dueRecipients(1, 1);
    $recipient->subscriber->mailingLists()->attach($list = MailingList::factory()->create());
    $recipient->campaign->mailingLists()->attach($list);

    $this->artisan('campaigns:send-due');

    expect($recipient->refresh()->queued_at)->toBeNull()
        ->and($recipient->deliveries()->count())->toBe(1);
});

test('the limits are whole numbers of at least one', function (string $value) {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'sending'])
        ->set('values.sending.per_minute', $value)
        ->call('save')
        ->assertHasErrors('values.sending.per_minute');
})->with(['zero' => '0', 'negative' => '-5', 'fraction' => '1.5']);

test('an empty limit means no limit', function () {
    $this->actingAs(superAdmin());
    Setting::setValue(SettingField::SendingPerHour->value, 500);

    Livewire::test('pages::system-settings.index-page', ['group' => 'sending'])
        ->set('values.sending.per_minute', '60')
        ->set('values.sending.per_hour', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue(SettingField::SendingPerMinute->value))->toBe(60)
        ->and(Setting::getValue(SettingField::SendingPerHour->value))->toBeNull();
});
