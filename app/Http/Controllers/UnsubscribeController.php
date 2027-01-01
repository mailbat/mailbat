<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Enums\UnsubscribeReason;
use App\Models\CampaignEmail;
use App\Models\Subscriber;
use App\Models\Unsubscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The page the unsubscribe link of the campaign emails leads to. Opening the link only shows a button, so mail
 * scanners that open every link do not unsubscribe anyone; the subscriber is unsubscribed by the POST request.
 * Mail clients send the same POST for one-click unsubscribing (RFC 8058, the List-Unsubscribe-Post header), which is
 * why the route is excluded from CSRF protection: the signature of the link protects it instead.
 *
 * The link of a campaign email carries the email (see Subscriber::unsubscribeUrl()), so the unsubscription is
 * recorded for the campaign statistics (see Unsubscription). After unsubscribing, the page asks why; answering is
 * optional.
 */
class UnsubscribeController extends Controller
{
    public function show(Request $request, Subscriber $subscriber): View
    {
        return $this->unsubscribeView($subscriber, $this->stateOf($request, $subscriber));
    }

    public function store(Request $request, Subscriber $subscriber): View
    {
        $state = $this->stateOf($request, $subscriber);

        if ($state === 'pending') {
            $subscriber->unsubscribe();
            Unsubscription::record($subscriber, $this->campaignEmailOf($request));

            $state = 'unsubscribed';
        }

        return $this->unsubscribeView($subscriber, $state);
    }

    /**
     * Record the reason the subscriber gave for their latest unsubscription.
     */
    public function reason(Request $request, Subscriber $subscriber): View
    {
        if (! $request->hasValidSignature()) {
            return $this->unsubscribeView($subscriber, 'invalid');
        }

        $data = $request->validate(['reason' => ['required', Rule::enum(UnsubscribeReason::class)]]);

        Unsubscription::awaitingReasonOf($subscriber)?->update(['reason' => $data['reason']]);

        return $this->unsubscribeView($subscriber, 'reason_given');
    }

    /**
     * Where the unsubscription stands: invalid (bad link), pending or already_unsubscribed.
     */
    private function stateOf(Request $request, Subscriber $subscriber): string
    {
        if (! $request->hasValidSignature()) {
            return 'invalid';
        }

        return in_array($subscriber->status, [SubscriberStatus::Subscribed, SubscriberStatus::Unconfirmed], true)
            ? 'pending'
            : 'already_unsubscribed';
    }

    /**
     * The campaign email the (signed) link came from, if it carries one that still exists.
     */
    private function campaignEmailOf(Request $request): ?CampaignEmail
    {
        $emailId = $request->query('email');

        return is_string($emailId) && ctype_digit($emailId) ? CampaignEmail::query()->find((int) $emailId) : null;
    }

    private function unsubscribeView(Subscriber $subscriber, string $state): View
    {
        return view('subscriptions.unsubscribe', [
            'subscriber' => $subscriber,
            'state' => $state,
            'reasonUrl' => $state === 'unsubscribed' ? URL::signedRoute('subscriptions.unsubscribe.reason', ['subscriber' => $subscriber]) : null,
        ]);
    }
}
