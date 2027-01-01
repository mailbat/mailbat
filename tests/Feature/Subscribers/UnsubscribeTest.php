<?php

use App\Enums\CampaignRecipientStatus;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Enums\UnsubscribeReason;
use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Models\Unsubscription;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\URL;

test('every campaign email has the unsubscribe link in its footer and in the list headers', function () {
    $recipient = CampaignRecipient::factory()->create();
    $subscriber = $recipient->subscriber;
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['body' => 'Hello!']);
    $mail = new CampaignMail($email, $recipient);
    $unsubscribeUrl = $subscriber->unsubscribeUrl($email);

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

test('unsubscribing through the link of a campaign email records it for the campaign, and asks why', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();
    $subscriber = $recipient->subscriber;

    $this->post($subscriber->unsubscribeUrl($email))
        ->assertOk()
        ->assertSee(__('subscriptions.unsubscribe.reason.question'))
        ->assertSee(__('subscriptions.unsubscribe.reasons.too_many'));

    expect(Unsubscription::sole())
        ->subscriber_id->toBe($subscriber->id)
        ->campaign_id->toBe($recipient->campaign_id)
        ->campaign_email_id->toBe($email->id)
        ->reason->toBeNull();
});

test('an old link without an email still records the unsubscription, without a campaign', function () {
    $subscriber = Subscriber::factory()->create();

    $this->post($subscriber->unsubscribeUrl())->assertOk();

    expect(Unsubscription::sole())->campaign_id->toBeNull()->campaign_email_id->toBeNull();
});

test('an unsubscribed address that opens the link again records nothing and is not asked', function () {
    $subscriber = Subscriber::factory()->unsubscribed()->create();

    $this->post($subscriber->unsubscribeUrl())
        ->assertOk()
        ->assertDontSee(__('subscriptions.unsubscribe.reason.question'));

    expect(Unsubscription::query()->count())->toBe(0);
});

test('the reason given is kept on the latest unsubscription', function () {
    $subscriber = Subscriber::factory()->create();
    $this->post($subscriber->unsubscribeUrl())->assertOk();
    $reasonUrl = URL::signedRoute('subscriptions.unsubscribe.reason', ['subscriber' => $subscriber]);

    $this->post($reasonUrl, ['reason' => 'too_many'])
        ->assertOk()
        ->assertSee(__('subscriptions.unsubscribe.reason.thanks_heading'));

    expect(Unsubscription::sole()->reason)->toBe(UnsubscribeReason::TooMany);
});

test('a reason is not taken with a bad link, an unknown value, or a day after unsubscribing', function () {
    $subscriber = Subscriber::factory()->create();
    $this->post($subscriber->unsubscribeUrl())->assertOk();
    $reasonUrl = URL::signedRoute('subscriptions.unsubscribe.reason', ['subscriber' => $subscriber]);

    $this->post(route('subscriptions.unsubscribe.reason', $subscriber), ['reason' => 'too_many'])->assertSee(__('subscriptions.unsubscribe.invalid.heading'));
    $this->post($reasonUrl, ['reason' => 'spam'])->assertSessionHasErrors('reason');
    $this->travel(Unsubscription::REASON_WINDOW_HOURS + 1)->hours();
    $this->post($reasonUrl, ['reason' => 'other'])->assertOk();

    expect(Unsubscription::sole()->reason)->toBeNull();
});

test('the campaign statistics count the unsubscriptions by reason', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $campaign = Campaign::factory()->create(['status' => 'active', 'started_at' => now()]);
    Unsubscription::factory()->count(2)->for($campaign)->create(['reason' => UnsubscribeReason::TooMany]);
    Unsubscription::factory()->for($campaign)->create(['reason' => null]);
    Unsubscription::factory()->create(['reason' => UnsubscribeReason::NeverSignedUp]);

    $response = $this->get(route('campaigns.stats', $campaign));

    $response->assertOk()
        ->assertSeeInOrder([
            __('campaigns.stats.unsubscriptions'),
            __('subscriptions.unsubscribe.reasons.too_many'), '2', '67%',
            __('subscriptions.unsubscribe.no_reason'), '1', '33%',
        ])
        ->assertDontSee(__('subscriptions.unsubscribe.reasons.never_signed_up'));
});

test('the data export lists the unsubscriptions with their reason', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    $unsubscription = Unsubscription::factory()->for(Campaign::factory()->create(['name' => 'Spring sale']))->create(['reason' => UnsubscribeReason::NotRelevant]);

    $this->get(route('subscribers.data-export', $unsubscription->subscriber))
        ->assertOk()
        ->assertJsonPath('unsubscriptions.0.campaign', 'Spring sale')
        ->assertJsonPath('unsubscriptions.0.reason', 'not_relevant');
});
