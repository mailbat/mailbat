<?php

namespace App\Models;

use App\Enums\SettingField;
use App\Enums\TransactionalMessageStatus;
use Database\Factories\TransactionalMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A transactional email asked for through the API (POST /api/v1/tx): a saved template sent to one address with the
 * data of the call, e.g. a password reminder or an order confirmation. It is sent from the queue by
 * SendTransactionalMessage. The data of the call and the attachments are only kept until the email is sent or fails,
 * as they may be personal (a reset link, an invoice); the record itself is deleted after the retention set in the
 * system settings (see mailbat:prune).
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $email_template_id
 * @property int|null $sender_id
 * @property int|null $api_token_id
 * @property int|null $subscriber_id
 * @property string $to
 * @property string|null $subject The subject given in the call, instead of the template's.
 * @property array<string, string>|null $data The values of the merge tags given in the call, flattened with dots.
 * @property list<array{filename: string, path: string, content_type: string|null}>|null $attachments
 * @property TransactionalMessageStatus $status
 * @property string|null $error
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EmailTemplate|null $template
 * @property-read Sender|null $sender
 * @property-read Subscriber|null $subscriber
 */
#[Fillable(['email_template_id', 'sender_id', 'api_token_id', 'subscriber_id', 'to', 'subject', 'data', 'attachments', 'status', 'error', 'sent_at'])]
#[Hidden(['data'])]
class TransactionalMessage extends Model
{
    /** @use HasFactory<TransactionalMessageFactory> */
    use HasFactory, HasUuids, MassPrunable;

    /**
     * The disk and the folder the attachments wait on until the email is sent.
     */
    public const string ATTACHMENT_DISK = 'local';

    public const string ATTACHMENT_DIRECTORY = 'transactional-attachments';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'encrypted:array',
            'attachments' => 'array',
            'status' => TransactionalMessageStatus::class,
            'sent_at' => 'datetime',
        ];
    }

    /**
     * The uuid is the public identifier in the API; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The folder of the attachments of this email.
     */
    public function attachmentDirectory(): string
    {
        return self::ATTACHMENT_DIRECTORY.'/'.$this->uuid;
    }

    /**
     * Record the outcome, and forget the data and the attachments of the call, which are no longer needed.
     */
    public function finish(TransactionalMessageStatus $status, ?string $error = null): void
    {
        Storage::disk(self::ATTACHMENT_DISK)->deleteDirectory($this->attachmentDirectory());

        $this->update([
            'status' => $status,
            'error' => $error,
            'sent_at' => $status === TransactionalMessageStatus::Sent ? now() : null,
            'data' => null,
            'attachments' => null,
        ]);
    }

    /**
     * @return BelongsTo<EmailTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'email_template_id');
    }

    /**
     * @return BelongsTo<Sender, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(Sender::class);
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * The finished emails older than the retention setting, deleted every night (see mailbat:prune). Those still
     * waiting to be sent are kept.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Setting::retentionCutoff(SettingField::RetentionTransactionalMessages);

        return static::query()
            // Kept forever when the setting is emptied: the query matches nothing.
            ->when(is_null($cutoff), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when(! is_null($cutoff), fn (Builder $query) => $query
                ->where('status', '!=', TransactionalMessageStatus::Queued)
                ->where('created_at', '<', $cutoff));
    }
}
