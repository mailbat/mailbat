<?php

namespace App\Http\Controllers;

use App\Enums\CampaignDeliveryStatus;
use App\Models\CampaignDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The links of the campaign emails lead here: the click is recorded, then the reader is sent on to the original
 * address. The address is part of the signed link, so the route cannot be used to redirect anywhere else.
 */
class CampaignClickTrackingController extends Controller
{
    public function __invoke(Request $request, string $recipient, string $email): RedirectResponse
    {
        $url = (string) $request->query('url');

        abort_unless($request->hasValidSignature() && preg_match('~^https?://~i', $url), 403);

        CampaignDelivery::query()
            ->where('campaign_recipient_id', $recipient)
            ->where('campaign_email_id', $email)
            ->where('status', CampaignDeliveryStatus::Sent)
            ->first()
            ?->recordClick($url);

        return redirect()->away($url);
    }
}
