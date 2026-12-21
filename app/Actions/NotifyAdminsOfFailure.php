<?php

namespace App\Actions;

use App\Enums\SystemRole;
use App\Mail\FailureAlertMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the super admins about a failed queue job or an unhandled exception. At most one email goes out per
 * THROTTLE_IN_MINUTES minutes, so a broken SMTP server or a failing batch does not flood their inbox; the failed jobs
 * page keeps the full list.
 *
 * It never throws: it runs while another failure is being reported, and a broken mail setup is the likeliest reason
 * for the failure itself.
 */
class NotifyAdminsOfFailure
{
    public const int THROTTLE_IN_MINUTES = 60;

    public const string THROTTLE_CACHE_KEY = 'failure-alert.sent';

    /**
     * @param  string|null  $context  What failed, e.g. the name of the job.
     */
    public function __invoke(Throwable $exception, ?string $context = null): void
    {
        try {
            $recipients = User::query()
                ->role(SystemRole::SuperAdmin->value)
                ->get()
                ->reject(fn (User $user): bool => $user->hasPendingInvitation());

            if ($recipients->isEmpty() || ! Cache::add(self::THROTTLE_CACHE_KEY, true, now()->addMinutes(self::THROTTLE_IN_MINUTES))) {
                return;
            }

            Mail::to($recipients->all())->send(new FailureAlertMail($exception, $context));
        } catch (Throwable $alertFailure) {
            Log::warning('The failure alert could not be sent: '.$alertFailure->getMessage());
        }
    }
}
