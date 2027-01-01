<?php

namespace App\Actions;

use App\Enums\MachineTrafficReason;
use App\Models\CampaignDelivery;
use App\Models\Setting;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Tells the opens and clicks of machines from those of the recipients, so the statistics, the A/B tests and the
 * segments count people (see CampaignDelivery::recordOpen() and recordClick()). Nothing is taken for a machine while
 * the filter is switched off in the system settings (Tracking tab).
 *
 * The signs, the surest first:
 * - the user agent of a known security scanner, a script or a bot, none at all, or a HEAD request;
 * - for an open, Apple's network (17.0.0.0/8): Apple Mail Privacy Protection loads the images of every email;
 * - the request came within TOO_FAST_SECONDS of the sending;
 * - for a click, another link of the same email was clicked within BURST_SECONDS (see CampaignDelivery::recordClick()).
 */
class DetectMachineTraffic
{
    /**
     * An open or a click this soon after the sending is taken for a scanner's.
     */
    public const int TOO_FAST_SECONDS = 10;

    /**
     * Clicks on different links of one email this close to each other are taken for a scanner's.
     */
    public const int BURST_SECONDS = 3;

    /**
     * The user agents of link scanners, scripts and bots. The image proxies of Gmail and Yahoo are not among them:
     * they load the images when the recipient opens the email.
     */
    private const string MACHINE_USER_AGENT_PATTERN = '/(?<!cu)bot\b|bot\/|crawler|spider|scanner|python|curl\/|wget|go-http-client|java\/|okhttp|libwww|httpclient|headless|phantomjs|barracuda|mimecast|proofpoint|symantec|forcepoint|trendmicro|sophos|fortinet|ironport|zscaler|checkpoint|safelinks|ms-office|microsoft office existence|bingpreview|linkcheck|urlscan|facebookexternalhit|slackbot|whatsapp|preview/i';

    /**
     * Apple's own network, which the images of Mail Privacy Protection are loaded from.
     */
    private const string APPLE_NETWORK = '17.0.0.0/8';

    public function forOpen(Request $request, CampaignDelivery $delivery): ?MachineTrafficReason
    {
        if (! Setting::filtersMachineTraffic()) {
            return null;
        }

        return match (true) {
            $this->hasMachineUserAgent($request) => MachineTrafficReason::UserAgent,
            IpUtils::checkIp((string) $request->ip(), self::APPLE_NETWORK) => MachineTrafficReason::ApplePrivacy,
            $this->isTooFast($delivery) => MachineTrafficReason::TooFast,
            default => null,
        };
    }

    /**
     * Why the click is a machine's, as far as the request alone tells; the bursts are found by recordClick().
     */
    public function forClick(Request $request, CampaignDelivery $delivery): ?MachineTrafficReason
    {
        if (! Setting::filtersMachineTraffic()) {
            return null;
        }

        return match (true) {
            $this->hasMachineUserAgent($request) => MachineTrafficReason::UserAgent,
            $this->isTooFast($delivery) => MachineTrafficReason::TooFast,
            default => null,
        };
    }

    private function hasMachineUserAgent(Request $request): bool
    {
        $userAgent = trim((string) $request->userAgent());

        return $request->isMethod('HEAD') || $userAgent === '' || preg_match(self::MACHINE_USER_AGENT_PATTERN, $userAgent) === 1;
    }

    private function isTooFast(CampaignDelivery $delivery): bool
    {
        return $delivery->sent_at->diffInSeconds(now(), absolute: true) < self::TOO_FAST_SECONDS
            && $delivery->sent_at->lessThanOrEqualTo(now());
    }
}
