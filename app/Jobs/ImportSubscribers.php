<?php

namespace App\Jobs;

use App\Models\SubscriberImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

/**
 * Imports the rows of an uploaded CSV file of subscribers. Not retried: a second run would count the rows imported
 * before the failure again.
 */
#[Tries(1)]
#[Timeout(1800)]
#[DeleteWhenMissingModels]
class ImportSubscribers implements ShouldQueue
{
    use Queueable;

    public function __construct(public SubscriberImport $subscriberImport) {}

    public function handle(): void
    {
        $this->subscriberImport->run();
    }

    public function failed(?Throwable $exception): void
    {
        $this->subscriberImport->markFailed($exception?->getMessage() ?? __('subscriber_imports.unknown_error'));
    }
}
