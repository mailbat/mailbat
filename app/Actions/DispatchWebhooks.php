<?php

namespace App\Actions;

use App\Enums\WebhookEvent;
use App\Jobs\SendWebhook;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Support\Str;

/**
 * Queues a call to every active webhook that subscribed to the event. The call is recorded first (see
 * WebhookDelivery), so the webhook's page shows what was sent and how it went.
 *
 * The data can be given as a closure, which is called only when a webhook listens: an import of many subscribers
 * does not build the data of every one for nothing.
 */
class DispatchWebhooks
{
    /**
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $data  what the event is about, e.g. ['subscriber' => [...]]
     * @return int the number of calls queued
     */
    public function __invoke(WebhookEvent $event, array|Closure $data): int
    {
        $webhooks = Webhook::query()->listeningTo($event)->get();

        if ($webhooks->isEmpty()) {
            return 0;
        }

        $data = $data instanceof Closure ? $data() : $data;

        foreach ($webhooks as $webhook) {
            $this->queueFor($webhook, $event, $data);
        }

        return $webhooks->count();
    }

    /**
     * Queue a call to one webhook, whether or not it is subscribed to the event (a test call, for instance).
     *
     * @param  array<string, mixed>  $data
     */
    public function queueFor(Webhook $webhook, WebhookEvent $event, array $data): WebhookDelivery
    {
        $uuid = (string) Str::uuid7();

        $delivery = new WebhookDelivery([
            'webhook_id' => $webhook->id,
            'event' => $event->value,
            'payload' => [
                'id' => $uuid,
                'event' => $event->value,
                'created_at' => now()->toIso8601String(),
                'data' => $data,
            ],
        ]);
        $delivery->uuid = $uuid;
        $delivery->save();

        SendWebhook::dispatch($delivery);

        return $delivery;
    }
}
