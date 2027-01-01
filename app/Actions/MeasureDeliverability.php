<?php

namespace App\Actions;

use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The spam complaint and bounce rates of a campaign, or of all the sending in a period, with the limits of the big
 * mailbox providers: Gmail and Yahoo expect bulk senders to keep the complaints under 0.3% of the emails (aim for under
 * 0.1%), and a hard bounce rate over a few percent tells them the list is not kept clean.
 *
 * The complaints and bounces are put down to the campaigns by BounceEvent::record(); they are kept only for the
 * retention set in the system settings, so the rates of old campaigns fall once their events are deleted.
 */
class MeasureDeliverability
{
    /**
     * The complaint rate, in percent, to stay under.
     */
    public const float COMPLAINT_TARGET = 0.1;

    /**
     * The complaint rate, in percent, above which Gmail and Yahoo start to filter or refuse the emails.
     */
    public const float COMPLAINT_LIMIT = 0.3;

    /**
     * The hard bounce rate, in percent, above which the list needs cleaning.
     */
    public const float BOUNCE_TARGET = 2.0;

    /**
     * The hard bounce rate, in percent, that endangers the sending reputation.
     */
    public const float BOUNCE_LIMIT = 5.0;

    /**
     * Below this many sent emails the rates are too uncertain to warn about: one complaint out of fifty is 2%.
     */
    public const int MIN_SENT_FOR_WARNING = 200;

    /**
     * @return array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}
     */
    public function forCampaign(Campaign $campaign): array
    {
        return $this->measure(
            $campaign->deliveries()->where('status', CampaignDeliveryStatus::Sent)->count(),
            BounceEvent::query()->where('campaign_id', $campaign->id),
        );
    }

    /**
     * All the emails sent since the time, and every complaint and bounce received since then: those of the
     * confirmation emails and the other emails too, which count with the providers the same way.
     *
     * @return array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}
     */
    public function since(CarbonInterface $since): array
    {
        return $this->measure(
            CampaignDelivery::query()->where('status', CampaignDeliveryStatus::Sent)->where('sent_at', '>=', $since)->count(),
            BounceEvent::query()->where('occurred_at', '>=', $since),
        );
    }

    /**
     * The campaigns among the given ones whose complaint or bounce rate is over the limit, with their rates.
     *
     * @param  iterable<Campaign>  $campaigns
     * @return list<array{campaign: Campaign, rates: array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}}>
     */
    public function overTheLimit(iterable $campaigns): array
    {
        $overTheLimit = [];

        foreach ($campaigns as $campaign) {
            $rates = $this->forCampaign($campaign);

            if ($rates['complaint_level'] === 'danger' || $rates['bounce_level'] === 'danger') {
                $overTheLimit[] = ['campaign' => $campaign, 'rates' => $rates];
            }
        }

        return $overTheLimit;
    }

    /**
     * The rate as a percentage with the precision the limits need, e.g. "0.25%".
     */
    public static function format(float $rate): string
    {
        return number_format($rate, 2, ',', ' ').'%';
    }

    /**
     * @param  Builder<BounceEvent>  $events
     * @return array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}
     */
    private function measure(int $sent, Builder $events): array
    {
        $counts = $events->groupBy('type')->selectRaw('type, count(*) as aggregate')->toBase()->pluck('aggregate', 'type');

        $complaints = (int) ($counts[BounceType::Complaint->value] ?? 0);
        $hardBounces = (int) ($counts[BounceType::Hard->value] ?? 0);
        $complaintRate = $this->rate($complaints, $sent);
        $bounceRate = $this->rate($hardBounces, $sent);

        return [
            'sent' => $sent,
            'complaints' => $complaints,
            'hard_bounces' => $hardBounces,
            'soft_bounces' => (int) ($counts[BounceType::Soft->value] ?? 0),
            'complaint_rate' => $complaintRate,
            'bounce_rate' => $bounceRate,
            'complaint_level' => $this->level($complaintRate, $sent, self::COMPLAINT_TARGET, self::COMPLAINT_LIMIT),
            'bounce_level' => $this->level($bounceRate, $sent, self::BOUNCE_TARGET, self::BOUNCE_LIMIT),
        ];
    }

    private function rate(int $part, int $sent): float
    {
        return $sent === 0 ? 0.0 : round($part / $sent * 100, 2);
    }

    /**
     * "ok" under the target, "warning" between the target and the limit, "danger" at the limit or above; "ok" while too
     * few emails went out to tell.
     */
    private function level(float $rate, int $sent, float $target, float $limit): string
    {
        return match (true) {
            $sent < self::MIN_SENT_FOR_WARNING => 'ok',
            $rate >= $limit => 'danger',
            $rate > $target => 'warning',
            default => 'ok',
        };
    }
}
