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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Runs every minute. The due emails of all running campaigns are queued in the order they became due, so when the
 * sending limits of the system settings hold some back, every campaign gets its turn; the rest wait for the next run.
 *
 * The limits count the emails waiting in the queue too, so a queue worker that was stopped for a while does not send a
 * pile of them at once when it starts again:
 * - per minute: at most that many emails are waiting in the queue after a run;
 * - per hour: the emails sent in the last hour and the ones waiting in the queue are at most that many.
 *
 * Without limits the queue is still only filled as far as the workers can follow (see queueRoom()): a broadcast to a
 * large list goes into the queue over several runs, not as one job per recipient at once. So a run stays short, and
 * a campaign paused or stopped meanwhile has not much left in the queue.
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

    /**
     * The fewest emails the queue is filled up to, whatever the workers sent in the last minute.
     */
    public const int MIN_QUEUE_SIZE = 1000;

    /**
     * The queue is filled up to this many times the emails the workers sent in the last minute, so they do not run dry
     * before the next run, and the queue of workers that keep up grows from run to run.
     */
    public const int QUEUE_SIZE_IN_MINUTES_OF_SENDING = 2;

    /**
     * How many due recipients are claimed and queued together.
     */
    private const int CLAIM_BATCH_SIZE = 500;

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

        $waitingInQueue = CampaignRecipient::query()
            ->where('queued_at', '>=', now()->subHours(self::QUEUED_EMAILS_COUNTED_FOR_HOURS))
            ->count();
        $limitBudget = $this->sendingLimitBudget($waitingInQueue);
        $queueRoom = $this->queueRoom($waitingInQueue);
        $budget = is_null($limitBudget) ? $queueRoom : min($limitBudget, $queueRoom);
        $queuedCount = $this->queueDueEmails($budget);

        foreach ($campaigns as $campaign) {
            // E.g. the last recipients dropped out, or the emails they waited for were deleted.
            $campaign->completeIfFinished();
        }

        $heldBack = match (true) {
            $queuedCount < $budget => '',
            ! is_null($limitBudget) && $limitBudget <= $queueRoom => ' (sending limit reached)',
            default => ' (queue full)',
        };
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
     * Queue the due emails of the running campaigns, the longest due first, at most $budget of them.
     */
    private function queueDueEmails(int $budget): int
    {
        $queuedCount = 0;

        // Every recipient fetched leaves the due ones (it is claimed, here or by a concurrent run), so each round
        // takes the next ones from the top; paging would skip some.
        while ($queuedCount < $budget) {
            $recipients = CampaignRecipient::query()
                ->whereIn('campaign_id', Campaign::query()->where('status', CampaignStatus::Active)->select('id'))
                ->where('status', CampaignRecipientStatus::Active)
                ->whereNotNull('next_send_at')
                ->where('next_send_at', '<=', now())
                ->orderBy('next_send_at')
                ->orderBy('id')
                ->limit(min(self::CLAIM_BATCH_SIZE, $budget - $queuedCount))
                ->get();

            if ($recipients->isEmpty()) {
                break;
            }

            $claimedIds = array_flip($this->claim($recipients->modelKeys()));
            $claimed = $recipients->filter(fn (CampaignRecipient $recipient): bool => isset($claimedIds[$recipient->id]));

            $claimed->each(fn (CampaignRecipient $recipient) => $recipient->forceFill(['next_send_at' => null, 'queued_at' => now()])->syncOriginal());
            Queue::bulk($claimed->map(fn (CampaignRecipient $recipient): SendCampaignEmail => new SendCampaignEmail($recipient))->values()->all());
            $queuedCount += $claimed->count();
        }

        return $queuedCount;
    }

    /**
     * Claim the recipients that are still due (next_send_at = null), so a concurrent run cannot queue them too. Their
     * rows are locked first: a concurrent run claiming the same ones waits, then finds them claimed.
     *
     * @param  array<int, int|string>  $recipientIds
     * @return array<int, mixed> The ids claimed here.
     */
    private function claim(array $recipientIds): array
    {
        return DB::transaction(function () use ($recipientIds): array {
            $dueIds = CampaignRecipient::query()
                ->whereKey($recipientIds)
                ->whereNotNull('next_send_at')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($dueIds !== []) {
                CampaignRecipient::query()->whereKey($dueIds)->update(['next_send_at' => null, 'queued_at' => now()]);
            }

            return $dueIds;
        });
    }

    /**
     * How many emails may be queued now under the sending limits of the system settings; null when there is none.
     */
    private function sendingLimitBudget(int $waitingInQueue): ?int
    {
        $perMinute = Setting::getValue(SettingField::SendingPerMinute->value);
        $perHour = Setting::getValue(SettingField::SendingPerHour->value);

        if (is_null($perMinute) && is_null($perHour)) {
            return null;
        }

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

    /**
     * How many more emails fit in the queue: it is filled up to QUEUE_SIZE_IN_MINUTES_OF_SENDING times what the workers
     * sent in the last minute, but at least to MIN_QUEUE_SIZE.
     */
    private function queueRoom(int $waitingInQueue): int
    {
        $sentInLastMinute = CampaignDelivery::query()->where('sent_at', '>', now()->subMinute())->count();
        $queueSize = max(self::MIN_QUEUE_SIZE, self::QUEUE_SIZE_IN_MINUTES_OF_SENDING * $sentInLastMinute);

        return max(0, $queueSize - $waitingInQueue);
    }
}
