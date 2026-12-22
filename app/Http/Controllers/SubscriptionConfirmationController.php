<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The page the double opt-in mail links to. Opening the link only shows a button: the subscription is confirmed by
 * submitting it, so mail scanners that open every link cannot confirm subscriptions on their own.
 *
 * The confirmation belongs to the membership of the list: a subscriber who already gets the mail of other lists still
 * has to confirm a double opt-in list before its campaigns reach them.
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
            $mailingList->subscribers()->updateExistingPivot($subscriber->getKey(), [
                'confirmed_at' => now(),
                'confirmed_ip_address' => $request->ip(),
            ]);

            if ($subscriber->status === SubscriberStatus::Unconfirmed) {
                $subscriber->update(['status' => SubscriberStatus::Subscribed]);
            }

            $state = 'confirmed';
        }

        return $this->confirmationView($subscriber, $mailingList, $state);
    }

    /**
     * Where the confirmation of the membership stands: invalid (bad or expired link, or no longer on the list), pending,
     * already_confirmed (or nothing to confirm) or not_confirmable (e.g. the subscriber has unsubscribed since).
     */
    private function stateOf(Request $request, Subscriber $subscriber, MailingList $mailingList): string
    {
        $membership = $request->hasValidSignature()
            ? MailingListSubscription::query()->where('mailing_list_id', $mailingList->getKey())->where('subscriber_id', $subscriber->getKey())->first()
            : null;

        return match (true) {
            is_null($membership) => 'invalid',
            ! in_array($subscriber->status, [SubscriberStatus::Unconfirmed, SubscriberStatus::Subscribed], true) => 'not_confirmable',
            is_null($membership->confirmed_at) && ($membership->requires_confirmation || $subscriber->status === SubscriberStatus::Unconfirmed) => 'pending',
            default => 'already_confirmed',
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
