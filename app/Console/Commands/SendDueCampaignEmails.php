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
use App\Models\Sender;
use App\Models\Setting;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Runs every minute. The due emails of all running campaigns are queued in the order they became due, so when the
 * sending limits hold some back, every campaign gets its turn; the rest wait for the next run.
 *
 * Every sender has limits of its own: the default one (the Mail tab of the system settings) those of the Sending tab,
 * the other senders (see Sender) their own. Each email is given its sender when it is queued: the one of its campaign,
 * or for a campaign that rotates its senders the next active sender that has room left. A campaign whose sender is
 * switched off goes out through the default one. When a sender reaches its limits only its campaigns wait.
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

    /**
     * The key of the default sender (the Mail tab of the system settings) in the budgets.
     */
    private const string DEFAULT_SENDER = 'default';

    /**
     * The keys of the other senders in the budgets are this followed by their id.
     */
    private const string SENDER_KEY_PREFIX = 'sender:';

    /**
     * How many more emails each sender may be given in this run (see senderBudgets()).
     *
     * @var array<string, int|null>
     */
    private array $senderBudgets = [];

    /**
     * The campaigns whose senders reached their limits in this run.
     *
     * @var array<int, true>
     */
    private array $heldBackCampaignIds = [];

    /**
     * Where the campaigns that rotate their senders go on in the list of the senders.
     */
    private int $rotation = 0;

    public function handle(): int
    {
        $enrolledCount = 0;
        $this->heldBackCampaignIds = [];
        $this->rotation = 0;

        $this->startScheduledCampaigns();

        $campaigns = Campaign::query()->where('status', CampaignStatus::Active)->get();

        foreach ($campaigns as $campaign) {
            $enrolledCount += $campaign->enrollNewSubscribers();

            // The winner of a subject test whose time is over goes to those who waited for it.
            $campaign->chooseDueSubjectWinner();

            // A broadcast email whose time has come is handed to everyone; queueDueEmails() sends it.
            $campaign->releaseDueBroadcastEmail();
        }

        $waitingBySender = CampaignRecipient::query()
            ->where('queued_at', '>=', now()->subHours(self::QUEUED_EMAILS_COUNTED_FOR_HOURS))
            ->groupBy('sender_id')
            ->selectRaw('sender_id, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'sender_id');
        $queueRoom = $this->queueRoom((int) $waitingBySender->sum());
        $this->senderBudgets = $this->senderBudgets($waitingBySender->all());
        $queuedCount = $this->queueDueEmails($queueRoom);

        foreach ($campaigns as $campaign) {
            // E.g. the last recipients dropped out, or the emails they waited for were deleted.
            $campaign->completeIfFinished();
        }

        $heldBack = match (true) {
            $this->heldBackCampaignIds !== [] => ' (sending limit reached)',
            $queuedCount >= $queueRoom => ' (queue full)',
            default => '',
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
     * Queue the due emails of the running campaigns, the longest due first, at most $queueRoom of them, each through
     * the sender chosen for it. The campaigns whose senders reached their limits are skipped.
     */
    private function queueDueEmails(int $queueRoom): int
    {
        $queuedCount = 0;

        // Every recipient fetched leaves the due ones (it is claimed, here or by a concurrent run, or its campaign is
        // held back), so each round takes the next ones from the top; paging would skip some.
        while ($queuedCount < $queueRoom) {
            $recipients = CampaignRecipient::query()
                ->with('campaign:id,sender_id,rotates_senders')
                ->whereIn('campaign_id', Campaign::query()->where('status', CampaignStatus::Active)->select('id'))
                ->whereNotIn('campaign_id', array_keys($this->heldBackCampaignIds))
                ->where('status', CampaignRecipientStatus::Active)
                ->whereNotNull('next_send_at')
                ->where('next_send_at', '<=', now())
                ->orderBy('next_send_at')
                ->orderBy('id')
                ->limit(min(self::CLAIM_BATCH_SIZE, $queueRoom - $queuedCount))
                ->get();

            if ($recipients->isEmpty()) {
                break;
            }

            $senderKeys = [];

            foreach ($recipients as $recipient) {
                if (isset($this->heldBackCampaignIds[$recipient->campaign_id])) {
                    continue;
                }

                $senderKey = $this->senderKeyFor($recipient->campaign);

                if (is_null($senderKey)) {
                    $this->heldBackCampaignIds[$recipient->campaign_id] = true;

                    continue;
                }

                $senderKeys[$recipient->id] = $senderKey;

                if (! is_null($this->senderBudgets[$senderKey])) {
                    $this->senderBudgets[$senderKey]--;
                }
            }

            if ($senderKeys === []) {
                continue;
            }

            $claimedIds = array_flip($this->claim(array_keys($senderKeys)));
            $claimed = $recipients->filter(fn (CampaignRecipient $recipient): bool => isset($claimedIds[$recipient->id]));

            foreach ($claimed->groupBy(fn (CampaignRecipient $recipient): string => $senderKeys[$recipient->id]) as $senderKey => $group) {
                CampaignRecipient::query()->whereKey($group->modelKeys())->update(['sender_id' => $this->senderIdOf((string) $senderKey)]);
            }

            $claimed->each(fn (CampaignRecipient $recipient) => $recipient->forceFill([
                'next_send_at' => null,
                'queued_at' => now(),
                'sender_id' => $this->senderIdOf($senderKeys[$recipient->id]),
            ])->syncOriginal()->unsetRelation('campaign'));
            Queue::bulk($claimed->map(fn (CampaignRecipient $recipient): SendCampaignEmail => new SendCampaignEmail($recipient))->values()->all());
            $queuedCount += $claimed->count();
        }

        return $queuedCount;
    }

    /**
     * The sender the next email of the campaign goes out through (see senderBudgets() for the keys), or null when it
     * has no room left under its limits.
     */
    private function senderKeyFor(Campaign $campaign): ?string
    {
        $pool = array_values(array_filter(array_keys($this->senderBudgets), fn (string $key): bool => $key !== self::DEFAULT_SENDER));

        if ($campaign->rotates_senders && $pool !== []) {
            foreach (range(1, count($pool)) as $ignored) {
                $senderKey = $pool[$this->rotation++ % count($pool)];

                if ($this->hasRoom($senderKey)) {
                    return $senderKey;
                }
            }

            return null;
        }

        $senderKey = self::SENDER_KEY_PREFIX.$campaign->sender_id;

        if ($campaign->rotates_senders || is_null($campaign->sender_id) || ! array_key_exists($senderKey, $this->senderBudgets)) {
            $senderKey = self::DEFAULT_SENDER;
        }

        return $this->hasRoom($senderKey) ? $senderKey : null;
    }

    private function hasRoom(string $senderKey): bool
    {
        return is_null($this->senderBudgets[$senderKey]) || $this->senderBudgets[$senderKey] > 0;
    }

    private function senderIdOf(string $senderKey): ?int
    {
        return $senderKey === self::DEFAULT_SENDER ? null : (int) substr($senderKey, strlen(self::SENDER_KEY_PREFIX));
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
     * How many emails each sender may be given now under its limits, null for one without limits: the default sender
     * under DEFAULT_SENDER, the active senders under SENDER_KEY_PREFIX and their id.
     *
     * @param  array<int|string, int|string>  $waitingBySender  The emails waiting in the queue by sender id ('' for the default one).
     * @return array<string, int|null>
     */
    private function senderBudgets(array $waitingBySender): array
    {
        $perMinute = Setting::getValue(SettingField::SendingPerMinute->value);
        $perHour = Setting::getValue(SettingField::SendingPerHour->value);

        $budgets = [self::DEFAULT_SENDER => $this->budgetUnder(
            is_null($perMinute) ? null : (int) $perMinute,
            is_null($perHour) ? null : (int) $perHour,
            (int) ($waitingBySender[''] ?? 0),
            fn (): int => CampaignDelivery::query()->whereNull('sender_id')->where('sent_at', '>', now()->subHour())->count(),
        )];

        foreach (Sender::query()->active()->orderBy('id')->get() as $sender) {
            $budgets[self::SENDER_KEY_PREFIX.$sender->id] = $this->budgetUnder(
                $sender->per_minute,
                $sender->per_hour,
                (int) ($waitingBySender[$sender->id] ?? 0),
                fn (): int => $sender->deliveries()->where('sent_at', '>', now()->subHour())->count(),
            );
        }

        return $budgets;
    }

    /**
     * How many emails a sender may be given under its limits; null when it has none.
     *
     * @param  Closure(): int  $sentInLastHour
     */
    private function budgetUnder(?int $perMinute, ?int $perHour, int $waitingInQueue, Closure $sentInLastHour): ?int
    {
        if (is_null($perMinute) && is_null($perHour)) {
            return null;
        }

        $budgets = [];

        if (! is_null($perMinute)) {
            $budgets[] = $perMinute - $waitingInQueue;
        }

        if (! is_null($perHour)) {
            $budgets[] = $perHour - $sentInLastHour() - $waitingInQueue;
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
