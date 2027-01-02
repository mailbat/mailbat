<?php

namespace App\Actions;

use App\Models\Campaign;

/**
 * The figures of a campaign's statistics page in one array, for the API (GET /api/v1/campaigns/{id}/stats) and the
 * MCP server: the opens and clicks of people (see DetectMachineTraffic), the complaint and bounce rates (see
 * MeasureDeliverability), the unsubscriptions, the most clicked links and each email.
 */
class ReportCampaignStatistics
{
    public function __construct(
        private SummarizeCampaign $summary,
        private MeasureDeliverability $measureDeliverability,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Campaign $campaign): array
    {
        $deliveries = $this->summary->deliveryCounts($campaign);
        $unsubscriptions = $this->summary->unsubscriptions($campaign);
        $deliverability = $this->measureDeliverability->forCampaign($campaign);
        $rateOf = fn (int $part, int $whole): float => $whole === 0 ? 0.0 : round($part / $whole * 100, 2);

        return [
            'campaign' => $campaign->uuid,
            'recipients' => $this->summary->recipientCounts($campaign),
            'deliveries' => [
                ...$deliveries,
                'open_rate' => $rateOf($deliveries['opened'], $deliveries['sent']),
                'click_rate' => $rateOf($deliveries['clicked'], $deliveries['sent']),
            ],
            'machine_traffic' => $this->summary->machineTraffic($campaign),
            'deliverability' => [
                'complaints' => $deliverability['complaints'],
                'hard_bounces' => $deliverability['hard_bounces'],
                'soft_bounces' => $deliverability['soft_bounces'],
                'complaint_rate' => $deliverability['complaint_rate'],
                'bounce_rate' => $deliverability['bounce_rate'],
                'complaint_level' => $deliverability['complaint_level'],
                'bounce_level' => $deliverability['bounce_level'],
            ],
            'unsubscriptions' => [
                'total' => $unsubscriptions['total'],
                'reasons' => array_map(fn (array $row): array => ['reason' => $row['reason']?->value, 'count' => $row['count']], $unsubscriptions['reasons']),
            ],
            'top_links' => $this->summary->topLinks($campaign),
            'emails' => $this->summary->funnel($campaign),
            'hourly' => $this->summary->hourly($campaign),
        ];
    }
}
