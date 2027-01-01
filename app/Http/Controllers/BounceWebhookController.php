<?php

namespace App\Http\Controllers;

use App\Enums\BounceProvider;
use App\Enums\SettingField;
use App\Models\BounceEvent;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Receives the bounce and spam complaint notifications of the mail providers. The address carries the secret token
 * of BounceProvider::webhookToken(); where the provider signs its requests the signature is checked as well: always
 * for Amazon SES (SNS), and for Mailgun and SendGrid once their key is stored in the system settings.
 *
 * Amazon SES reports through an SNS topic: its subscription confirmation is answered here, so the topic only has to be
 * subscribed to the address (with raw message delivery off).
 */
class BounceWebhookController extends Controller
{
    /**
     * The hosts the certificates and subscription links of SNS may come from.
     */
    private const string SNS_HOST_PATTERN = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    public function __invoke(Request $request, BounceProvider $provider, string $token): Response
    {
        abort_unless($provider !== BounceProvider::Mailbox && BounceProvider::isWebhookToken($token), 404);

        $payload = json_decode($request->getContent(), true);

        abort_unless(is_array($payload), 400);

        if ($provider === BounceProvider::Ses) {
            abort_unless($this->isSignedBySns($payload), 403);

            if (($payload['Type'] ?? null) === 'SubscriptionConfirmation') {
                $this->confirmSnsSubscription((string) ($payload['SubscribeURL'] ?? ''));

                return response()->noContent();
            }

            $payload = ($payload['Type'] ?? null) === 'Notification' ? json_decode((string) ($payload['Message'] ?? ''), true) : null;

            if (! is_array($payload)) {
                return response()->noContent();
            }
        }

        abort_unless(match ($provider) {
            BounceProvider::Mailgun => $this->isSignedByMailgun($payload),
            BounceProvider::Sendgrid => $this->isSignedBySendgrid($request),
            default => true,
        }, 403);

        foreach ($provider->notificationsIn($payload) as $notification) {
            BounceEvent::record($provider, $notification);
        }

        return response()->noContent();
    }

    /**
     * Check the signature of an SNS message with the certificate it names, which has to be one of Amazon's.
     *
     * @param  array<mixed>  $message
     */
    private function isSignedBySns(array $message): bool
    {
        $certificateUrl = (string) ($message['SigningCertURL'] ?? '');
        $signature = base64_decode((string) ($message['Signature'] ?? ''), true);

        if (! $this->isSnsUrl($certificateUrl) || ! str_ends_with((string) parse_url($certificateUrl, PHP_URL_PATH), '.pem') || $signature === false) {
            return false;
        }

        $signedKeys = match ($message['Type'] ?? null) {
            'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
            'SubscriptionConfirmation', 'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
            default => null,
        };

        if (is_null($signedKeys)) {
            return false;
        }

        $signedText = '';

        foreach ($signedKeys as $key) {
            if (isset($message[$key])) {
                $signedText .= $key."\n".$message[$key]."\n";
            }
        }

        try {
            $certificate = Cache::remember('sns-certificate:'.sha1($certificateUrl), now()->addDay(), fn (): string => Http::timeout(10)->get($certificateUrl)->throw()->body());
        } catch (Throwable) {
            return false;
        }

        $algorithm = ($message['SignatureVersion'] ?? '1') === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        return @openssl_verify($signedText, $signature, $certificate, $algorithm) === 1;
    }

    /**
     * Visit the subscription link of a new SNS subscription, which starts the delivery of the notifications.
     */
    private function confirmSnsSubscription(string $subscribeUrl): void
    {
        abort_unless($this->isSnsUrl($subscribeUrl), 403);

        Http::timeout(10)->get($subscribeUrl)->throw();
    }

    private function isSnsUrl(string $url): bool
    {
        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && preg_match(self::SNS_HOST_PATTERN, (string) parse_url($url, PHP_URL_HOST)) === 1;
    }

    /**
     * Mailgun signs the timestamp and token of the request with the webhook signing key. Without a stored key the
     * secret address is the only check.
     *
     * @param  array<mixed>  $payload
     */
    private function isSignedByMailgun(array $payload): bool
    {
        $signingKey = Setting::getValue(SettingField::BouncesMailgunSigningKey->value);

        if (! is_string($signingKey) || $signingKey === '') {
            return true;
        }

        $signature = (array) ($payload['signature'] ?? []);
        $expectedSignature = hash_hmac('sha256', ($signature['timestamp'] ?? '').($signature['token'] ?? ''), $signingKey);

        return hash_equals($expectedSignature, (string) ($signature['signature'] ?? ''));
    }

    /**
     * SendGrid's signed event webhook signs the timestamp and the body with its private key (ECDSA); the public
     * verification key is stored in the settings. Without a stored key the secret address is the only check.
     */
    private function isSignedBySendgrid(Request $request): bool
    {
        $verificationKey = Setting::getValue(SettingField::BouncesSendgridVerificationKey->value);

        if (! is_string($verificationKey) || $verificationKey === '') {
            return true;
        }

        $signature = base64_decode((string) $request->header('X-Twilio-Email-Event-Webhook-Signature'), true);
        $timestamp = (string) $request->header('X-Twilio-Email-Event-Webhook-Timestamp');

        if ($signature === false || $signature === '' || $timestamp === '') {
            return false;
        }

        $publicKey = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split((string) preg_replace('/\s+|-----[A-Z ]+-----/', '', $verificationKey), 64, "\n")
            ."-----END PUBLIC KEY-----\n";

        return @openssl_verify($timestamp.$request->getContent(), $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }
}
