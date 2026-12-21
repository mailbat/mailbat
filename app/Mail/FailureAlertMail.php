<?php

namespace App\Mail;

use App\Actions\NotifyAdminsOfFailure;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use Throwable;

/**
 * Warns the super admins that a queue job failed or the application threw an unhandled exception. Sent right away
 * instead of through the queue, which may be the thing that is broken.
 */
class FailureAlertMail extends Mailable
{
    public function __construct(public Throwable $exception, public ?string $context = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('failed_jobs.mail.subject', ['site' => config('app.name')]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.failure-alert',
            with: [
                'site' => config('app.name'),
                'context' => $this->context,
                'exceptionClass' => $this->exception::class,
                'exceptionMessage' => Str::limit($this->exception->getMessage(), 500),
                'failedJobsUrl' => route('failed-jobs.index'),
                'throttleInMinutes' => NotifyAdminsOfFailure::THROTTLE_IN_MINUTES,
            ],
        );
    }
}
