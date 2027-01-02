<?php

namespace App\Models;

use App\Enums\SystemRole;
use App\Mail\UserInvitationMail;
use App\Observers\UserObserver;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $locale the interface language the user chose (see Locale); null: the application's default
 * @property Carbon|null $invited_at when the last invitation was sent; null for users who were not invited
 * @property Carbon|null $invitation_accepted_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** The OAuth access tokens of the AI apps (Claude, ChatGPT) the user connected to the MCP server. */
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    use HasRoles;

    /**
     * The guard of the user's roles and permissions. The AI apps sign in through the "api" guard (Passport), and
     * without this the permission checks would look for permissions of that guard, which do not exist.
     */
    public function guardName(): string
    {
        return 'web';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'invited_at' => 'datetime',
            'invitation_accepted_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Whether the user was invited and has not set a password yet.
     */
    public function hasPendingInvitation(): bool
    {
        return ! is_null($this->invited_at) && is_null($this->invitation_accepted_at);
    }

    /**
     * Whether the link of the last invitation no longer works.
     */
    public function invitationHasExpired(): bool
    {
        return $this->hasPendingInvitation()
            && $this->invited_at->copy()->addDays(UserInvitationMail::LINK_LIFETIME_IN_DAYS)->isPast();
    }

    /**
     * Send (again) the invitation: a new link, which makes the links of the earlier invitations stop working.
     */
    public function sendInvitation(string $invitedBy): void
    {
        $this->forceFill(['invited_at' => now()])->save();

        Mail::to($this->email)->send(new UserInvitationMail($this, $invitedBy));
    }

    /**
     * Accept the invitation: the password is set, and the address counts as verified, as the link reached it.
     */
    public function acceptInvitation(string $password): void
    {
        $this->forceFill([
            'password' => $password,
            'invitation_accepted_at' => now(),
            'email_verified_at' => $this->email_verified_at ?? now(),
        ])->save();
    }

    /**
     * Whether nobody else has the super admin role: without them nobody could manage the application any more.
     */
    public function isLastSuperAdmin(): bool
    {
        $superAdmin = SystemRole::SuperAdmin->value;

        return $this->hasRole($superAdmin) && self::role($superAdmin)->whereKeyNot($this->getKey())->doesntExist();
    }

    /**
     * Why the given user may not delete this one, or null when they may (the permission is checked separately).
     */
    public function deletionBlockedReasonFor(User $deleter): ?string
    {
        return match (true) {
            $this->is($deleter) => Lang::string('users.delete.blocked.self'),
            $this->isLastSuperAdmin() => Lang::string('users.delete.blocked.last_super_admin'),
            $this->hasRole(SystemRole::SuperAdmin->value) && ! $deleter->hasRole(SystemRole::SuperAdmin->value) => Lang::string('users.delete.blocked.super_admin_only'),
            default => null,
        };
    }

    // helper

    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
