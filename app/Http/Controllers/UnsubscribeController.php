<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The page the unsubscribe link of the campaign emails leads to. Opening the link only shows a button, so mail
 * scanners that open every link do not unsubscribe anyone; the subscriber is unsubscribed by the POST request.
 * Mail clients send the same POST for one-click unsubscribing (RFC 8058, the List-Unsubscribe-Post header), which is
 * why the route is excluded from CSRF protection: the signature of the link protects it instead.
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

            $state = 'unsubscribed';
        }

        return $this->unsubscribeView($subscriber, $state);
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

    private function unsubscribeView(Subscriber $subscriber, string $state): View
    {
        return view('subscriptions.unsubscribe', [
            'subscriber' => $subscriber,
            'state' => $state,
        ]);
    }
}
