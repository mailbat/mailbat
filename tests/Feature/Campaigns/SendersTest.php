<?php

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Jobs\SendCampaignEmail;
use App\Mail\CampaignMail;
use App\Mail\TestMail;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Sender;
use App\Models\Setting;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * A running campaign with recipients whose email is due, the longest due first when several campaigns are made.
 *
 * @param  array<string, mixed>  $attributes
 * @return list<CampaignRecipient>
 */
function dueRecipientsOf(int $count, array $attributes = [], int $dueMinutesAgo = 1): array
{
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDay(), ...$attributes]);
    $email = CampaignEmail::factory()->for($campaign)->create(['position' => 1]);

    return CampaignRecipient::factory()->count($count)->for($campaign)->create([
        'next_campaign_email_id' => $email->id,
        'next_send_at' => now()->subMinutes($dueMinutesAgo),
    ])->all();
}

/**
 * The sender ids the queued emails were given, in the order they were queued (null: the default sender).
 *
 * @return list<int|null>
 */
function queuedSenderIds(): array
{
    return Queue::pushed(SendCampaignEmail::class)->map(fn (SendCampaignEmail $job): ?int => $job->recipient->sender_id)->values()->all();
}

test('the emails of a campaign are queued for its sender, sent through it and recorded with it', function () {
    Mail::fake();
    $sender = Sender::factory()->create(['from_address' => 'news@example.com']);
    [$recipient] = dueRecipientsOf(1, ['sender_id' => $sender->id]);
    $recipient->subscriber->mailingLists()->attach($list = MailingList::factory()->create());
    $recipient->campaign->mailingLists()->attach($list);

    $this->artisan('campaigns:send-due')->assertSuccessful();

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->mailer === $sender->mailerName());
    expect(CampaignDelivery::sole()->sender_id)->toBe($sender->id)
        ->and(config('mail.mailers.'.$sender->mailerName()))->toMatchArray(['host' => $sender->host, 'from' => ['address' => 'news@example.com', 'name' => config('mail.from.name')]]);
});

test('every sender has its own limits: only the campaigns of a sender that reached them wait', function () {
    Queue::fake();
    Setting::setValue(SettingField::SendingPerMinute->value, 1);
    $sender = Sender::factory()->limited(perMinute: 2)->create();
    $unlimited = Sender::factory()->create();
    dueRecipientsOf(3, ['sender_id' => $sender->id], dueMinutesAgo: 30);
    dueRecipientsOf(2, dueMinutesAgo: 20);
    dueRecipientsOf(2, ['sender_id' => $unlimited->id], dueMinutesAgo: 10);

    $this->artisan('campaigns:send-due')->expectsOutputToContain('queued: 5 (sending limit reached)');

    expect(queuedSenderIds())->toBe([$sender->id, $sender->id, null, $unlimited->id, $unlimited->id]);
});

test('the hourly limit of a sender counts only its own emails of the last hour', function () {
    Queue::fake();
    $sender = Sender::factory()->limited(perMinute: null, perHour: 3)->create();
    CampaignDelivery::factory()->count(2)->create(['sender_id' => $sender->id, 'sent_at' => now()->subMinutes(30)]);
    CampaignDelivery::factory()->count(5)->create(['sent_at' => now()->subMinutes(30)]);
    dueRecipientsOf(3, ['sender_id' => $sender->id]);

    $this->artisan('campaigns:send-due');

    expect(queuedSenderIds())->toBe([$sender->id]);
});

test('a campaign that rotates its senders goes through the active ones in turn, skipping those at their limits', function () {
    Queue::fake();
    [$first, $second] = Sender::factory()->count(2)->create();
    $limited = Sender::factory()->limited(perMinute: 1)->create();
    Sender::factory()->inactive()->create();
    dueRecipientsOf(6, ['rotates_senders' => true]);

    $this->artisan('campaigns:send-due');

    expect(queuedSenderIds())->toBe([$first->id, $second->id, $limited->id, $first->id, $second->id, $first->id]);
});

test('a campaign whose sender is switched off or deleted goes out through the default one', function () {
    Queue::fake();
    $switchedOff = Sender::factory()->inactive()->create();
    $deleted = Sender::factory()->create();
    dueRecipientsOf(1, ['sender_id' => $switchedOff->id], dueMinutesAgo: 2);
    [$recipient] = dueRecipientsOf(1, ['sender_id' => $deleted->id]);
    $deleted->delete();

    $this->artisan('campaigns:send-due');

    expect(queuedSenderIds())->toBe([null, null])
        ->and($recipient->campaign->fresh()->sender_id)->toBeNull();
});

test('the sender pages need the settings permissions', function () {
    $sender = Sender::factory()->create();

    $this->actingAs(userWithPermissions(Permission::SettingsView));
    $this->get(route('senders.index'))->assertOk()->assertSee($sender->name)->assertSee(__('senders.default'));
    $this->get(route('senders.create'))->assertForbidden();
    Livewire::test('pages::senders.form-page', ['sender' => $sender])->call('save')->assertForbidden();

    $this->actingAs(userWithPermissions());
    $this->get(route('senders.index'))->assertForbidden();
});

test('a sender is created with its connection, sender address and limits', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));

    Livewire::test('pages::senders.form-page')
        ->set('name', 'Marketing')
        ->set('host', 'email-smtp.eu-central-1.amazonaws.com')
        ->set('encryption', 'ssl')
        ->set('username', 'AKIA123')
        ->set('password', 'smtp-secret')
        ->set('fromAddress', 'news@example.com')
        ->set('perMinute', '50')
        ->call('save')
        ->assertHasNoErrors();

    expect(Sender::sole())
        ->name->toBe('Marketing')
        ->encryption->toBe('ssl')
        ->password->toBe('smtp-secret')
        ->per_minute->toBe(50)
        ->per_hour->toBeNull();
});

test('an empty password keeps the stored one, which is never shown', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));
    $sender = Sender::factory()->create(['password' => 'stored-secret']);

    Livewire::test('pages::senders.form-page', ['sender' => $sender])
        ->assertSet('password', '')
        ->assertDontSee('stored-secret')
        ->set('name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($sender->fresh())->name->toBe('Renamed')->password->toBe('stored-secret');
});

test('the sender form checks its input', function (string $property, string $value) {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));

    Livewire::test('pages::senders.form-page')
        ->set(['name' => 'Marketing', 'host' => 'smtp.example.com', $property => $value])
        ->call('save')
        ->assertHasErrors($property);
})->with([
    'no name' => ['name', ''],
    'a host with a scheme' => ['host', 'smtp://smtp.example.com'],
    'an unknown encryption' => ['encryption', 'starttls'],
    'a port out of range' => ['port', '70000'],
    'a bad sender address' => ['fromAddress', 'news'],
    'a zero limit' => ['perMinute', '0'],
]);

test('a test email goes out through the sender', function () {
    Mail::fake();
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));
    $sender = Sender::factory()->create();

    Livewire::test('pages::senders.form-page', ['sender' => $sender])
        ->set('testMailRecipient', 'anna@example.com')
        ->call('sendTestMail')
        ->assertHasNoErrors();

    Mail::assertSent(TestMail::class, fn (TestMail $mail): bool => $mail->hasTo('anna@example.com') && $mail->mailer === $sender->mailerName());
});

test('a deleted sender disappears from the list', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));
    $sender = Sender::factory()->create();

    Livewire::test('pages::senders.index-page')
        ->call('confirmDelete', $sender->uuid)
        ->call('delete');

    expect(Sender::query()->count())->toBe(0);
});

test('the campaign form chooses the sender, or all of them in turn', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsCreate, Permission::CampaignsUpdate));
    $sender = Sender::factory()->create(['name' => 'Marketing']);
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSee('Marketing')
        ->assertSee(__('senders.campaign.rotate'))
        ->set('selectedSender', $sender->uuid)
        ->call('save')
        ->assertHasNoErrors();
    expect($campaign->fresh())->sender_id->toBe($sender->id)->rotates_senders->toBeFalse();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign->fresh()])
        ->assertSet('selectedSender', $sender->uuid)
        ->set('selectedSender', 'rotate')
        ->call('save');
    expect($campaign->fresh())->sender_id->toBeNull()->rotates_senders->toBeTrue();
});

test('without other senders the campaign form does not offer a choice', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsCreate));

    Livewire::test('pages::campaigns.form-page')->assertDontSee('data-test="campaign-sender"', false);
});
