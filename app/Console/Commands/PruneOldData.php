<?php

namespace App\Console\Commands;

use App\Enums\SettingField;
use App\Models\BounceEvent;
use App\Models\Setting;
use App\Models\SubscriberImport;
use App\Models\TransactionalMessage;
use App\Models\WebhookDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs every night. Deletes the log records older than the data retention settings, so the database of a small server
 * does not grow without limit: the webhook log, the bounce events, the import history, the transactional emails and
 * the failed jobs. A setting
 * left empty keeps those records forever. The campaign statistics are never deleted.
 */
#[Signature('mailbat:prune')]
#[Description('Delete the log records older than the data retention settings')]
class PruneOldData extends Command
{
    public function handle(): int
    {
        $this->call('model:prune', [
            '--model' => [WebhookDelivery::class, BounceEvent::class, SubscriberImport::class, TransactionalMessage::class],
        ]);

        $failedJobsDays = Setting::retentionDays(SettingField::RetentionFailedJobs);

        if (! is_null($failedJobsDays)) {
            $this->call('queue:prune-failed', ['--hours' => $failedJobsDays * 24]);
        }

        return self::SUCCESS;
    }
}
