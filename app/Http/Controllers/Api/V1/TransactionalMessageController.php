<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TransactionalMessageStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TransactionalMessageResource;
use App\Jobs\SendTransactionalMessage;
use App\Models\ApiToken;
use App\Models\EmailTemplate;
use App\Models\Sender;
use App\Models\Subscriber;
use App\Models\TransactionalMessage;
use App\Rules\NotBlocked;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\MimeTypes;

/**
 * The transactional API: a template of the library sent to one address with the data of the call, e.g. a password
 * reminder or an order confirmation (see TransactionalMail). The email is sent from the queue: the call answers 202
 * with its id, and GET /tx/{id} tells whether it went out.
 */
class TransactionalMessageController extends Controller
{
    /**
     * The most values the data of a call may hold, counted after flattening.
     */
    public const int MAX_DATA_VALUES = 200;

    public const int MAX_ATTACHMENTS = 10;

    /**
     * The most bytes the attachments of a call may have together, decoded.
     */
    public const int MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    public function store(Request $request): JsonResponse
    {
        $request->merge(['to' => is_string($request->input('to')) ? mb_strtolower(trim($request->input('to'))) : $request->input('to')]);

        $input = $request->validate([
            'template' => ['required', 'uuid', Rule::exists('email_templates', 'uuid')],
            'to' => ['required', 'string', 'email:rfc', 'max:255', new NotBlocked],
            'subject' => ['nullable', 'string', 'max:255'],
            'data' => ['sometimes', 'array'],
            'sender' => ['sometimes', 'nullable', 'uuid', Rule::exists('senders', 'uuid')->where('is_active', true)],
            'attachments' => ['sometimes', 'array', 'max:'.self::MAX_ATTACHMENTS],
            'attachments.*' => ['array:filename,content,content_type'],
            'attachments.*.filename' => ['required', 'string', 'max:255', 'not_regex:~[/\\\\\x00-\x1f]~'],
            'attachments.*.content' => ['required', 'string', $this->base64Rule()],
            'attachments.*.content_type' => ['nullable', 'string', 'max:100', 'regex:~^[\w.+-]+/[\w.+-]+$~'],
        ]);

        $template = EmailTemplate::query()->where('uuid', $input['template'])->firstOrFail();
        $data = $this->flattenedData($input['data'] ?? []);
        // Line breaks are allowed in the base64 content (as in MIME); they are left out before decoding.
        $attachments = array_map(fn (array $attachment): array => [
            'filename' => (string) $attachment['filename'],
            'content' => preg_replace('/\s+/', '', (string) $attachment['content']) ?? '',
            'content_type' => isset($attachment['content_type']) ? (string) $attachment['content_type'] : null,
        ], array_values($input['attachments'] ?? []));

        $this->ensureSendable($template, $input['subject'] ?? null, $attachments);

        $message = DB::transaction(function () use ($request, $input, $template, $data, $attachments): TransactionalMessage {
            $message = TransactionalMessage::query()->create([
                'email_template_id' => $template->id,
                'sender_id' => isset($input['sender']) ? Sender::query()->where('uuid', $input['sender'])->value('id') : null,
                'api_token_id' => $this->token($request)->id,
                'subscriber_id' => Subscriber::query()->where('email', $input['to'])->value('id'),
                'to' => $input['to'],
                'subject' => $input['subject'] ?? null,
                'data' => $data,
                'status' => TransactionalMessageStatus::Queued,
            ]);

            $message->update(['attachments' => $this->storedAttachments($message, $attachments)]);

            return $message;
        });

        SendTransactionalMessage::dispatch($message);

        return TransactionalMessageResource::make($message->load('template'))->response()->setStatusCode(202);
    }

    /**
     * Only the emails of the token that sent them can be looked up.
     */
    public function show(Request $request, TransactionalMessage $transactionalMessage): TransactionalMessageResource
    {
        abort_unless($transactionalMessage->api_token_id === $this->token($request)->id, 404);

        return TransactionalMessageResource::make($transactionalMessage->load('template'));
    }

    /**
     * The data of the call with nested values flattened to dotted keys, so {{ order.number }} can be used. Lists of
     * plain values become comma-separated text.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    private function flattenedData(array $data): array
    {
        $flattened = [];

        foreach (Arr::dot($data) as $key => $value) {
            $key = (string) $key;

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]*$/', $key) !== 1) {
                throw ValidationException::withMessages(['data' => __('transactional.validation.data_key', ['key' => Str::limit($key, 50)])]);
            }

            if (! is_null($value) && ! is_scalar($value) && $value !== []) {
                throw ValidationException::withMessages(['data' => __('transactional.validation.data_value', ['key' => $key])]);
            }

            $flattened[$key] = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_scalar($value) => Str::limit((string) $value, 10_000, ''),
                default => '',
            };
        }

        if (count($flattened) > self::MAX_DATA_VALUES) {
            throw ValidationException::withMessages(['data' => __('transactional.validation.data_size', ['max' => self::MAX_DATA_VALUES])]);
        }

        return $flattened;
    }

    /**
     * The template has to have content and a subject (or the call one), and the attachments have to fit in the limit.
     *
     * @param  list<array{filename: string, content: string, content_type: string|null}>  $attachments
     */
    private function ensureSendable(EmailTemplate $template, ?string $subject, array $attachments): void
    {
        $hasContent = $template->format->isWritten() ? trim($template->body) !== '' : ($template->blocks ?? []) !== [];

        if (! $hasContent) {
            throw ValidationException::withMessages(['template' => __('transactional.validation.empty_template')]);
        }

        if (blank($subject) && blank($template->subject)) {
            throw ValidationException::withMessages(['subject' => __('transactional.validation.subject_required')]);
        }

        $bytes = array_sum(array_map(fn (array $attachment): int => (int) floor(strlen(rtrim($attachment['content'], '=')) * 3 / 4), $attachments));

        if ($bytes > self::MAX_ATTACHMENT_BYTES) {
            throw ValidationException::withMessages(['attachments' => __('transactional.validation.attachments_size', ['max' => self::MAX_ATTACHMENT_BYTES / 1024 / 1024])]);
        }
    }

    /**
     * Put the attachments on the disk until the email is sent.
     *
     * @param  list<array{filename: string, content: string, content_type: string|null}>  $attachments
     * @return list<array{filename: string, path: string, content_type: string}>
     */
    private function storedAttachments(TransactionalMessage $message, array $attachments): array
    {
        $stored = [];

        foreach ($attachments as $index => $attachment) {
            $path = $message->attachmentDirectory().'/'.$index;

            Storage::disk(TransactionalMessage::ATTACHMENT_DISK)->put($path, (string) base64_decode($attachment['content'], true));

            $stored[] = ['filename' => $attachment['filename'], 'path' => $path, 'content_type' => $attachment['content_type'] ?? $this->contentTypeOf($attachment['filename'])];
        }

        return $stored;
    }

    /**
     * The content type of a file by the extension of its name, for an attachment given without one.
     */
    private function contentTypeOf(string $filename): string
    {
        return MimeTypes::getDefault()->getMimeTypes(pathinfo($filename, PATHINFO_EXTENSION))[0] ?? 'application/octet-stream';
    }

    private function base64Rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || base64_decode(preg_replace('/\s+/', '', $value) ?? '', true) === false) {
                $fail(__('transactional.validation.base64'));
            }
        };
    }

    private function token(Request $request): ApiToken
    {
        /** @var ApiToken */
        return $request->attributes->get('api_token');
    }
}
