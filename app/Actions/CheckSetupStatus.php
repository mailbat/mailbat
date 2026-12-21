<?php

namespace App\Actions;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Tells whether the first-run setup wizard has been completed. An installation that already has a user counts as set
 * up, so the wizard can never be used to take over an existing one.
 *
 * Only the positive answer is cached: once the setup is done it stays done, and the check then costs no query.
 */
class CheckSetupStatus
{
    /**
     * The setting that stores when the wizard was completed.
     */
    public const string COMPLETED_SETTING = 'setup.completed_at';

    public const string CACHE_KEY = 'setup.completed';

    public function __invoke(): bool
    {
        try {
            if (Cache::get(self::CACHE_KEY)) {
                return true;
            }

            $isCompleted = Setting::hasValue(self::COMPLETED_SETTING) || User::query()->exists();

            if ($isCompleted) {
                Cache::forever(self::CACHE_KEY, true);
            }

            return $isCompleted;
        } catch (QueryException $exception) {
            // The tables do not exist yet (the migrations have not run): the setup is certainly not done.
            report($exception);

            return false;
        }
    }
}
