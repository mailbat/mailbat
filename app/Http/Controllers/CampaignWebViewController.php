<?php

namespace App\Http\Controllers;

use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The link at the top of the campaign emails leads here: the email of the recipient, as it is now, shown in the browser.
 * It is tracked like the sent one (see CampaignMail::inBrowser()). The link is signed, as the page shows the
 * recipient's personal data; it is not indexed, and the browser sends it on to no other site.
 *
 * The page is the email itself, so its Content Security Policy is the one of a mail client: no scripts, no forms and no
 * frames, while images, styles and fonts may come from anywhere, as in the inbox.
 */
class CampaignWebViewController extends Controller
{
    private const string CONTENT_SECURITY_POLICY = "default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; "
        ."font-src * data:; media-src *; form-action 'none'; base-uri 'none'; frame-ancestors 'none'";

    public function __invoke(Request $request, string $recipient, string $email): Response
    {
        abort_unless($request->hasValidSignature(), 403);

        $campaignRecipient = CampaignRecipient::query()->with('subscriber')->findOrFail($recipient);
        $campaignEmail = CampaignEmail::query()
            ->with('campaign')
            ->where('campaign_id', $campaignRecipient->campaign_id)
            ->findOrFail($email);

        return response(CampaignMail::inBrowser($campaignEmail, $campaignRecipient)->browserDocument(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
