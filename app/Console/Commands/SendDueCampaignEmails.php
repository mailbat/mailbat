<?php

namespace App\Console\Commands;

use App\Actions\NotifyAdminsOfFailure;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\SettingField;
use App\Jobs\SendCampaignEmail;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignRecipient;
use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Runs every minute. The due emails of all running campaigns are queued in the order they became due, so when the
 * sending limits of the system settings hold some back, every campaign gets its turn; the rest wait for the next run.
 *
 * The limits count the emails waiting in the queue too, so a queue worker that was stopped for a while does not send a
 * pile of them at once when it starts again:
 * - per minute: at most that many emails are waiting in the queue after a run;
 * - per hour: the emails sent in the last hour and the ones waiting in the queue are at most that many.
 */
#[Signature('campaigns:send-due')]
#[Description('Enroll the new subscribers of the running campaigns and queue the emails that are due')]
class SendDueCampaignEmails extends Command
{
    /**
     * An email that has been waiting in the queue for longer is taken as lost (e.g. the queue was cleared), so it does
     * not hold back the limits for good.
     */
    private const int QUEUED_EMAILS_COUNTED_FOR_HOURS = 24;

    public function handle(): int
    {
        $enrolledCount = 0;

        $this->startScheduledCampaigns();

        $campaigns = Campaign::query()->where('status', CampaignStatus::Active)->get();

        foreach ($campaigns as $campaign) {
            $enrolledCount += $campaign->enrollNewSubscribers();

            // The winner of a subject test whose time is over goes to those who waited for it.
            $campaign->chooseDueSubjectWinner();

            // A broadcast email whose time has come is handed to everyone; queueDueEmails() sends it.
            $campaign->releaseDueBroadcastEmail();
        }

        $sendingBudget = $this->sendingBudget();
        $queuedCount = $this->queueDueEmails($sendingBudget);

        foreach ($campaigns as $campaign) {
            // E.g. the last recipients dropped out, or the emails they waited for were deleted.
            $campaign->completeIfFinished();
        }

        $heldBack = is_null($sendingBudget) || $queuedCount < $sendingBudget ? '' : ' (sending limit reached)';
        $this->components->info("Enrolled: {$enrolledCount}, queued: {$queuedCount}{$heldBack}.");

        return self::SUCCESS;
    }

    /**
     * Start the scheduled campaigns whose time has come. One that can no longer be started stays a draft, and the
     * super admins are told, as nobody is watching when it happens.
     */
    private function startScheduledCampaigns(): void
    {
        Campaign::query()
            ->where('status', CampaignStatus::Draft)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->get()
            ->each(function (Campaign $campaign): void {
                if ($campaign->startIfDue() === false) {
                    app(NotifyAdminsOfFailure::class)(
                        new RuntimeException("The scheduled campaign \"{$campaign->name}\" could not be started: it has no list or an email without content. Its schedule was cleared."),
                        'campaigns:send-due',
                    );
                }
            });
    }

    /**
     * Queue the due emails of the running campaigns, the longest due first, at most $budget of them (null: all).
     */
    private function queueDueEmails(?int $budget): int
    {
        $queuedCount = 0;

        // Every recipient fetched leaves the due ones (it is claimed, here or by a concurrent run), so each round
        // takes the next ones from the top; paging would skip some.
        while (is_null($budget) || $queuedCount < $budget) {
            $recipients = CampaignRecipient::query()
                ->whereIn('campaign_id', Campaign::query()->where('status', CampaignStatus::Active)->select('id'))
                ->where('status', CampaignRecipientStatus::Active)
                ->whereNotNull('next_send_at')
                ->where('next_send_at', '<=', now())
                ->orderBy('next_send_at')
                ->orderBy('id')
                ->limit(is_null($budget) ? 500 : min(500, $budget - $queuedCount))
                ->get();

            if ($recipients->isEmpty()) {
                break;
            }

            foreach ($recipients as $recipient) {
                // Claiming the recipient (next_send_at = null) first keeps a concurrent run from queueing it twice.
                $isClaimed = CampaignRecipient::query()
                    ->whereKey($recipient->id)
                    ->whereNotNull('next_send_at')
                    ->update(['next_send_at' => null, 'queued_at' => now()]) === 1;

                if ($isClaimed) {
                    $recipient->forceFill(['next_send_at' => null, 'queued_at' => now()])->syncOriginal();
                    SendCampaignEmail::dispatch($recipient);
                    $queuedCount++;
                }
            }
        }

        return $queuedCount;
    }

    /**
     * How many emails may be queued now under the sending limits; null when there is no limit.
     */
    private function sendingBudget(): ?int
    {
        $perMinute = Setting::getValue(SettingField::SendingPerMinute->value);
        $perHour = Setting::getValue(SettingField::SendingPerHour->value);

        if (is_null($perMinute) && is_null($perHour)) {
            return null;
        }

        $waitingInQueue = CampaignRecipient::query()
            ->where('queued_at', '>=', now()->subHours(self::QUEUED_EMAILS_COUNTED_FOR_HOURS))
            ->count();

        $budgets = [];

        if (! is_null($perMinute)) {
            $budgets[] = (int) $perMinute - $waitingInQueue;
        }

        if (! is_null($perHour)) {
            $sentInLastHour = CampaignDelivery::query()->where('sent_at', '>', now()->subHour())->count();

            $budgets[] = (int) $perHour - $sentInLastHour - $waitingInQueue;
        }

        return max(0, min($budgets));
    }
}
