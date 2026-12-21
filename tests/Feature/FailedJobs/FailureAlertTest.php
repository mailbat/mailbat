<?php

use App\Actions\NotifyAdminsOfFailure;
use App\Mail\FailureAlertMail;
use App\Models\User;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Cache::forget(NotifyAdminsOfFailure::THROTTLE_CACHE_KEY);
    Mail::fake();
});

test('the super admins are emailed about a failure', function () {
    $admin = superAdmin();
    $other = User::factory()->create();

    app(NotifyAdminsOfFailure::class)(new RuntimeException('SMTP is down'), 'App\Jobs\SendCampaignEmail');

    Mail::assertSent(FailureAlertMail::class, fn (FailureAlertMail $mail): bool => $mail->hasTo($admin->email)
        && ! $mail->hasTo($other->email)
        && $mail->context === 'App\Jobs\SendCampaignEmail'
        && str_contains($mail->render(), 'SMTP is down'));
});

test('only one alert goes out in the throttle window', function () {
    superAdmin();

    app(NotifyAdminsOfFailure::class)(new RuntimeException('first'));
    app(NotifyAdminsOfFailure::class)(new RuntimeException('second'));

    Mail::assertSentCount(1);

    Cache::forget(NotifyAdminsOfFailure::THROTTLE_CACHE_KEY);
    app(NotifyAdminsOfFailure::class)(new RuntimeException('third'));

    Mail::assertSentCount(2);
});

test('admins who have not accepted their invitation are not emailed', function () {
    $invited = superAdmin(['invited_at' => now()]);

    app(NotifyAdminsOfFailure::class)(new RuntimeException('boom'));

    Mail::assertNotSent(FailureAlertMail::class, fn (FailureAlertMail $mail): bool => $mail->hasTo($invited->email));
});

test('a mail failure while alerting never throws', function () {
    superAdmin();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP is down too'));

    app(NotifyAdminsOfFailure::class)(new RuntimeException('boom'));

    expect(true)->toBeTrue();
});

test('a failed queue job alerts the super admins', function () {
    $admin = superAdmin();
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\Jobs\ImportSubscribers');

    Event::dispatch(new JobFailed('database', $job, new RuntimeException('boom')));

    Mail::assertSent(FailureAlertMail::class, fn (FailureAlertMail $mail): bool => $mail->hasTo($admin->email)
        && $mail->context === 'App\Jobs\ImportSubscribers');
});

test('an unhandled exception alerts the super admins', function () {
    $admin = superAdmin();

    report(new RuntimeException('unexpected'));

    Mail::assertSent(FailureAlertMail::class, fn (FailureAlertMail $mail): bool => $mail->hasTo($admin->email));
});
