<?php

use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\DelayUnit;
use App\Enums\MachineTrafficReason;
use App\Enums\WebhookEvent;
use App\Jobs\SendCampaignEmail;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

/**
 * The data of the calls of the event, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function emailWebhookCalls(WebhookEvent $event): array
{
    return WebhookDelivery::query()->where('event', $event->value)->orderBy('id')->get()->map(fn (WebhookDelivery $delivery): array => $delivery->payload['data'])->all();
}

test('the webhooks hear of a sent campaign email, with its campaign and subscriber', function () {
    Mail::fake();
    Webhook::factory()->forEvents(WebhookEvent::EmailSent)->create();
    $list = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $list->subscribers()->attach($subscriber);
    $campaign = Campaign::factory()->create(['name' => 'Welcome series']);
    $campaign->mailingLists()->attach($list);
    CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create(['subject' => 'Hello', 'position' => 1]);
    $campaign->start();

    (new SendCampaignEmail($campaign->recipients()->sole()))->handle();

    expect(emailWebhookCalls(WebhookEvent::EmailSent))->toHaveCount(1)
        ->and(emailWebhookCalls(WebhookEvent::EmailSent)[0]['email'])->toMatchArray([
            'campaign' => ['id' => $campaign->uuid, 'name' => 'Welcome series', 'type' => $campaign->type->value],
            'position' => 1,
            'subject' => 'Hello',
            'status' => 'sent',
            'subscriber' => ['id' => $subscriber->uuid, 'email' => 'anna@example.com'],
        ]);
});

test('a campaign email that could not be sent is announced with the error', function () {
    Webhook::factory()->forEvents(WebhookEvent::EmailFailed)->create();
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->create(['campaign_id' => $recipient->campaign_id]);
    $recipient->update(['next_campaign_email_id' => $email->id]);

    (new SendCampaignEmail($recipient))->failed(new RuntimeException('Connection refused'));

    expect(emailWebhookCalls(WebhookEvent::EmailFailed)[0]['email'])->toMatchArray(['status' => 'failed', 'error' => 'Connection refused']);
});

test('only the first opening is announced, and not one of a machine', function () {
    Webhook::factory()->forEvents(WebhookEvent::EmailOpened)->create();
    $delivery = CampaignDelivery::factory()->create();

    $delivery->recordOpen(MachineTrafficReason::ApplePrivacy);
    $delivery->recordOpen();
    $delivery->recordOpen();

    expect(emailWebhookCalls(WebhookEvent::EmailOpened))->toHaveCount(1)
        ->and(emailWebhookCalls(WebhookEvent::EmailOpened)[0]['email']['opened_at'])->not->toBeNull();
});

test('every click of a person is announced with its link, and the first one opens the email', function () {
    $this->freezeSecond();
    Webhook::factory()->forEvents(WebhookEvent::EmailClicked, WebhookEvent::EmailOpened)->create();
    $delivery = CampaignDelivery::factory()->create();

    $delivery->recordClick('https://example.com/scanned', MachineTrafficReason::UserAgent);
    // Later than a scanner's burst of clicks.
    $this->travel(1)->minute();
    $delivery->recordClick('https://example.com/shop');
    $this->travel(1)->minute();
    $delivery->recordClick('https://example.com/blog');

    expect(array_column(array_column(emailWebhookCalls(WebhookEvent::EmailClicked), 'email'), 'url'))->toBe(['https://example.com/shop', 'https://example.com/blog'])
        ->and(emailWebhookCalls(WebhookEvent::EmailOpened))->toHaveCount(1);
});

test('a bounce and a complaint are announced with the email they are put down to', function (BounceType $type, WebhookEvent $event, array $expected) {
    Webhook::factory()->forEvents(WebhookEvent::EmailBounced, WebhookEvent::EmailComplained)->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $delivery = CampaignDelivery::factory()->create(['campaign_recipient_id' => CampaignRecipient::factory()->for($subscriber)->create()->id]);

    BounceEvent::record(BounceProvider::Postmark, ['email' => 'anna@example.com', 'type' => $type, 'reason' => 'Mailbox does not exist', 'event_id' => 'abc', 'occurred_at' => now()]);

    expect(emailWebhookCalls($event))->toHaveCount(1)
        ->and(emailWebhookCalls($event)[0]['email'])->toMatchArray([...$expected, 'subject' => $delivery->subject, 'reason' => 'Mailbox does not exist']);
})->with([
    'a hard bounce' => [BounceType::Hard, WebhookEvent::EmailBounced, ['bounce_type' => 'hard']],
    'a soft bounce' => [BounceType::Soft, WebhookEvent::EmailBounced, ['bounce_type' => 'soft']],
    'a complaint' => [BounceType::Complaint, WebhookEvent::EmailComplained, []],
]);

test('a bounce of no campaign email is not announced as one', function () {
    Webhook::factory()->forEvents(WebhookEvent::EmailBounced)->create();

    BounceEvent::record(BounceProvider::Postmark, ['email' => 'nobody@example.com', 'type' => BounceType::Hard, 'reason' => null, 'event_id' => 'abc', 'occurred_at' => now()]);

    expect(emailWebhookCalls(WebhookEvent::EmailBounced))->toBe([]);
});

test('nothing is built or recorded while no webhook listens', function () {
    Webhook::factory()->forEvents(WebhookEvent::SubscriberCreated)->create();
    $delivery = CampaignDelivery::factory()->create(['status' => CampaignDeliveryStatus::Sent]);
    $before = WebhookDelivery::query()->count();

    $delivery->recordOpen();
    $delivery->recordClick('https://example.com/shop');

    expect(WebhookDelivery::query()->count())->toBe($before);
});
