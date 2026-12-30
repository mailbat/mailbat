<?php

namespace App\Models;

use App\Enums\SettingField;
use App\Enums\WebhookDeliveryStatus;
use Database\Factories\WebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One call of a webhook about one event, with how it went.
 *
 * @property int $id
 * @property string $uuid also the "id" of the event in the payload, so a receiver can ignore a call it got twice
 * @property int $webhook_id
 * @property string $event
 * @property array<string, mixed> $payload the JSON body that is sent
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property int|null $response_status the HTTP status of the last answer
 * @property string|null $error why the last attempt failed
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Webhook $webhook
 */
#[Fillable(['webhook_id', 'event', 'payload', 'status', 'attempts', 'response_status', 'error', 'delivered_at'])]
class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory, HasUuids, MassPrunable;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Webhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }

    /**
     * The JSON that is sent: the id of the event, its name, when it happened and its data.
     */
    public function body(): string
    {
        return (string) json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The headers of the call. The signature is the HMAC-SHA256 of "{timestamp}.{body}" with the secret of the webhook,
     * so a receiver can check who sent it and refuse old calls that are replayed.
     *
     * @return array<string, string>
     */
    public function headers(?int $timestamp = null): array
    {
        $timestamp ??= now()->getTimestamp();

        return [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Mailbat-Webhook',
            'X-Mailbat-Event' => $this->event,
            'X-Mailbat-Delivery' => $this->uuid,
            'X-Mailbat-Timestamp' => (string) $timestamp,
            'X-Mailbat-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$this->body(), $this->webhook->secret),
        ];
    }

    /**
     * The uuid is the public identifier; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The finished calls older than the retention setting, deleted every night (see mailbat:prune). A call still
     * waiting for a retry is kept.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Setting::retentionCutoff(SettingField::RetentionWebhookDeliveries);

        return static::query()
            ->whereNot('status', WebhookDeliveryStatus::Pending)
            // Kept forever when the setting is emptied: the query matches nothing.
            ->when(is_null($cutoff), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when(! is_null($cutoff), fn (Builder $query) => $query->where('created_at', '<', $cutoff));
    }
}
