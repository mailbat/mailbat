<?php

use App\Enums\CampaignRecipientStatus;
use App\Enums\SubscriberStatus;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

test('every campaign email has the unsubscribe link in its footer and in the list headers', function () {
    $recipient = CampaignRecipient::factory()->create();
    $subscriber = $recipient->subscriber;
    $mail = new CampaignMail(CampaignEmail::factory()->for($recipient->campaign)->create(['body' => 'Hello!']), $recipient);
    $unsubscribeUrl = $subscriber->unsubscribeUrl();

    $mail->assertSeeInHtml('Hello!')
        ->assertSeeInHtml(e($unsubscribeUrl), false)
        ->assertSeeInHtml(__('subscriptions.unsubscribe.mail.link'));

    $headers = $mail->headers()->text;

    expect($headers['List-Unsubscribe'])->toBe('<'.$unsubscribeUrl.'>')
        ->and($headers['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click');
});

test('opening the link only asks for confirmation', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    $this->get($subscriber->unsubscribeUrl())
        ->assertOk()
        ->assertSee(__('subscriptions.unsubscribe.pending.body', ['email' => 'anna@example.com']))
        ->assertSee(__('subscriptions.unsubscribe.pending.button'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('confirming unsubscribes the subscriber and takes them out of the running campaigns', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $onTheirWay = CampaignRecipient::factory()->for($subscriber)->create(['next_send_at' => now()->addDay()]);
    $finished = CampaignRecipient::factory()->for($subscriber)->completed()->create();

    $this->post($subscriber->unsubscribeUrl())
        ->assertOk()
        ->assertSee(__('subscriptions.unsubscribe.unsubscribed.heading'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($onTheirWay->fresh())
        ->status->toBe(CampaignRecipientStatus::Cancelled)
        ->next_send_at->toBeNull()
        ->and($finished->fresh()->status)->toBe(CampaignRecipientStatus::Completed);
});

test('mail clients can unsubscribe with one click, without a CSRF token', function () {
    $subscriber = Subscriber::factory()->create();

    // CSRF protection is switched off in tests, so the exclusion is checked on the middleware configuration.
    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('unsubscribe/*');

    $this->post($subscriber->unsubscribeUrl(), ['List-Unsubscribe' => 'One-Click'])->assertOk();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);
});

test('an already unsubscribed subscriber is told so', function () {
    $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Unsubscribed]);

    $this->get($subscriber->unsubscribeUrl())
        ->assertOk()
        ->assertSee(__('subscriptions.unsubscribe.already_unsubscribed.heading'))
        ->assertDontSee(__('subscriptions.unsubscribe.pending.button'));
});

test('a tampered or unsigned link does not unsubscribe anyone', function () {
    $subscriber = Subscriber::factory()->create();
    $other = Subscriber::factory()->create();

    $tamperedUrl = str_replace($subscriber->uuid, $other->uuid, $subscriber->unsubscribeUrl());

    $this->post($tamperedUrl)->assertOk()->assertSee(__('subscriptions.unsubscribe.invalid.heading'));
    $this->post(route('subscriptions.unsubscribe.store', $subscriber))->assertSee(__('subscriptions.unsubscribe.invalid.heading'));

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($other->fresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('the link keeps working long after the email was sent', function () {
    $subscriber = Subscriber::factory()->create();
    $unsubscribeUrl = $subscriber->unsubscribeUrl();

    $this->travel(2)->years();

    $this->post($unsubscribeUrl)->assertSee(__('subscriptions.unsubscribe.unsubscribed.heading'));
});

test('unsubscribing marks every list membership of the subscriber unsubscribed', function () {
    $this->freezeSecond();
    $subscriber = Subscriber::factory()->create();
    $subscriber->mailingLists()->attach(MailingList::factory()->count(2)->create());

    $this->post($subscriber->unsubscribeUrl())->assertOk();

    expect(MailingListSubscription::where('subscriber_id', $subscriber->id)->pluck('unsubscribed_at')->map->toDateTimeString()->all())
        ->toBe([now()->toDateTimeString(), now()->toDateTimeString()]);
});
