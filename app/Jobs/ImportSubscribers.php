<?php

namespace App\Jobs;

use App\Enums\SubscriberImportStatus;
use App\Models\SubscriberImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

/**
 * Imports the rows of an uploaded CSV file of subscribers in short runs: each job works for at most
 * TIME_BUDGET_SECONDS, then queues the next one, which goes on where it stopped (see SubscriberImport::run()).
 *
 * So no job outlasts the "retry_after" of the queue connections (90 seconds by default; a longer job would be handed
 * to another worker while it still runs), and the campaign emails and webhooks queued in the meantime get their turn
 * between the runs instead of waiting for the whole file. A run that broke off is retried safely: the rows it stored
 * are not imported again.
 */
#[Tries(3)]
#[Backoff(10)]
#[Timeout(self::TIMEOUT_SECONDS)]
#[DeleteWhenMissingModels]
class ImportSubscribers implements ShouldQueue
{
    use Queueable;

    /**
     * How long one run imports before it hands over to the next one. It is checked after every chunk of rows.
     */
    public const int TIME_BUDGET_SECONDS = 45;

    /**
     * The longest a run may take: the budget plus the last chunk. Keep it below the queue's retry_after.
     */
    public const int TIMEOUT_SECONDS = 75;

    public function __construct(
        public SubscriberImport $subscriberImport,
        public float $timeBudgetSeconds = self::TIME_BUDGET_SECONDS,
    ) {}

    public function handle(): void
    {
        // E.g. the job was queued twice, or it is retried after the import failed for good.
        if (in_array($this->subscriberImport->status, [SubscriberImportStatus::Completed, SubscriberImportStatus::Failed], true)) {
            return;
        }

        if (! $this->subscriberImport->run($this->timeBudgetSeconds)) {
            self::dispatch($this->subscriberImport, $this->timeBudgetSeconds);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->subscriberImport->markFailed($exception?->getMessage() ?? __('subscriber_imports.unknown_error'));
    }
}
