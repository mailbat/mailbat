<?php

use App\Enums\CampaignRecipientStatus;
use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\URL;

test('every campaign email links to the preferences page, untracked', function () {
    $recipient = CampaignRecipient::factory()->create();
    $mail = new CampaignMail(CampaignEmail::factory()->for($recipient->campaign)->create(['body' => 'Hello!']), $recipient);
    $preferencesUrl = $recipient->subscriber->preferencesUrl();

    $mail->assertSeeInHtml('href="'.e($preferencesUrl).'"', false)
        ->assertSeeInHtml(__('subscriptions.preferences.mail.link'))
        ->assertSeeInText($preferencesUrl);
});

test('the unsubscribe page offers the preferences page instead', function () {
    $subscriber = Subscriber::factory()->create();

    $this->get($subscriber->unsubscribeUrl())
        ->assertOk()
        ->assertSee('href="'.e($subscriber->preferencesUrl()).'"', false);
});

test('the page shows the subscriber their own lists that are not archived, and which they receive', function () {
    $news = MailingList::factory()->create(['name' => 'News']);
    $offers = MailingList::factory()->create(['name' => 'Offers']);
    $archived = MailingList::factory()->archived()->create(['name' => 'Old list']);
    MailingList::factory()->create(['name' => 'Secret list']);
    $subscriber = Subscriber::factory()
        ->hasAttached($news, ConsentSource::Admin->membership())
        ->hasAttached($offers, [...ConsentSource::Admin->membership(), 'unsubscribed_at' => now()])
        ->hasAttached($archived, ConsentSource::Admin->membership())
        ->create(['email' => 'anna@example.com']);

    $response = $this->get($subscriber->preferencesUrl());

    $response->assertOk()
        ->assertSee(__('subscriptions.preferences.form.body', ['email' => 'anna@example.com']))
        ->assertSeeInOrder(['News', 'Offers'])
        ->assertDontSee('Old list')
        ->assertDontSee('Secret list');
    expect($response->getContent())
        ->toMatch('~<input[^>]*value="'.$news->uuid.'"[^>]*checked~s')
        ->not->toMatch('~<input[^>]*value="'.$offers->uuid.'"[^>]*checked~s');
});

test('unticking a list stops its emails only, and the name can be corrected', function () {
    [$news, $offers] = MailingList::factory()->count(2)->create();
    $subscriber = Subscriber::factory()
        ->hasAttached($news, ConsentSource::Admin->membership())
        ->hasAttached($offers, ConsentSource::Admin->membership())
        ->create(['first_name' => 'Ana', 'last_name' => 'Kiss']);

    $response = $this->post($subscriber->preferencesUrl(), ['first_name' => ' Anna ', 'last_name' => '', 'lists' => [$news->uuid]]);

    $response->assertRedirect($subscriber->preferencesUrl())->assertSessionHas('preferences_saved', true);
    expect($subscriber->fresh())
        ->status->toBe(SubscriberStatus::Subscribed)
        ->first_name->toBe('Anna')
        ->last_name->toBeNull()
        ->and(membershipOf($subscriber, $news)->unsubscribed_at)->toBeNull()
        ->and(membershipOf($subscriber, $offers)->unsubscribed_at)->not->toBeNull();
});

test('unticking every list unsubscribes the subscriber and takes them out of the running campaigns', function () {
    $list = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->hasAttached($list, ConsentSource::Admin->membership())->create();
    $onTheirWay = CampaignRecipient::factory()->for($subscriber)->create(['next_send_at' => now()->addDay()]);

    $this->post($subscriber->preferencesUrl(), ['first_name' => $subscriber->first_name])->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(membershipOf($subscriber, $list)->unsubscribed_at)->not->toBeNull()
        ->and($onTheirWay->fresh()->status)->toBe(CampaignRecipientStatus::Cancelled);
});

test('ticking a list again subscribes an unsubscribed subscriber, confirmed, with the preferences page as consent', function () {
    $news = MailingList::factory()->doubleOptIn()->create();
    $offers = MailingList::factory()->create();
    $subscriber = Subscriber::factory()
        ->hasAttached($news, ConsentSource::Form->membership('Footer form'))
        ->hasAttached($offers, ConsentSource::Admin->membership())
        ->create();
    $subscriber->unsubscribe();

    $this->post($subscriber->preferencesUrl(), ['lists' => [$news->uuid]], ['REMOTE_ADDR' => '203.0.113.7'])->assertRedirect();

    $membership = membershipOf($subscriber, $news);
    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($membership)
        ->source->toBe(ConsentSource::Preferences)
        ->ip_address->toBe('203.0.113.7')
        ->unsubscribed_at->toBeNull()
        ->confirmed_at->not->toBeNull()
        ->and($subscriber->activeMailingLists()->pluck('mailing_lists.id')->all())->toBe([$news->id])
        ->and(membershipOf($subscriber, $offers)->unsubscribed_at)->not->toBeNull();
});

test('a list the subscriber is not on cannot be joined from the page', function () {
    $own = MailingList::factory()->create();
    $other = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->hasAttached($own, ConsentSource::Admin->membership())->create();

    $this->post($subscriber->preferencesUrl(), ['lists' => [$own->uuid, $other->uuid]])->assertRedirect();

    expect($subscriber->mailingLists()->pluck('mailing_lists.id')->all())->toBe([$own->id]);
});

test('a bounced address keeps its lists and its status', function () {
    $list = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->bounced()->hasAttached($list, [...ConsentSource::Admin->membership(), 'unsubscribed_at' => now()])->create();

    $this->get($subscriber->preferencesUrl())->assertOk()->assertSee(__('subscriptions.preferences.form.bounced'));
    $this->post($subscriber->preferencesUrl(), ['lists' => [$list->uuid]])->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and(membershipOf($subscriber, $list)->unsubscribed_at)->not->toBeNull();
});

test('the name is validated', function () {
    $subscriber = Subscriber::factory()->create(['first_name' => 'Anna']);

    $this->from($subscriber->preferencesUrl())
        ->post($subscriber->preferencesUrl(), ['first_name' => str_repeat('a', 256)])
        ->assertRedirect($subscriber->preferencesUrl())
        ->assertSessionHasErrors('first_name');

    expect($subscriber->fresh()->first_name)->toBe('Anna');
});

test('the subscriber downloads their data through the signed link only', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $exportUrl = URL::signedRoute('subscriptions.preferences.export', ['subscriber' => $subscriber]);

    $response = $this->get($exportUrl);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json; charset=UTF-8')
        ->assertJsonPath('subscriber.email', 'anna@example.com');
    $this->get(route('subscriptions.preferences.export', $subscriber))->assertForbidden();
});

test('opening the delete link only asks for confirmation, and confirming deletes the subscriber', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $deleteUrl = URL::signedRoute('subscriptions.preferences.delete', ['subscriber' => $subscriber]);

    $this->get($deleteUrl)->assertOk()->assertSee(__('subscriptions.preferences.deletion.button'));
    $this->assertModelExists($subscriber);

    $this->post($deleteUrl)
        ->assertOk()
        ->assertSee(__('subscriptions.preferences.deleted.body', ['email' => 'anna@example.com']));
    $this->assertModelMissing($subscriber);
});

test('a link with a bad signature changes and deletes nothing', function () {
    $list = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->hasAttached($list, ConsentSource::Admin->membership())->create(['first_name' => 'Anna']);
    $tampered = route('subscriptions.preferences', $subscriber).'?signature=nope';

    $this->get($tampered)->assertOk()->assertSee(__('subscriptions.preferences.invalid.heading'))->assertDontSee($subscriber->email);
    $this->post($tampered, ['first_name' => 'Eve'])->assertOk()->assertSee(__('subscriptions.preferences.invalid.heading'));
    $this->post(route('subscriptions.preferences.destroy', $subscriber))->assertOk()->assertSee(__('subscriptions.preferences.invalid.heading'));

    expect($subscriber->fresh())
        ->first_name->toBe('Anna')
        ->status->toBe(SubscriberStatus::Subscribed)
        ->and(membershipOf($subscriber, $list)->unsubscribed_at)->toBeNull();
});
