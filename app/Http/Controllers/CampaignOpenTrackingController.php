<?php

namespace App\Http\Controllers;

use App\Actions\DetectMachineTraffic;
use App\Enums\CampaignDeliveryStatus;
use App\Models\CampaignDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The tracking pixel of the campaign emails: an invisible image whose loading tells that the email was opened.
 * Nothing is recorded while the tracking is off for the campaign or in the system settings. The loads of machines
 * (Apple Mail Privacy Protection, scanners) are only counted apart (see DetectMachineTraffic). It always answers with the image, so a bad or old link never shows a broken picture in the email.
 */
class CampaignOpenTrackingController extends Controller
{
    /**
     * A transparent 1×1 GIF.
     */
    private const string PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function __invoke(Request $request, string $recipient, string $email, DetectMachineTraffic $detectMachineTraffic): Response
    {
        if ($request->hasValidSignature()) {
            $delivery = CampaignDelivery::query()
                ->with('campaign')
                ->where('campaign_recipient_id', $recipient)
                ->where('campaign_email_id', $email)
                ->where('status', CampaignDeliveryStatus::Sent)
                ->first();

            // Emails sent before the tracking was switched off still carry the image: nothing is recorded for them.
            if ($delivery?->campaign->tracksOpensNow()) {
                $delivery->recordOpen($detectMachineTraffic->forOpen($request, $delivery));
            }
        }

        return response(base64_decode(self::PIXEL), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
}
