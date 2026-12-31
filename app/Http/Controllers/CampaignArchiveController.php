<?php

namespace App\Http\Controllers;

use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The public archive: the sent emails of the broadcasts that were put in it (see Campaign::$in_public_archive), newest
 * first, each on a page of its own. An email is shown personalised for nobody (see CampaignMail::forArchive()), so
 * it can be read, linked and indexed by anyone.
 */
class CampaignArchiveController extends Controller
{
    public const int PER_PAGE = 20;

    public function index(): View
    {
        $emails = CampaignEmail::query()
            ->inPublicArchive()
            ->with('campaign')
            ->orderByDesc('dispatched_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('campaigns.archive', ['emails' => $emails]);
    }

    public function show(Campaign $campaign, string $email): Response
    {
        $campaignEmail = CampaignEmail::query()
            ->inPublicArchive()
            ->with('campaign')
            ->where('campaign_id', $campaign->getKey())
            ->findOrFail($email);

        return response(CampaignMail::forArchive($campaignEmail)->browserDocument(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => CampaignMail::BROWSER_CONTENT_SECURITY_POLICY,
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ]);
    }
}
