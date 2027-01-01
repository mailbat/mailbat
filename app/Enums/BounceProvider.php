<?php

namespace App\Enums;

use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Throwable;

/**
 * A mail provider that reports bounces and spam complaints to its webhook address (see BounceWebhookController).
 * notificationsIn() turns the provider's own format into a list of notifications; the events that are neither a bounce
 * nor a complaint (deliveries, opens, delays and the like) are left out.
 *
 * Every address carries the same secret token, so only the providers it was given to can report.
 *
 * Mailbox is no provider of its own: the bounce messages mail servers send back to the Return-Path address, read from
 * a POP3 or IMAP mailbox (see CheckBounceMailbox). It has no webhook address.
 *
 * @phpstan-type BounceNotification array{email: string, type: BounceType, reason: string|null, event_id: string|null, occurred_at: CarbonInterface}
 */
enum BounceProvider: string
{
    case Ses = 'ses';
    case Postmark = 'postmark';
    case Mailgun = 'mailgun';
    case Sendgrid = 'sendgrid';
    case Mailbox = 'mailbox';

    /**
     * The setting the secret token of the webhook addresses is stored under.
     */
    public const string TOKEN_SETTING = 'bounces.webhook_token';

    public function label(): string
    {
        return match ($this) {
            self::Ses => 'Amazon SES',
            self::Postmark => 'Postmark',
            self::Mailgun => 'Mailgun',
            self::Sendgrid => 'SendGrid',
            self::Mailbox => __('bounces.mailbox.provider'),
        };
    }

    /**
     * The providers that report to a webhook address.
     *
     * @return list<self>
     */
    public static function webhookProviders(): array
    {
        return array_filter(self::cases(), fn (self $provider): bool => $provider !== self::Mailbox);
    }

    /**
     * The address the provider has to send its notifications to.
     */
    public function webhookUrl(): string
    {
        return route('bounces.webhook', ['provider' => $this, 'token' => self::webhookToken()]);
    }

    /**
     * The secret token of the webhook addresses, made on first use.
     */
    public static function webhookToken(): string
    {
        $token = Setting::getValue(self::TOKEN_SETTING);

        return is_string($token) && $token !== '' ? $token : self::regenerateWebhookToken();
    }

    /**
     * Replace the token: the old addresses stop working, so they have to be updated at the providers.
     */
    public static function regenerateWebhookToken(): string
    {
        $token = Str::random(40);

        Setting::setValue(self::TOKEN_SETTING, $token, encrypted: true);

        return $token;
    }

    /**
     * Whether the token is the one of the webhook addresses. Before any address was shown no token is accepted.
     */
    public static function isWebhookToken(string $token): bool
    {
        $storedToken = Setting::getValue(self::TOKEN_SETTING);

        return is_string($storedToken) && $storedToken !== '' && hash_equals($storedToken, $token);
    }

    /**
     * The bounces and complaints of a notification: for Amazon SES the message inside the SNS envelope, for the others
     * the request body.
     *
     * @param  array<mixed>  $payload
     * @return list<BounceNotification>
     */
    public function notificationsIn(array $payload): array
    {
        $notifications = match ($this) {
            self::Ses => self::sesNotifications($payload),
            self::Postmark => self::postmarkNotifications($payload),
            self::Mailgun => self::mailgunNotifications($payload),
            self::Sendgrid => self::sendgridNotifications($payload),
            self::Mailbox => [],
        };

        return array_values(array_filter(
            $notifications,
            fn (array $notification): bool => filter_var($notification['email'], FILTER_VALIDATE_EMAIL) !== false,
        ));
    }

    /**
     * Amazon SES: a bounce or complaint notification (or event) lists the recipients it is about.
     *
     * @param  array<mixed>  $payload
     * @return list<BounceNotification>
     */
    private static function sesNotifications(array $payload): array
    {
        $kind = $payload['notificationType'] ?? $payload['eventType'] ?? null;

        if ($kind === 'Bounce') {
            $bounce = (array) ($payload['bounce'] ?? []);
            $type = ($bounce['bounceType'] ?? null) === 'Permanent' ? BounceType::Hard : BounceType::Soft;
            $recipients = (array) ($bounce['bouncedRecipients'] ?? []);
        } elseif ($kind === 'Complaint') {
            $bounce = (array) ($payload['complaint'] ?? []);
            $type = BounceType::Complaint;
            $recipients = (array) ($bounce['complainedRecipients'] ?? []);
        } else {
            return [];
        }

        $notifications = [];

        foreach ($recipients as $recipient) {
            $recipient = (array) $recipient;
            $email = (string) ($recipient['emailAddress'] ?? '');

            $notifications[] = self::notification(
                $email,
                $type,
                $recipient['diagnosticCode'] ?? $bounce['bounceSubType'] ?? $bounce['complaintFeedbackType'] ?? null,
                isset($bounce['feedbackId']) ? $bounce['feedbackId'].':'.mb_strtolower($email) : null,
                self::dateOf($bounce['timestamp'] ?? null),
            );
        }

        return $notifications;
    }

    /**
     * Postmark: one bounce or spam complaint a request. Bounces that are not about the address (auto replies,
     * subscription requests, challenge mails and the like) are left out.
     *
     * @param  array<mixed>  $payload
     * @return list<BounceNotification>
     */
    private static function postmarkNotifications(array $payload): array
    {
        $type = match ($payload['RecordType'] ?? null) {
            'SpamComplaint' => BounceType::Complaint,
            'Bounce' => match ($payload['Type'] ?? null) {
                'HardBounce', 'BadEmailAddress', 'ManuallyDeactivated' => BounceType::Hard,
                'SoftBounce', 'Transient', 'DnsError', 'Blocked', 'Undeliverable', 'SMTPApiError' => BounceType::Soft,
                'SpamComplaint', 'SpamNotification' => BounceType::Complaint,
                default => null,
            },
            default => null,
        };

        if (is_null($type)) {
            return [];
        }

        return [self::notification(
            (string) ($payload['Email'] ?? ''),
            $type,
            $payload['Description'] ?? $payload['Details'] ?? null,
            isset($payload['ID']) ? (string) $payload['ID'] : null,
            self::dateOf($payload['BouncedAt'] ?? null),
        )];
    }

    /**
     * Mailgun: a "failed" event (permanent or temporary) or a "complained" one.
     *
     * @param  array<mixed>  $payload
     * @return list<BounceNotification>
     */
    private static function mailgunNotifications(array $payload): array
    {
        $event = (array) ($payload['event-data'] ?? []);

        $type = match ($event['event'] ?? null) {
            'complained' => BounceType::Complaint,
            'failed' => ($event['severity'] ?? null) === 'permanent' ? BounceType::Hard : BounceType::Soft,
            default => null,
        };

        if (is_null($type)) {
            return [];
        }

        $deliveryStatus = (array) ($event['delivery-status'] ?? []);

        return [self::notification(
            (string) ($event['recipient'] ?? ''),
            $type,
            $deliveryStatus['description'] ?? $deliveryStatus['message'] ?? $event['reason'] ?? null,
            isset($event['id']) ? (string) $event['id'] : null,
            self::dateOf($event['timestamp'] ?? null),
        )];
    }

    /**
     * SendGrid: a batch of events. A "bounce" is hard unless the server only blocked the email; a "dropped" email
     * counts when SendGrid dropped it for an earlier bounce or spam report. Delays ("deferred") are retried by
     * SendGrid itself, so they do not count.
     *
     * @param  array<mixed>  $payload
     * @return list<BounceNotification>
     */
    private static function sendgridNotifications(array $payload): array
    {
        $notifications = [];

        foreach (array_is_list($payload) ? $payload : [$payload] as $event) {
            $event = (array) $event;
            $reason = isset($event['reason']) ? (string) $event['reason'] : null;

            $type = match ($event['event'] ?? null) {
                'spamreport' => BounceType::Complaint,
                'bounce' => ($event['type'] ?? null) === 'blocked' ? BounceType::Soft : BounceType::Hard,
                'dropped' => match (true) {
                    str_contains((string) $reason, 'Bounced Address'), str_contains((string) $reason, 'Invalid') => BounceType::Hard,
                    str_contains((string) $reason, 'Spam Reporting Address') => BounceType::Complaint,
                    default => null,
                },
                default => null,
            };

            if (is_null($type)) {
                continue;
            }

            $notifications[] = self::notification(
                (string) ($event['email'] ?? ''),
                $type,
                $reason,
                isset($event['sg_event_id']) ? (string) $event['sg_event_id'] : null,
                self::dateOf($event['timestamp'] ?? null),
            );
        }

        return $notifications;
    }

    /**
     * @return BounceNotification
     */
    public static function notification(string $email, BounceType $type, mixed $reason, ?string $eventId, CarbonInterface $occurredAt): array
    {
        $reason = is_scalar($reason) ? trim((string) $reason) : '';

        return [
            'email' => mb_strtolower(trim($email)),
            'type' => $type,
            'reason' => $reason === '' ? null : Str::limit($reason, 1000),
            'event_id' => is_null($eventId) ? null : Str::limit($eventId, 255, ''),
            // Eloquent stores the time as it is, so it is moved into the application's timezone first.
            'occurred_at' => $occurredAt->setTimezone((string) config('app.timezone')),
        ];
    }

    /**
     * A time given as a date string or a Unix timestamp; now when it is missing or cannot be read.
     */
    public static function dateOf(mixed $value): CarbonInterface
    {
        try {
            return match (true) {
                is_int($value), is_float($value) => Date::createFromTimestamp($value),
                is_string($value) && is_numeric($value) => Date::createFromTimestamp((float) $value),
                is_string($value) && $value !== '' => Date::parse($value),
                default => now(),
            };
        } catch (Throwable) {
            return now();
        }
    }
}
