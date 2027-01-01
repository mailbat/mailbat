<?php

use App\Enums\ApiAbility;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Jobs\ImportSubscribers;
use App\Jobs\SendCampaignEmail;
use App\Mail\CampaignMail;
use App\Models\ApiToken;
use App\Models\BlockedAddress;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use App\Models\SubscriptionForm;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

test('an address, its domain and the parent domains block it, in any letters', function (string $entry, string $email, bool $blocked) {
    BlockedAddress::factory()->create(['value' => $entry]);

    expect(BlockedAddress::isBlocked($email))->toBe($blocked);
})->with([
    'the address' => ['spam@example.com', 'Spam@Example.com', true],
    'another address of the domain' => ['spam@example.com', 'anna@example.com', false],
    'the domain' => ['mailinator.com', 'anna@mailinator.com', true],
    'a subdomain' => ['mailinator.com', 'anna@eu.mailinator.com', true],
    'a domain that only ends the same' => ['mailinator.com', 'anna@notmailinator.com', false],
]);

test('the entries are read as addresses or domains', function (string $entry, ?string $expected) {
    expect(BlockedAddress::normalize($entry))->toBe($expected);
})->with([
    'an address' => [' Spam@Example.COM ', 'spam@example.com'],
    'a domain' => ['Mailinator.com', 'mailinator.com'],
    'a domain with an at sign' => ['@mailinator.com', 'mailinator.com'],
    'a wildcard domain' => ['*.mailinator.com', 'mailinator.com'],
    'a word' => ['spam', null],
    'an address with a space' => ['anna @example.com', null],
]);

test('a blocked address cannot subscribe through a form', function () {
    BlockedAddress::factory()->create(['value' => 'mailinator.com']);
    $form = SubscriptionForm::factory()->create();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@mailinator.com'])
        ->assertRedirect(route('subscription-forms.show', $form))
        ->assertSessionHasErrors(['email' => __('blocklist.validation')]);

    expect(Subscriber::query()->count())->toBe(0);
});

test('a blocked address cannot be added through the api or the subscriber form', function () {
    BlockedAddress::factory()->create(['value' => 'spam@example.com']);
    [, $token] = ApiToken::issue(User::factory()->create(), 'Shop', [ApiAbility::SubscribersWrite->value]);

    $this->postJson(route('api.v1.subscribers.store'), ['email' => 'SPAM@example.com'], ['Authorization' => 'Bearer '.$token])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersCreate));
    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'spam@example.com')
        ->call('save')
        ->assertHasErrors('email');

    expect(Subscriber::query()->count())->toBe(0);
});

test('the import skips the blocked rows as failed', function () {
    Storage::fake(SubscriberImport::DISK);
    BlockedAddress::factory()->create(['value' => 'mailinator.com']);
    Storage::disk(SubscriberImport::DISK)->put('subscriber-imports/test.csv', "email\nanna@example.com\nbela@mailinator.com\n");
    $subscriberImport = SubscriberImport::factory()->create(['file_path' => 'subscriber-imports/test.csv', 'total_rows' => 2]);

    ImportSubscribers::dispatchSync($subscriberImport);

    expect(Subscriber::query()->pluck('email')->all())->toBe(['anna@example.com'])
        ->and($subscriberImport->fresh())
        ->created_count->toBe(1)
        ->failed_count->toBe(1)
        ->failures->toBe([['line' => 3, 'email' => 'bela@mailinator.com', 'reason' => 'blocked']]);
});

test('a stored subscriber whose address got blocked gets no more campaign emails', function () {
    $list = MailingList::factory()->create();
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()->subDay()]);
    $campaign->mailingLists()->attach($list);
    $email = CampaignEmail::factory()->for($campaign)->create(['position' => 1]);
    $recipient = CampaignRecipient::factory()->for($campaign)->create(['next_campaign_email_id' => $email->id]);
    $recipient->subscriber->mailingLists()->attach($list);
    BlockedAddress::factory()->create(['value' => $recipient->subscriber->email]);

    (new SendCampaignEmail($recipient))->handle();

    Mail::assertNotSent(CampaignMail::class);
    expect($recipient->fresh()->status)->toBe(CampaignRecipientStatus::Cancelled);
});

test('a blocked address gets no confirmation email', function () {
    $list = MailingList::factory()->create(['requires_double_opt_in' => true]);
    $subscriber = Subscriber::factory()->unconfirmed()->create(['email' => 'anna@mailinator.com']);
    BlockedAddress::factory()->create(['value' => 'mailinator.com']);

    $subscriber->mailingLists()->attach($list);

    Mail::assertNothingQueued();
});

test('the blocklist page adds many entries at once, skipping the ones already on it', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate));
    BlockedAddress::factory()->create(['value' => 'mailinator.com']);
    Subscriber::factory()->create(['email' => 'anna@guerrillamail.com']);

    Livewire::test('pages::blocklist.index-page')
        ->set('entries', "Mailinator.com\n\nspam@example.com\n*.guerrillamail.com\n")
        ->set('reason', 'Disposable')
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('entries', '')
        ->assertSee('guerrillamail.com')
        ->assertSee(trans_choice('blocklist.matching_subscribers', 1, ['count' => 1]));

    expect(BlockedAddress::query()->orderBy('value')->pluck('reason', 'value')->all())->toBe([
        'guerrillamail.com' => 'Disposable',
        'mailinator.com' => null,
        'spam@example.com' => 'Disposable',
    ]);
});

test('lines that are neither an address nor a domain add nothing', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate));

    Livewire::test('pages::blocklist.index-page')
        ->set('entries', "mailinator.com\nnot an address")
        ->call('add')
        ->assertHasErrors('entries')
        ->assertSee('not an address');

    expect(BlockedAddress::query()->count())->toBe(0);
});

test('the blocklist can be viewed with the view permission and changed with the update permission', function () {
    $blockedAddress = BlockedAddress::factory()->create(['value' => 'mailinator.com']);

    $this->actingAs(userWithPermissions());
    $this->get(route('blocklist.index'))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    $this->get(route('blocklist.index'))->assertOk()->assertSee('mailinator.com');
    Livewire::test('pages::blocklist.index-page')->call('delete', $blockedAddress->id)->assertForbidden();
    Livewire::test('pages::blocklist.index-page')->set('entries', 'spam.com')->call('add')->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate));
    Livewire::test('pages::blocklist.index-page')->call('delete', $blockedAddress->id);

    expect(BlockedAddress::query()->count())->toBe(0);
});
