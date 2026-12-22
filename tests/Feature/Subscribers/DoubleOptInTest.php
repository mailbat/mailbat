<?php

use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingList;
use App\Models\Subscriber;
use Database\Seeders\MailingListSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

test('an unconfirmed subscriber put on a double opt-in list gets the confirmation mail', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create(['email' => 'anna@example.com']);

    $mailingList->subscribers()->attach($subscriber);

    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com')
        && $mail->subscriber->is($subscriber)
        && $mail->mailingList->is($mailingList));
});

test('the mail is sent whichever side the subscriber is attached from', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();

    $subscriber->mailingLists()->attach($mailingList);

    Mail::assertQueued(SubscriptionConfirmationMail::class, 1);
});

test('no confirmation mail goes out for lists without double opt-in or for subscribers not waiting for confirmation', function () {
    $doubleOptInList = MailingList::factory()->doubleOptIn()->create();
    $plainList = MailingList::factory()->create();

    $plainList->subscribers()->attach(Subscriber::factory()->unconfirmed()->create());
    $doubleOptInList->subscribers()->attach([
        Subscriber::factory()->create()->id,
        Subscriber::factory()->unsubscribed()->create()->id,
        Subscriber::factory()->bounced()->create()->id,
    ]);

    Mail::assertNothingQueued();
});

test('adding subscribers on the list page sends the confirmation mails', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $unconfirmed = Subscriber::factory()->unconfirmed()->create();
    $subscribed = Subscriber::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('selectedSubscribers', [$unconfirmed->uuid, $subscribed->uuid])
        ->call('addSelectedSubscribers')
        ->assertHasNoErrors();

    Mail::assertQueued(SubscriptionConfirmationMail::class, 1);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo($unconfirmed->email));
});

test('the demo seeder does not send confirmation mails', function () {
    Subscriber::factory()->unconfirmed()->count(3)->create();

    $this->seed(MailingListSeeder::class);

    Mail::assertNothingQueued();
});

test('the confirmation mail links to the signed confirmation page', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create(['name' => 'Hírlevél']);
    $subscriber = Subscriber::factory()->unconfirmed()->create();

    $mail = new SubscriptionConfirmationMail($subscriber, $mailingList);

    $mail->assertHasSubject(__('subscriptions.mail.subject', ['list' => 'Hírlevél']));
    $mail->assertSeeInHtml(__('subscriptions.mail.button'));
    $mail->assertSeeInHtml(route('subscriptions.confirm', ['subscriber' => $subscriber, 'mailingList' => $mailingList]));
    $mail->assertSeeInHtml('signature=');
});

test('opening the link only asks for confirmation', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create(['name' => 'Hírlevél']);
    $subscriber = Subscriber::factory()->unconfirmed()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber);

    $this->get(SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList))
        ->assertOk()
        ->assertSee(__('subscriptions.page.pending.body', ['email' => 'anna@example.com', 'list' => 'Hírlevél']))
        ->assertSee(__('subscriptions.page.pending.button'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unconfirmed);
});

test('submitting the confirmation subscribes the subscriber', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();
    $mailingList->subscribers()->attach($subscriber);

    $this->post(SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList))
        ->assertOk()
        ->assertSee(__('subscriptions.page.confirmed.heading'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);

    $this->get(SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList))
        ->assertSee(__('subscriptions.page.already_confirmed.heading'));
});

test('tampered, expired or stale links do not confirm', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $otherList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();
    $mailingList->subscribers()->attach($subscriber);

    $unsignedUrl = route('subscriptions.confirm', ['subscriber' => $subscriber, 'mailingList' => $mailingList]);
    $this->post($unsignedUrl)->assertOk()->assertSee(__('subscriptions.page.invalid.heading'));

    $expiredUrl = URL::temporarySignedRoute('subscriptions.confirm', now()->subMinute(), ['subscriber' => $subscriber, 'mailingList' => $mailingList]);
    $this->post($expiredUrl)->assertSee(__('subscriptions.page.invalid.heading'));

    $notOnListUrl = SubscriptionConfirmationMail::confirmationUrl($subscriber, $otherList);
    $this->post($notOnListUrl)->assertSee(__('subscriptions.page.invalid.heading'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unconfirmed);

    $subscriber->update(['status' => SubscriberStatus::Unsubscribed]);

    $this->post(SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList))
        ->assertSee(__('subscriptions.page.not_confirmable.heading'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);
});

test('the confirmation link expires after a week', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();
    $mailingList->subscribers()->attach($subscriber);
    $url = SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList);

    $this->travel(SubscriptionConfirmationMail::LINK_LIFETIME_IN_DAYS)->days();
    $this->travel(1)->minute();

    $this->post($url)->assertSee(__('subscriptions.page.invalid.heading'));
});

test('a subscribed subscriber confirms a double opt-in list they signed up for', function () {
    $this->freezeSecond();
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($subscriber, ConsentSource::Form->membership('Footer form', '203.0.113.5'));
    $url = SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList);

    $this->get($url)->assertOk()->assertSee(__('subscriptions.page.pending.button'));

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->post($url)
        ->assertOk()
        ->assertSee(__('subscriptions.page.confirmed.heading'));

    $this->assertDatabaseHas('mailing_list_subscriber', [
        'mailing_list_id' => $mailingList->id,
        'subscriber_id' => $subscriber->id,
        'confirmed_at' => now(),
        'confirmed_ip_address' => '198.51.100.7',
    ]);
    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('a subscribed address a user puts on a double opt-in list needs no confirmation', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->create();

    $mailingList->subscribers()->attach($subscriber, ConsentSource::Admin->membership('Admin', '203.0.113.5'));

    $this->get(SubscriptionConfirmationMail::confirmationUrl($subscriber, $mailingList))
        ->assertOk()
        ->assertSee(__('subscriptions.page.already_confirmed.heading'));
    $this->assertDatabaseHas('mailing_list_subscriber', ['subscriber_id' => $subscriber->id, 'requires_confirmation' => false]);
});
