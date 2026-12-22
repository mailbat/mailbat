<?php

namespace App\Jobs;

use App\Enums\WebhookDeliveryStatus;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Calls the webhook of a recorded delivery. A call that fails (a connection error, or an answer that is not 2xx) is tried
 * again after a growing wait, up to MAX_ATTEMPTS times; then it stays failed. The failures are kept in the delivery,
 * not thrown: a receiver that is down is not a fault of the application, and must not alert the admins.
 *
 * Outside a local environment only addresses reachable from the internet are called: a hostname is looked up before
 * each call, and the call goes to the address that was checked (see Webhook::resolveAddress()).
 */
#[Tries(self::MAX_ATTEMPTS)]
#[DeleteWhenMissingModels]
class SendWebhook implements ShouldQueue
{
    use Queueable;

    public const int MAX_ATTEMPTS = 5;

    /**
     * How many seconds to wait after the first, second, … failed attempt.
     *
     * @var list<int>
     */
    public const array BACKOFF = [30, 120, 600, 3600];

    public const int TIMEOUT_SECONDS = 10;

    /**
     * The delivery is recorded in the same transaction as the event it is about, so the job waits for it to be committed.
     */
    public function __construct(public WebhookDelivery $delivery)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $delivery = $this->delivery->loadMissing('webhook');
        $webhook = $delivery->webhook;

        if ($delivery->status !== WebhookDeliveryStatus::Pending) {
            return;
        }

        $delivery->increment('attempts');

        if (! $webhook->is_active && $delivery->event !== 'ping') {
            $this->markFailed($delivery, null, __('webhooks.errors.switched_off'));

            return;
        }

        if (! Webhook::isUrlAllowed($webhook->url)) {
            $this->markFailed($delivery, null, __('webhooks.errors.url_not_allowed'));

            return;
        }

        $options = [];

        // The host is looked up here, and the call goes to the address checked, so a name that points somewhere else by
        // the time of the call (DNS rebinding) cannot lead it into the server's own network.
        if (! app()->isLocal()) {
            $address = Webhook::resolveAddress($webhook->url);

            if ($address === false) {
                $this->markFailed($delivery, null, __('webhooks.errors.url_not_allowed'));

                return;
            }

            if (is_null($address)) {
                $this->failedAttempt($delivery, null, __('webhooks.errors.unresolvable'));

                return;
            }

            $options['curl'] = [CURLOPT_RESOLVE => [$this->pinnedResolveEntry($webhook->url, $address)]];
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withOptions($options)
                ->withoutRedirecting()
                ->withHeaders($delivery->headers())
                ->withBody($delivery->body(), 'application/json')
                ->post($webhook->url);
        } catch (Throwable $exception) {
            $this->failedAttempt($delivery, null, mb_substr($exception->getMessage(), 0, 500));

            return;
        }

        if ($response->successful()) {
            $delivery->update([
                'status' => WebhookDeliveryStatus::Succeeded,
                'response_status' => $response->status(),
                'error' => null,
                'delivered_at' => now(),
            ]);

            return;
        }

        $this->failedAttempt($delivery, $response->status(), __('webhooks.errors.bad_status', ['status' => $response->status()]));
    }

    /**
     * Record a failed attempt, and try again later unless it was the last one.
     */
    private function failedAttempt(WebhookDelivery $delivery, ?int $responseStatus, string $error): void
    {
        $delivery->refresh();

        if ($delivery->attempts >= self::MAX_ATTEMPTS) {
            $this->markFailed($delivery, $responseStatus, $error);

            return;
        }

        $delivery->update(['response_status' => $responseStatus, 'error' => $error]);

        $this->release(self::BACKOFF[min($delivery->attempts, count(self::BACKOFF)) - 1]);
    }

    /**
     * The entry that makes curl connect to the checked address for the host of the URL ("host:port:address").
     */
    private function pinnedResolveEntry(string $url, string $address): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = parse_url($url, PHP_URL_PORT) ?? (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);

        return $host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);
    }

    private function markFailed(WebhookDelivery $delivery, ?int $responseStatus, string $error): void
    {
        $delivery->update([
            'status' => WebhookDeliveryStatus::Failed,
            'response_status' => $responseStatus,
            'error' => $error,
        ]);
    }
}
