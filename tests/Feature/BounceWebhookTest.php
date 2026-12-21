<?php

use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\CampaignRecipientStatus;
use App\Enums\SettingField;
use App\Enums\SubscriberStatus;
use App\Models\BounceEvent;
use App\Models\CampaignRecipient;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const SNS_CERTIFICATE_URL = 'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-0000000000000000.pem';

/**
 * A key and a self-signed certificate standing in for the one SNS signs its messages with.
 *
 * @return array{0: OpenSSLAsymmetricKey, 1: string}
 */
function snsSigningKey(): array
{
    static $signingKey = null;

    if (is_null($signingKey)) {
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $privateKey), null, $privateKey, 1);
        openssl_x509_export($certificate, $certificatePem);

        $signingKey = [$privateKey, $certificatePem];
    }

    return $signingKey;
}

/**
 * An SNS message signed the way SNS signs them.
 *
 * @param  array<string, string>  $fields
 * @return array<string, string>
 */
function signedSnsMessage(array $fields): array
{
    $message = $fields + [
        'MessageId' => (string) Str::uuid(),
        'TopicArn' => 'arn:aws:sns:eu-central-1:123456789012:mailbat-bounces',
        'Timestamp' => now()->toIso8601ZuluString(),
        'SignatureVersion' => '1',
        'SigningCertURL' => SNS_CERTIFICATE_URL,
    ];

    $signedKeys = $message['Type'] === 'Notification'
        ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
        : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

    $signedText = '';

    foreach ($signedKeys as $key) {
        if (isset($message[$key])) {
            $signedText .= $key."\n".$message[$key]."\n";
        }
    }

    openssl_sign($signedText, $signature, snsSigningKey()[0], OPENSSL_ALGO_SHA1);

    return $message + ['Signature' => base64_encode($signature)];
}

/**
 * Amazon SES bounce or complaint notification inside a signed SNS message.
 *
 * @param  array<string, mixed>  $sesMessage
 * @return array<string, string>
 */
function sesNotification(array $sesMessage): array
{
    return signedSnsMessage(['Type' => 'Notification', 'Message' => json_encode($sesMessage)]);
}

/**
 * Post a body as it is, the way the providers do (SNS sends JSON as text/plain).
 *
 * @param  array<mixed>|string  $body
 * @param  array<string, string>  $headers
 */
function postToBounceWebhook(BounceProvider $provider, array|string $body, array $headers = []): TestResponse
{
    $content = is_string($body) ? $body : json_encode($body);
    $server = ['CONTENT_TYPE' => 'text/plain'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', $provider->webhookUrl(), [], [], [], $server, $content);
}

function postmarkBounce(string $email, string $type = 'HardBounce', int $id = 4323372036854775807): array
{
    return ['RecordType' => 'Bounce', 'ID' => $id, 'Type' => $type, 'Email' => $email, 'BouncedAt' => '2026-12-21T09:30:00Z', 'Description' => 'The server was unable to deliver your message.'];
}

test('the webhook needs the secret token of the addresses', function () {
    $subscriber = Subscriber::factory()->create();
    $body = postmarkBounce($subscriber->email);

    // No address was shown yet, so there is no token to accept.
    $this->postJson(route('bounces.webhook', ['provider' => 'postmark', 'token' => 'guess']), $body)->assertNotFound();

    BounceProvider::webhookToken();

    $this->postJson(route('bounces.webhook', ['provider' => 'postmark', 'token' => 'guess']), $body)->assertNotFound();
    $this->postJson(route('bounces.webhook', ['provider' => 'unknown', 'token' => BounceProvider::webhookToken()]), $body)->assertNotFound();

    expect(BounceEvent::query()->count())->toBe(0)
        ->and($subscriber->refresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('a body that is not JSON is rejected', function () {
    postToBounceWebhook(BounceProvider::Postmark, 'Email=anna@example.com')->assertBadRequest();
});

test('the webhook is excluded from CSRF protection, as the providers post without a token', function () {
    // CSRF protection is switched off in tests, so the exclusion is checked on the middleware configuration.
    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('webhooks/*');
});

test('a hard bounce marks the subscriber bounced and takes them out of their running campaigns', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $runningRecipient = CampaignRecipient::factory()->create(['subscriber_id' => $subscriber->id]);
    $finishedRecipient = CampaignRecipient::factory()->completed()->create(['subscriber_id' => $subscriber->id]);

    postToBounceWebhook(BounceProvider::Postmark, postmarkBounce('Anna@Example.com'))->assertNoContent();

    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and($runningRecipient->refresh()->status)->toBe(CampaignRecipientStatus::Cancelled)
        ->and($finishedRecipient->refresh()->status)->toBe(CampaignRecipientStatus::Completed);

    $bounceEvent = BounceEvent::query()->sole();
    expect($bounceEvent->subscriber_id)->toBe($subscriber->id)
        ->and($bounceEvent->provider)->toBe(BounceProvider::Postmark)
        ->and($bounceEvent->type)->toBe(BounceType::Hard)
        ->and($bounceEvent->email)->toBe('anna@example.com')
        ->and($bounceEvent->provider_event_id)->toBe('4323372036854775807')
        ->and($bounceEvent->reason)->toBe('The server was unable to deliver your message.')
        ->and($bounceEvent->occurred_at->toIso8601ZuluString())->toBe('2026-12-21T09:30:00Z');
});

test('a spam complaint unsubscribes the subscriber', function () {
    $subscriber = Subscriber::factory()->create();

    postToBounceWebhook(BounceProvider::Postmark, ['RecordType' => 'SpamComplaint', 'ID' => 1, 'Type' => 'SpamComplaint', 'Email' => $subscriber->email, 'BouncedAt' => '2026-12-21T09:30:00Z'])
        ->assertNoContent();

    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(BounceEvent::query()->sole()->type)->toBe(BounceType::Complaint);
});

test('a notification the provider sends again is recorded once', function () {
    $subscriber = Subscriber::factory()->create();

    postToBounceWebhook(BounceProvider::Postmark, postmarkBounce($subscriber->email, 'SoftBounce'))->assertNoContent();
    postToBounceWebhook(BounceProvider::Postmark, postmarkBounce($subscriber->email, 'SoftBounce'))->assertNoContent();

    expect(BounceEvent::query()->count())->toBe(1)
        ->and($subscriber->refresh()->soft_bounce_count)->toBe(1);
});

test('a bounce of an unknown address is kept without a subscriber', function () {
    postToBounceWebhook(BounceProvider::Postmark, postmarkBounce('nobody@example.com'))->assertNoContent();

    expect(BounceEvent::query()->sole())
        ->subscriber_id->toBeNull()
        ->email->toBe('nobody@example.com');
});

test('postmark records that are not about the address are ignored', function (array $body) {
    $subscriber = Subscriber::factory()->create();

    postToBounceWebhook(BounceProvider::Postmark, $body + ['ID' => 1, 'Email' => $subscriber->email])->assertNoContent();

    expect(BounceEvent::query()->count())->toBe(0)
        ->and($subscriber->refresh()->status)->toBe(SubscriberStatus::Subscribed);
})->with([
    'auto reply' => [['RecordType' => 'Bounce', 'Type' => 'AutoResponder']],
    'delivery' => [['RecordType' => 'Delivery']],
]);

test('mailgun failures and complaints are told apart by their severity', function (array $eventData, BounceType $type) {
    $subscriber = Subscriber::factory()->create();

    postToBounceWebhook(BounceProvider::Mailgun, ['event-data' => $eventData + ['id' => 'mailgun-event', 'recipient' => $subscriber->email, 'timestamp' => 1798277400.5]])
        ->assertNoContent();

    expect(BounceEvent::query()->sole())
        ->type->toBe($type)
        ->occurred_at->timestamp->toBe(1798277400);
})->with([
    'permanent' => [['event' => 'failed', 'severity' => 'permanent', 'delivery-status' => ['description' => 'No such user']], BounceType::Hard],
    'temporary' => [['event' => 'failed', 'severity' => 'temporary', 'delivery-status' => ['message' => 'Mailbox full']], BounceType::Soft],
    'complaint' => [['event' => 'complained'], BounceType::Complaint],
]);

test('with a stored signing key only signed mailgun notifications are accepted', function () {
    $subscriber = Subscriber::factory()->create();
    Setting::setValue(SettingField::BouncesMailgunSigningKey->value, 'mailgun-signing-key', encrypted: true);
    $eventData = ['event' => 'failed', 'severity' => 'permanent', 'id' => 'mailgun-event', 'recipient' => $subscriber->email];
    $signature = ['timestamp' => '1798277400', 'token' => 'random-token'];

    postToBounceWebhook(BounceProvider::Mailgun, ['signature' => $signature + ['signature' => 'forged'], 'event-data' => $eventData])
        ->assertForbidden();
    expect(BounceEvent::query()->count())->toBe(0);

    $validSignature = hash_hmac('sha256', '1798277400random-token', 'mailgun-signing-key');
    postToBounceWebhook(BounceProvider::Mailgun, ['signature' => $signature + ['signature' => $validSignature], 'event-data' => $eventData])
        ->assertNoContent();
    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Bounced);
});

test('a sendgrid batch records its bounces and complaints and skips the other events', function () {
    $bounced = Subscriber::factory()->create();
    $blocked = Subscriber::factory()->create();
    $dropped = Subscriber::factory()->create();
    $complained = Subscriber::factory()->create();
    $deferred = Subscriber::factory()->create();

    postToBounceWebhook(BounceProvider::Sendgrid, [
        ['event' => 'bounce', 'type' => 'bounce', 'email' => $bounced->email, 'reason' => '550 5.1.1 unknown user', 'sg_event_id' => 'e1', 'timestamp' => 1798277400],
        ['event' => 'bounce', 'type' => 'blocked', 'email' => $blocked->email, 'sg_event_id' => 'e2', 'timestamp' => 1798277400],
        ['event' => 'dropped', 'reason' => 'Bounced Address', 'email' => $dropped->email, 'sg_event_id' => 'e3', 'timestamp' => 1798277400],
        ['event' => 'spamreport', 'email' => $complained->email, 'sg_event_id' => 'e4', 'timestamp' => 1798277400],
        ['event' => 'deferred', 'email' => $deferred->email, 'sg_event_id' => 'e5', 'timestamp' => 1798277400],
        ['event' => 'delivered', 'email' => $deferred->email, 'sg_event_id' => 'e6', 'timestamp' => 1798277400],
        ['event' => 'dropped', 'reason' => 'Unsubscribed Address', 'email' => $deferred->email, 'sg_event_id' => 'e7', 'timestamp' => 1798277400],
    ])->assertNoContent();

    expect(BounceEvent::query()->orderBy('id')->pluck('type', 'provider_event_id')->all())->toBe([
        'e1' => BounceType::Hard,
        'e2' => BounceType::Soft,
        'e3' => BounceType::Hard,
        'e4' => BounceType::Complaint,
    ]);
    expect($bounced->refresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and($blocked->refresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($dropped->refresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and($complained->refresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($deferred->refresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('with a stored verification key only signed sendgrid notifications are accepted', function () {
    $subscriber = Subscriber::factory()->create();
    $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $publicKey = openssl_pkey_get_details($privateKey)['key'];
    // SendGrid shows the key without the PEM lines.
    Setting::setValue(SettingField::BouncesSendgridVerificationKey->value, preg_replace('/-----[A-Z ]+-----|\s+/', '', $publicKey), encrypted: true);
    $body = json_encode([['event' => 'bounce', 'type' => 'bounce', 'email' => $subscriber->email, 'sg_event_id' => 'e1']]);
    openssl_sign('1798277400'.$body, $signature, $privateKey, OPENSSL_ALGO_SHA256);

    postToBounceWebhook(BounceProvider::Sendgrid, $body)->assertForbidden();
    postToBounceWebhook(BounceProvider::Sendgrid, $body, [
        'X-Twilio-Email-Event-Webhook-Signature' => base64_encode($signature),
        'X-Twilio-Email-Event-Webhook-Timestamp' => '1798277401',
    ])->assertForbidden();
    expect(BounceEvent::query()->count())->toBe(0);

    postToBounceWebhook(BounceProvider::Sendgrid, $body, [
        'X-Twilio-Email-Event-Webhook-Signature' => base64_encode($signature),
        'X-Twilio-Email-Event-Webhook-Timestamp' => '1798277400',
    ])->assertNoContent();
    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Bounced);
});

describe('amazon ses', function () {
    beforeEach(function () {
        Http::preventStrayRequests();
        Http::fake([
            SNS_CERTIFICATE_URL => Http::response(snsSigningKey()[1]),
            'https://sns.eu-central-1.amazonaws.com/?Action=ConfirmSubscription*' => Http::response('<ConfirmSubscriptionResponse/>'),
        ]);
    });

    test('bounces and complaints are read from the signed SNS notification', function (array $sesMessage, BounceType $type, SubscriberStatus $status) {
        $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

        postToBounceWebhook(BounceProvider::Ses, sesNotification($sesMessage))->assertNoContent();

        expect(BounceEvent::query()->sole())
            ->type->toBe($type)
            ->provider_event_id->toBe('feedback-1:anna@example.com');
        expect($subscriber->refresh()->status)->toBe($status);
    })->with([
        'permanent bounce' => [
            ['notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Permanent', 'feedbackId' => 'feedback-1', 'timestamp' => '2026-12-21T09:30:00.000Z', 'bouncedRecipients' => [['emailAddress' => 'anna@example.com', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']]]],
            BounceType::Hard,
            SubscriberStatus::Bounced,
        ],
        'transient bounce' => [
            ['notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull', 'feedbackId' => 'feedback-1', 'bouncedRecipients' => [['emailAddress' => 'anna@example.com']]]],
            BounceType::Soft,
            SubscriberStatus::Subscribed,
        ],
        'complaint (event publishing)' => [
            ['eventType' => 'Complaint', 'complaint' => ['feedbackId' => 'feedback-1', 'complaintFeedbackType' => 'abuse', 'complainedRecipients' => [['emailAddress' => 'anna@example.com']]]],
            BounceType::Complaint,
            SubscriberStatus::Unsubscribed,
        ],
    ]);

    test('every recipient of a bounce notification is recorded', function () {
        $anna = Subscriber::factory()->create(['email' => 'anna@example.com']);
        $bela = Subscriber::factory()->create(['email' => 'bela@example.com']);

        postToBounceWebhook(BounceProvider::Ses, sesNotification(['notificationType' => 'Bounce', 'bounce' => [
            'bounceType' => 'Permanent',
            'feedbackId' => 'feedback-1',
            'bouncedRecipients' => [['emailAddress' => 'anna@example.com'], ['emailAddress' => 'bela@example.com']],
        ]]))->assertNoContent();

        expect(BounceEvent::query()->count())->toBe(2)
            ->and($anna->refresh()->status)->toBe(SubscriberStatus::Bounced)
            ->and($bela->refresh()->status)->toBe(SubscriberStatus::Bounced);
    });

    test('the subscription of the SNS topic is confirmed', function () {
        $subscribeUrl = 'https://sns.eu-central-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=arn&Token=secret';

        postToBounceWebhook(BounceProvider::Ses, signedSnsMessage([
            'Type' => 'SubscriptionConfirmation',
            'Message' => 'You have chosen to subscribe to the topic.',
            'Token' => 'secret',
            'SubscribeURL' => $subscribeUrl,
        ]))->assertNoContent();

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === $subscribeUrl);
    });

    test('a message with a wrong signature is rejected', function () {
        $subscriber = Subscriber::factory()->create();
        $message = sesNotification(['notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => $subscriber->email]]]]);
        $message['Message'] = str_replace('Permanent', 'Transient', $message['Message']);

        postToBounceWebhook(BounceProvider::Ses, $message)->assertForbidden();

        expect(BounceEvent::query()->count())->toBe(0);
    });

    test('certificates and subscription links outside of SNS are never fetched', function (string $field, string $url) {
        $message = signedSnsMessage([
            'Type' => 'SubscriptionConfirmation',
            'Message' => 'You have chosen to subscribe to the topic.',
            'Token' => 'secret',
            'SubscribeURL' => 'https://sns.eu-central-1.amazonaws.com/?Action=ConfirmSubscription&Token=secret',
            $field => $url,
        ]);

        postToBounceWebhook(BounceProvider::Ses, $message)->assertForbidden();

        Http::assertNotSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), $url));
    })->with([
        'certificate on another host' => ['SigningCertURL', 'https://attacker.example/sns.pem'],
        'certificate over http' => ['SigningCertURL', 'http://sns.eu-central-1.amazonaws.com/cert.pem'],
        'subscription link on another host' => ['SubscribeURL', 'https://internal.example/admin'],
    ]);
});
