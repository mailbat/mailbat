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

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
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

    private function markFailed(WebhookDelivery $delivery, ?int $responseStatus, string $error): void
    {
        $delivery->update([
            'status' => WebhookDeliveryStatus::Failed,
            'response_status' => $responseStatus,
            'error' => $error,
        ]);
    }
}
