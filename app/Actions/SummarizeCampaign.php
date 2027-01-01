<?php

namespace App\Actions;

use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\UnsubscribeReason;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\Unsubscription;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use stdClass;

/**
 * The figures of a campaign, for its statistics page and the API (GET /api/v1/campaigns/{id}/stats): where the
 * recipients are, what was sent, opened and clicked, per email too, the most clicked links and the unsubscriptions.
 * The opens and clicks of machines are left out (see DetectMachineTraffic).
 *
 * @phpstan-type CampaignRates array{campaign: Campaign, sent: int, open_rate: float, click_rate: float, unsubscribe_rate: float, bounce_rate: float, complaint_rate: float}
 */
class SummarizeCampaign
{
    /**
     * The hours after the sending that the hourly figures cover one by one.
     */
    public const int HOURLY_HOURS = 48;

    /**
     * The number of earlier campaigns a campaign is compared with.
     */
    public const int PREVIOUS_CAMPAIGNS = 5;

    /**
     * The number of recipients in each status, and in all.
     *
     * @return array{total: int, active: int, completed: int, cancelled: int, stopped: int}
     */
    public function recipientCounts(Campaign $campaign): array
    {
        $counts = $campaign->recipients()
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'status');

        $active = (int) ($counts[CampaignRecipientStatus::Active->value] ?? 0);
        $completed = (int) ($counts[CampaignRecipientStatus::Completed->value] ?? 0);
        $cancelled = (int) ($counts[CampaignRecipientStatus::Cancelled->value] ?? 0);
        $stopped = (int) ($counts[CampaignRecipientStatus::Stopped->value] ?? 0);

        return [
            'total' => $active + $completed + $cancelled + $stopped,
            'active' => $active,
            'completed' => $completed,
            'cancelled' => $cancelled,
            'stopped' => $stopped,
        ];
    }

    /**
     * The sent and failed deliveries, and how many of the sent ones were opened and clicked.
     *
     * @return array{sent: int, failed: int, opened: int, clicked: int}
     */
    public function deliveryCounts(Campaign $campaign): array
    {
        $counts = $campaign->deliveries()
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate, sum(case when opened_at is null then 0 else 1 end) as opened, sum(case when clicked_at is null then 0 else 1 end) as clicked')
            ->toBase()
            ->get()
            ->keyBy('status');

        $sent = $counts[CampaignDeliveryStatus::Sent->value] ?? null;

        return [
            'sent' => (int) ($sent->aggregate ?? 0),
            'failed' => (int) ($counts[CampaignDeliveryStatus::Failed->value]->aggregate ?? 0),
            'opened' => (int) ($sent->opened ?? 0),
            'clicked' => (int) ($sent->clicked ?? 0),
        ];
    }

    /**
     * The links clicked most often: all their clicks, and the number of deliveries they were clicked in.
     *
     * @return list<array{url: string, clicks: int, recipients: int}>
     */
    public function topLinks(Campaign $campaign, int $limit = 10): array
    {
        $rows = $campaign->clicks()
            ->byPeople()
            ->groupBy('url')
            ->selectRaw('url, count(*) as clicks, count(distinct campaign_delivery_id) as recipients')
            ->orderByDesc('clicks')
            ->orderBy('url')
            ->limit($limit)
            ->toBase()
            ->get();

        $links = [];

        foreach ($rows as $row) {
            $links[] = ['url' => (string) $row->url, 'clicks' => (int) $row->clicks, 'recipients' => (int) $row->recipients];
        }

        return $links;
    }

    /**
     * One row per email of the sequence (plus one for the deliveries of deleted emails, if any): how many recipients
     * wait for it, got it, opened it, clicked in it, or failed to get it, and how many unsubscribed through its link,
     * bounced (hard or soft) or complained about it.
     *
     * @return list<array{position: int|null, subject: string, waiting: int, sent: int, opened: int, clicked: int, failed: int, unsubscribed: int, bounced: int, complained: int}>
     */
    public function funnel(Campaign $campaign): array
    {
        $unsubscribedCounts = $campaign->unsubscriptions()
            ->groupBy('campaign_email_id')
            ->selectRaw('campaign_email_id, count(*) as aggregate')
            ->toBase()
            ->get();

        $bounceCounts = BounceEvent::query()
            ->where('bounce_events.campaign_id', $campaign->id)
            ->join('campaign_deliveries', 'campaign_deliveries.id', '=', 'bounce_events.campaign_delivery_id')
            ->groupBy('campaign_deliveries.campaign_email_id', 'bounce_events.type')
            ->selectRaw('campaign_deliveries.campaign_email_id, bounce_events.type, count(*) as aggregate')
            ->toBase()
            ->get();

        $emailIdOf = fn (stdClass $row): ?int => $row->campaign_email_id === null ? null : (int) $row->campaign_email_id;
        $countUnsubscribed = fn (?int $emailId): int => (int) $unsubscribedCounts->filter(fn (stdClass $row): bool => $emailIdOf($row) === $emailId)->sum('aggregate');
        $countBounces = fn (?int $emailId, BounceType ...$types): int => (int) $bounceCounts
            ->filter(fn (stdClass $row): bool => $emailIdOf($row) === $emailId && in_array($row->type, array_map(fn (BounceType $type): string => $type->value, $types), true))
            ->sum('aggregate');

        $waitingCounts = $campaign->recipients()
            ->where('status', CampaignRecipientStatus::Active)
            ->whereNotNull('next_campaign_email_id')
            ->groupBy('next_campaign_email_id')
            ->selectRaw('next_campaign_email_id, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'next_campaign_email_id');

        $deliveryCounts = $campaign->deliveries()
            ->groupBy('campaign_email_id', 'status')
            ->selectRaw('campaign_email_id, status, count(*) as aggregate, sum(case when opened_at is null then 0 else 1 end) as opened, sum(case when clicked_at is null then 0 else 1 end) as clicked')
            ->toBase()
            ->get();

        $countDeliveries = fn (?int $emailId, CampaignDeliveryStatus $status, string $column = 'aggregate'): int => (int) $deliveryCounts
            ->filter(fn (object $row): bool => ($row->campaign_email_id === null ? null : (int) $row->campaign_email_id) === $emailId && $row->status === $status->value)
            ->sum($column);

        $rows = [];

        foreach ($campaign->emails()->get() as $index => $email) {
            $rows[] = [
                'position' => $index + 1,
                'subject' => $email->subject,
                'waiting' => (int) ($waitingCounts[$email->id] ?? 0),
                'sent' => $countDeliveries($email->id, CampaignDeliveryStatus::Sent),
                'opened' => $countDeliveries($email->id, CampaignDeliveryStatus::Sent, 'opened'),
                'clicked' => $countDeliveries($email->id, CampaignDeliveryStatus::Sent, 'clicked'),
                'failed' => $countDeliveries($email->id, CampaignDeliveryStatus::Failed),
                'unsubscribed' => $countUnsubscribed($email->id),
                'bounced' => $countBounces($email->id, BounceType::Hard, BounceType::Soft),
                'complained' => $countBounces($email->id, BounceType::Complaint),
            ];
        }

        $deletedSent = $countDeliveries(null, CampaignDeliveryStatus::Sent);
        $deletedFailed = $countDeliveries(null, CampaignDeliveryStatus::Failed);
        $deletedUnsubscribed = $countUnsubscribed(null);

        if ($deletedSent + $deletedFailed + $deletedUnsubscribed > 0) {
            $rows[] = [
                'position' => null,
                'subject' => __('campaigns.stats.deleted_email'),
                'waiting' => 0,
                'sent' => $deletedSent,
                'opened' => $countDeliveries(null, CampaignDeliveryStatus::Sent, 'opened'),
                'clicked' => $countDeliveries(null, CampaignDeliveryStatus::Sent, 'clicked'),
                'failed' => $deletedFailed,
                'unsubscribed' => $deletedUnsubscribed,
                'bounced' => $countBounces(null, BounceType::Hard, BounceType::Soft),
                'complained' => $countBounces(null, BounceType::Complaint),
            ];
        }

        return $rows;
    }

    /**
     * The unsubscriptions through the links of the campaign's emails, by the reason given (null: none given), in the
     * order of the reasons, no reason last.
     *
     * @return array{total: int, reasons: list<array{reason: UnsubscribeReason|null, count: int}>}
     */
    public function unsubscriptions(Campaign $campaign): array
    {
        $counts = $campaign->unsubscriptions()
            ->groupBy('reason')
            ->selectRaw('reason, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'reason');

        $reasons = [];

        foreach ([...UnsubscribeReason::cases(), null] as $reason) {
            $count = (int) ($counts[$reason->value ?? ''] ?? 0);

            if ($count > 0) {
                $reasons[] = ['reason' => $reason, 'count' => $count];
            }
        }

        return ['total' => (int) $counts->sum(), 'reasons' => $reasons];
    }

    /**
     * When the recipients opened the emails and clicked in them, in hours after each email was sent to them: the first
     * openings and the clicks of people in each of the first HOURLY_HOURS hours, and the number of those after that.
     *
     * @return array{opens: list<int>, clicks: list<int>, later_opens: int, later_clicks: int}
     */
    public function hourly(Campaign $campaign): array
    {
        $driver = $campaign->getConnection()->getDriverName();

        $opens = $campaign->deliveries()
            ->where('status', CampaignDeliveryStatus::Sent)
            ->whereNotNull('opened_at')
            ->selectRaw($this->hoursBetween($driver, 'campaign_deliveries.sent_at', 'campaign_deliveries.opened_at').' as hour, count(*) as aggregate')
            ->groupBy('hour')
            ->toBase()
            ->pluck('aggregate', 'hour');

        $clicks = $campaign->clicks()
            ->byPeople()
            ->join('campaign_deliveries', 'campaign_deliveries.id', '=', 'campaign_clicks.campaign_delivery_id')
            ->selectRaw($this->hoursBetween($driver, 'campaign_deliveries.sent_at', 'campaign_clicks.clicked_at').' as hour, count(*) as aggregate')
            ->groupBy('hour')
            ->toBase()
            ->pluck('aggregate', 'hour');

        [$opensByHour, $laterOpens] = $this->spreadOverHours($opens->all());
        [$clicksByHour, $laterClicks] = $this->spreadOverHours($clicks->all());

        return ['opens' => $opensByHour, 'clicks' => $clicksByHour, 'later_opens' => $laterOpens, 'later_clicks' => $laterClicks];
    }

    /**
     * The campaign beside the latest PREVIOUS_CAMPAIGNS campaigns of its type started before it, with the average of
     * those: the rates are percentages of the emails sent (the bounce rate counts the hard bounces, as the mail
     * providers do). Campaigns that sent nothing are left out of the average.
     *
     * @return array{current: CampaignRates, previous: list<CampaignRates>, average: array{open_rate: float, click_rate: float, unsubscribe_rate: float, bounce_rate: float, complaint_rate: float}|null}
     */
    public function comparison(Campaign $campaign): array
    {
        $previous = is_null($campaign->started_at) ? new EloquentCollection : Campaign::query()
            ->whereKeyNot($campaign->getKey())
            ->where('type', $campaign->type)
            ->where('status', '!=', CampaignStatus::Draft)
            ->where('started_at', '<', $campaign->started_at)
            ->latest('started_at')
            ->latest('id')
            ->limit(self::PREVIOUS_CAMPAIGNS)
            ->get();

        $campaignIds = [$campaign->id, ...$previous->modelKeys()];

        $deliveries = CampaignDelivery::query()
            ->whereIn('campaign_id', $campaignIds)
            ->where('status', CampaignDeliveryStatus::Sent)
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, count(*) as sent, sum(case when opened_at is null then 0 else 1 end) as opened, sum(case when clicked_at is null then 0 else 1 end) as clicked')
            ->toBase()
            ->get()
            ->keyBy('campaign_id');

        $unsubscriptions = Unsubscription::query()
            ->whereIn('campaign_id', $campaignIds)
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'campaign_id');

        $bounces = BounceEvent::query()
            ->whereIn('campaign_id', $campaignIds)
            ->whereIn('type', [BounceType::Hard, BounceType::Complaint])
            ->groupBy('campaign_id', 'type')
            ->selectRaw('campaign_id, type, count(*) as aggregate')
            ->toBase()
            ->get();

        $ratesOf = function (Campaign $compared) use ($deliveries, $unsubscriptions, $bounces): array {
            $counts = $deliveries[$compared->id] ?? null;
            $sent = (int) ($counts->sent ?? 0);
            $bouncesOf = fn (BounceType $type): int => (int) $bounces
                ->filter(fn (object $row): bool => (int) $row->campaign_id === $compared->id && $row->type === $type->value)
                ->sum('aggregate');

            return [
                'campaign' => $compared,
                'sent' => $sent,
                'open_rate' => $this->rate((int) ($counts->opened ?? 0), $sent),
                'click_rate' => $this->rate((int) ($counts->clicked ?? 0), $sent),
                'unsubscribe_rate' => $this->rate((int) ($unsubscriptions[$compared->id] ?? 0), $sent),
                'bounce_rate' => $this->rate($bouncesOf(BounceType::Hard), $sent),
                'complaint_rate' => $this->rate($bouncesOf(BounceType::Complaint), $sent),
            ];
        };

        $previousRates = array_values($previous->map($ratesOf)->all());
        $measured = array_values(array_filter($previousRates, fn (array $rates): bool => $rates['sent'] > 0));
        $averageOf = fn (string $rate): float => round(array_sum(array_column($measured, $rate)) / count($measured), 2);

        return [
            'current' => $ratesOf($campaign),
            'previous' => $previousRates,
            'average' => $measured === [] ? null : [
                'open_rate' => $averageOf('open_rate'),
                'click_rate' => $averageOf('click_rate'),
                'unsubscribe_rate' => $averageOf('unsubscribe_rate'),
                'bounce_rate' => $averageOf('bounce_rate'),
                'complaint_rate' => $averageOf('complaint_rate'),
            ],
        ];
    }

    /**
     * A part of the sent emails as a percentage with two decimals.
     */
    private function rate(int $part, int $sent): float
    {
        return $sent === 0 ? 0.0 : round($part / $sent * 100, 2);
    }

    /**
     * The whole hours from one time column to another, as SQL of the driver. Only constant column names go into it.
     *
     * @param  'campaign_deliveries.sent_at'  $from
     * @param  'campaign_deliveries.opened_at'|'campaign_clicks.clicked_at'  $to
     * @return literal-string
     */
    private function hoursBetween(string $driver, string $from, string $to): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "timestampdiff(hour, {$from}, {$to})",
            'pgsql' => "floor(extract(epoch from ({$to} - {$from})) / 3600)",
            default => "cast((julianday({$to}) - julianday({$from})) * 24 as integer)",
        };
    }

    /**
     * The counts by hour put into the first HOURLY_HOURS hours (a time before the sending, from a clock off by a little,
     * counts in the first one), and the sum of the later ones.
     *
     * @param  array<int|string, mixed>  $countsByHour
     * @return array{0: list<int>, 1: int}
     */
    private function spreadOverHours(array $countsByHour): array
    {
        $hours = array_fill(0, self::HOURLY_HOURS, 0);
        $later = 0;

        foreach ($countsByHour as $hour => $count) {
            $hour = max(0, (int) $hour);

            if ($hour >= self::HOURLY_HOURS) {
                $later += (int) $count;

                continue;
            }

            $hours[$hour] += (int) $count;
        }

        return [$hours, $later];
    }

    /**
     * The opens and clicks taken for machines' (see DetectMachineTraffic), left out of the figures.
     *
     * @return array{opens: int, clicks: int}
     */
    public function machineTraffic(Campaign $campaign): array
    {
        return [
            'opens' => (int) $campaign->deliveries()->sum('machine_open_count'),
            'clicks' => $campaign->clicks()->whereNotNull('machine_reason')->count(),
        ];
    }
}
