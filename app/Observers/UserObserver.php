<?php

namespace App\Observers;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ends a deleted user's sessions at once, so they are signed out on every device.
 */
class UserObserver
{
    /**
     * Handle the User "deleted" event.
     */
    public function deleted(User $user): void
    {
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
    }
}
