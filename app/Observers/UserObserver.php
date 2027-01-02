<?php

namespace App\Observers;

use App\Actions\ConnectedAiApps;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ends a deleted user's sessions at once, so they are signed out on every device, and takes the access of the AI apps
 * of a user away when they are deleted or their password changes.
 */
class UserObserver
{
    /**
     * Handle the User "updated" event.
     */
    public function updated(User $user): void
    {
        if ($user->wasChanged('password')) {
            app(ConnectedAiApps::class)->revokeAll($user);
        }
    }

    /**
     * Handle the User "deleted" event.
     */
    public function deleted(User $user): void
    {
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();

        app(ConnectedAiApps::class)->revokeAll($user);
    }
}
