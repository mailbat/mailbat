<?php

namespace App\Jobs;

use App\Enums\TransactionalMessageStatus;
use App\Mail\TransactionalMail;
use App\Models\TransactionalMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sends a transactional email the API accepted (see TransactionalMessage), through the sender the call named or the
 * default one. Tried three times; after the last failure the error is kept on the message.
 */
#[Tries(3)]
#[Backoff([30, 120])]
#[DeleteWhenMissingModels]
class SendTransactionalMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(public TransactionalMessage $message) {}

    public function handle(): void
    {
        $message = $this->message;

        // Already sent by an earlier attempt, or given up.
        if ($message->status !== TransactionalMessageStatus::Queued) {
            return;
        }

        $template = $message->template;

        if (is_null($template)) {
            $this->fail(new RuntimeException('The template of the email was deleted before it was sent.'));

            return;
        }

        $pendingMail = is_null($message->sender) ? Mail::to($message->to) : $message->sender->mailer()->to($message->to);
        $pendingMail->send(new TransactionalMail($message, $template));

        $message->finish(TransactionalMessageStatus::Sent);
    }

    public function failed(?Throwable $exception): void
    {
        $this->message->finish(TransactionalMessageStatus::Failed, Str::limit((string) $exception?->getMessage(), 1000));
    }
}
