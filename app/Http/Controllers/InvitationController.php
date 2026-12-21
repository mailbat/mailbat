<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * The page the invitation mail links to, where the invited user sets their password and is signed in. The link is
 * signed and carries the time of the invitation, so only the last invitation's link works, and only until it expires.
 */
class InvitationController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request, User $user): View
    {
        return view('invitations.accept', ['user' => $user, 'isValid' => $this->isValidInvitation($request, $user)]);
    }

    public function store(Request $request, User $user): RedirectResponse|View
    {
        if (! $this->isValidInvitation($request, $user)) {
            return view('invitations.accept', ['user' => $user, 'isValid' => false]);
        }

        $validated = $request->validate(['password' => $this->passwordRules()]);

        $user->acceptInvitation($validated['password']);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', __('invitations.accepted'));
    }

    private function isValidInvitation(Request $request, User $user): bool
    {
        return $request->hasValidSignature()
            && $user->hasPendingInvitation()
            && (int) $request->query('sent') === $user->invited_at?->timestamp;
    }
}
