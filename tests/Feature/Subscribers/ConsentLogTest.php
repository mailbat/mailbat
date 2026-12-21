<?php

use App\Enums\ConsentSource;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use App\Models\SubscriptionForm;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

/**
 * The membership of the subscriber on the list, with its consent columns.
 */
function membershipOf(Subscriber $subscriber, MailingList $mailingList): object
{
    return $subscriber->mailingLists()->whereKey($mailingList->id)->firstOrFail()->pivot;
}

test('signing up on a form records the form and the visitor address', function () {
    $form = SubscriptionForm::factory()->create(['name' => 'Footer form']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    $membership = membershipOf(Subscriber::sole(), $form->mailingList);

    expect($membership->source)->toBe(ConsentSource::Form)
        ->and($membership->source_name)->toBe('Footer form')
        ->and($membership->ip_address)->toBe('203.0.113.7')
        ->and($membership->created_at)->not->toBeNull()
        ->and($membership->confirmed_at)->toBeNull();
});

test('confirming a double opt-in subscription records the time and address of the confirmation', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();
    $mailingList->subscribers()->attach($subscriber);
    $url = SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get($url);
    expect(membershipOf($subscriber, $mailingList)->confirmed_at)->toBeNull();

    $this->travelTo(now()->addMinute());
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post($url);

    $membership = membershipOf($subscriber, $mailingList);

    expect($membership->confirmed_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($membership->confirmed_ip_address)->toBe('198.51.100.9');
});

test('an imported subscriber records the file and the address of the user who imported it', function () {
    $mailingList = MailingList::factory()->create();
    Storage::disk(SubscriberImport::DISK)->put('subscriber-imports/test.csv', "email\nanna@example.com\n");

    SubscriberImport::factory()->create([
        'file_name' => 'march.csv',
        'file_path' => 'subscriber-imports/test.csv',
        'columns' => [['header' => 'email', 'target' => 'email']],
        'mailing_list_ids' => [$mailingList->id],
        'ip_address' => '192.0.2.44',
    ])->run();

    $membership = membershipOf(Subscriber::sole(), $mailingList);

    expect($membership->source)->toBe(ConsentSource::Import)
        ->and($membership->source_name)->toBe('march.csv')
        ->and($membership->ip_address)->toBe('192.0.2.44');
});

test('a subscriber put on a list by a user records the user and their address', function () {
    $admin = superAdmin(['name' => 'Admin Anna']);
    $this->actingAs($admin);
    $mailingList = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('selectedSubscribers', [$subscriber->uuid])
        ->call('addSelectedSubscribers');

    $membership = membershipOf($subscriber, $mailingList);

    expect($membership->source)->toBe(ConsentSource::Admin)
        ->and($membership->source_name)->toBe('Admin Anna')
        ->and($membership->ip_address)->not->toBeNull();
});

test('the subscriber page shows the consent log, also of memberships from before it was recorded', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();
    $recorded = MailingList::factory()->create(['name' => 'Newsletter']);
    $old = MailingList::factory()->create(['name' => 'Old list']);
    $recorded->subscribers()->attach($subscriber, ConsentSource::Form->membership('Footer form', '203.0.113.7'));
    $old->subscribers()->attach($subscriber);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->assertSeeHtml('data-test="consent-log"')
        ->assertSee('Newsletter')
        ->assertSee('203.0.113.7')
        ->assertSee(ConsentSource::Form->label())
        ->assertSee('Footer form')
        ->assertSee('Old list')
        ->assertSee(__('consent.unknown_source'));

    Livewire::test('pages::subscribers.form-page')->assertDontSeeHtml('data-test="consent-log"');
});
