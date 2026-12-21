<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The page the double opt-in mail links to. Opening the link only shows a button: the subscription is confirmed by
 * submitting it, so mail scanners that open every link cannot confirm subscriptions on their own.
 */
class SubscriptionConfirmationController extends Controller
{
    public function show(Request $request, Subscriber $subscriber, MailingList $mailingList): View
    {
        return $this->confirmationView($subscriber, $mailingList, $this->stateOf($request, $subscriber, $mailingList));
    }

    public function store(Request $request, Subscriber $subscriber, MailingList $mailingList): View
    {
        $state = $this->stateOf($request, $subscriber, $mailingList);

        if ($state === 'pending') {
            $subscriber->update(['status' => SubscriberStatus::Subscribed]);
            $mailingList->subscribers()->updateExistingPivot($subscriber->getKey(), [
                'confirmed_at' => now(),
                'confirmed_ip_address' => $request->ip(),
            ]);

            $state = 'confirmed';
        }

        return $this->confirmationView($subscriber, $mailingList, $state);
    }

    /**
     * Where the confirmation stands: invalid (bad or expired link, or no longer on the list), pending, already_confirmed
     * or not_confirmable (e.g. the subscriber has unsubscribed since).
     */
    private function stateOf(Request $request, Subscriber $subscriber, MailingList $mailingList): string
    {
        if (! $request->hasValidSignature() || ! $mailingList->subscribers()->whereKey($subscriber->getKey())->exists()) {
            return 'invalid';
        }

        return match ($subscriber->status) {
            SubscriberStatus::Unconfirmed => 'pending',
            SubscriberStatus::Subscribed => 'already_confirmed',
            default => 'not_confirmable',
        };
    }

    private function confirmationView(Subscriber $subscriber, MailingList $mailingList, string $state): View
    {
        return view('subscriptions.confirm', [
            'subscriber' => $subscriber,
            'mailingList' => $mailingList,
            'state' => $state,
        ]);
    }
}
