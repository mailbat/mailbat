<?php

namespace App\Actions;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\UnsubscribeReason;
use App\Models\Campaign;

/**
 * The figures of a campaign, for its statistics page and the API (GET /api/v1/campaigns/{id}/stats): where the
 * recipients are, what was sent, opened and clicked, per email too, the most clicked links and the unsubscriptions.
 * The opens and clicks of machines are left out (see DetectMachineTraffic).
 */
class SummarizeCampaign
{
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
     * wait for it, got it, opened it, clicked in it, or failed to get it.
     *
     * @return list<array{position: int|null, subject: string, waiting: int, sent: int, opened: int, clicked: int, failed: int}>
     */
    public function funnel(Campaign $campaign): array
    {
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
            ];
        }

        $deletedSent = $countDeliveries(null, CampaignDeliveryStatus::Sent);
        $deletedFailed = $countDeliveries(null, CampaignDeliveryStatus::Failed);

        if ($deletedSent + $deletedFailed > 0) {
            $rows[] = [
                'position' => null,
                'subject' => __('campaigns.stats.deleted_email'),
                'waiting' => 0,
                'sent' => $deletedSent,
                'opened' => $countDeliveries(null, CampaignDeliveryStatus::Sent, 'opened'),
                'clicked' => $countDeliveries(null, CampaignDeliveryStatus::Sent, 'clicked'),
                'failed' => $deletedFailed,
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
