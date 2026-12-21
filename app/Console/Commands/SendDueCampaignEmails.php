<?php

namespace App\Console\Commands;

use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Jobs\SendCampaignEmail;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

#[Signature('campaigns:send-due')]
#[Description('Enroll the new subscribers of the running campaigns and queue the emails that are due')]
class SendDueCampaignEmails extends Command
{
    public function handle(): int
    {
        $enrolledCount = 0;
        $queuedCount = 0;

        Campaign::query()->where('status', CampaignStatus::Active)->each(function (Campaign $campaign) use (&$enrolledCount, &$queuedCount): void {
            $enrolledCount += $campaign->enrollNewSubscribers();

            // A broadcast email whose time has come is handed to everyone; the loop below sends it.
            $campaign->releaseDueBroadcastEmail();

            $campaign->recipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->whereNotNull('next_send_at')
                ->where('next_send_at', '<=', now())
                ->chunkById(500, function (Collection $recipients) use (&$queuedCount): void {
                    foreach ($recipients as $recipient) {
                        // Claiming the recipient (next_send_at = null) first keeps a concurrent run from queueing it twice.
                        $isClaimed = CampaignRecipient::query()
                            ->whereKey($recipient->id)
                            ->whereNotNull('next_send_at')
                            ->update(['next_send_at' => null]) === 1;

                        if ($isClaimed) {
                            SendCampaignEmail::dispatch($recipient);
                            $queuedCount++;
                        }
                    }
                });

            // E.g. the last recipients dropped out, or the emails they waited for were deleted.
            $campaign->completeIfFinished();
        });

        $this->components->info("Enrolled: {$enrolledCount}, queued: {$queuedCount}.");

        return self::SUCCESS;
    }
}
