<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Invites a new colleague: the link leads to the page where they set their password. Queued, and only dispatched once
 * the surrounding database transaction (if any) has been committed.
 */
class UserInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * How long the invitation link works.
     */
    public const int LINK_LIFETIME_IN_DAYS = 7;

    public function __construct(public User $user, public string $invitedBy)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('invitations.mail.subject', ['site' => config('app.name')]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.user-invitation',
            with: [
                'invitationUrl' => self::invitationUrl($this->user),
                'linkLifetimeInDays' => self::LINK_LIFETIME_IN_DAYS,
                'site' => config('app.name'),
            ],
        );
    }

    /**
     * The signed link of the user's last invitation. It carries the time the invitation was sent, so sending a new
     * one makes the earlier links stop working; it expires after LINK_LIFETIME_IN_DAYS days.
     */
    public static function invitationUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'invitations.show',
            ($user->invited_at ?? now())->copy()->addDays(self::LINK_LIFETIME_IN_DAYS),
            ['user' => $user->id, 'sent' => $user->invited_at?->timestamp ?? 0],
        );
    }
}
