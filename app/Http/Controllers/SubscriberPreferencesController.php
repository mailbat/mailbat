<?php

namespace App\Http\Controllers;

use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The subscriber's own preferences page, linked from the footer of the campaign emails: they choose which of their
 * lists they get mail from, correct their name, download their data (see SubscriberDataExportController) and delete
 * it. The link is signed and does not expire, so it works from any old email; a bad link gets a friendly page.
 *
 * Only the subscriber's own lists are shown (not the archived ones), so the page does not tell what other lists there
 * are. Deleting takes a second step, so a mail scanner opening the links deletes nothing.
 */
class SubscriberPreferencesController extends Controller
{
    public function show(Request $request, Subscriber $subscriber): View
    {
        if (! $request->hasValidSignature()) {
            return $this->invalid();
        }

        return view('subscriptions.preferences', [
            'state' => 'form',
            'subscriber' => $subscriber,
            'memberships' => $subscriber->choosableMemberships(),
        ]);
    }

    public function update(Request $request, Subscriber $subscriber): RedirectResponse|View
    {
        if (! $request->hasValidSignature()) {
            return $this->invalid();
        }

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'lists' => ['sometimes', 'array', 'max:100'],
            'lists.*' => ['string', 'uuid'],
        ], attributes: [
            'first_name' => __('subscription_forms.public.first_name'),
            'last_name' => __('subscription_forms.public.last_name'),
        ]);

        $subscriber->update([
            'first_name' => trim((string) ($data['first_name'] ?? '')) ?: null,
            'last_name' => trim((string) ($data['last_name'] ?? '')) ?: null,
        ]);

        $chosenListIds = $subscriber->choosableMemberships()
            ->filter(fn (MailingListSubscription $membership): bool => in_array($membership->mailingList->uuid, $data['lists'] ?? [], true))
            ->map(fn (MailingListSubscription $membership): int => $membership->mailing_list_id)
            ->values()
            ->all();

        $subscriber->choosePreferredLists($chosenListIds, $request->ip());

        return redirect()->to($subscriber->preferencesUrl())->with('preferences_saved', true);
    }

    /**
     * The second step of deleting: what it means, and the button that does it.
     */
    public function confirmDeletion(Request $request, Subscriber $subscriber): View
    {
        if (! $request->hasValidSignature()) {
            return $this->invalid();
        }

        return view('subscriptions.preferences', ['state' => 'deletion', 'subscriber' => $subscriber]);
    }

    /**
     * Erase the subscriber with everything kept about them (see SubscriberObserver), as a user of the application would.
     */
    public function destroy(Request $request, Subscriber $subscriber): View
    {
        if (! $request->hasValidSignature()) {
            return $this->invalid();
        }

        $subscriber->delete();

        return view('subscriptions.preferences', ['state' => 'deleted', 'subscriber' => $subscriber]);
    }

    private function invalid(): View
    {
        return view('subscriptions.preferences', ['state' => 'invalid']);
    }
}
