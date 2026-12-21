<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Mail\UserInvitationMail;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

/**
 * A user invited a moment ago, with the link of their invitation.
 *
 * @return array{0: User, 1: string}
 */
function invitedUser(): array
{
    $user = User::factory()->unverified()->create(['name' => 'Kiss Anna', 'email' => 'anna@example.com']);
    $user->sendInvitation('Admin');

    return [$user->refresh(), UserInvitationMail::invitationUrl($user)];
}

test('inviting needs the create permission', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView));

    $this->get(route('users.invite'))->assertForbidden();
    $this->get(route('users.index'))->assertDontSee(route('users.invite'));

    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersCreate));
    $this->get(route('users.index'))->assertSee(route('users.invite'));
    $this->get(route('users.invite'))->assertOk();
});

test('an invited user is created with the chosen roles and gets the invitation', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersCreate));
    Role::create(['name' => 'Szerkesztő']);

    Livewire::test('pages::users.invite-page')
        ->set('name', '  Kiss Anna ')
        ->set('email', 'Anna@Example.com')
        ->set('selectedRoles', ['Szerkesztő'])
        ->call('invite')
        ->assertHasNoErrors()
        ->assertRedirect(route('users.index'));

    $user = User::query()->where('email', 'anna@example.com')->sole();
    expect($user)
        ->name->toBe('Kiss Anna')
        ->email_verified_at->toBeNull()
        ->invited_at->not->toBeNull()
        ->and($user->hasPendingInvitation())->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['Szerkesztő']);

    Mail::assertQueued(UserInvitationMail::class, fn (UserInvitationMail $mail): bool => $mail->hasTo('anna@example.com')
        && $mail->user->is($user)
        && str_contains($mail->render(), e(UserInvitationMail::invitationUrl($user))));
});

test('the invitation form is validated', function () {
    $this->actingAs(superAdmin());
    User::factory()->create(['email' => 'taken@example.com']);

    Livewire::test('pages::users.invite-page')
        ->set('name', '')
        ->set('email', 'TAKEN@example.com')
        ->set('selectedRoles', ['no-such-role'])
        ->call('invite')
        ->assertHasErrors(['name' => 'required', 'email' => 'unique', 'selectedRoles.0' => 'exists']);

    Mail::assertNothingQueued();
});

test('only super admins may invite a super admin', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersCreate));

    Livewire::test('pages::users.invite-page')
        ->set('name', 'Kiss Anna')
        ->set('email', 'anna@example.com')
        ->set('selectedRoles', [SystemRole::SuperAdmin->value])
        ->call('invite')
        ->assertHasErrors('selectedRoles');

    expect(User::query()->where('email', 'anna@example.com')->exists())->toBeFalse();

    $this->actingAs(superAdmin());

    Livewire::test('pages::users.invite-page')
        ->set('name', 'Kiss Anna')
        ->set('email', 'anna@example.com')
        ->set('selectedRoles', [SystemRole::SuperAdmin->value])
        ->call('invite')
        ->assertHasNoErrors();

    expect(User::query()->where('email', 'anna@example.com')->sole()->hasRole(SystemRole::SuperAdmin->value))->toBeTrue();
});

test('the invited user sets a password through the link and is signed in', function () {
    [$user, $invitationUrl] = invitedUser();

    $this->get($invitationUrl)->assertOk()->assertSee(__('invitations.page.description', ['email' => 'anna@example.com']));

    $this->post($invitationUrl, ['password' => 'new-Password-123', 'password_confirmation' => 'new-Password-123'])
        ->assertRedirect(route('dashboard'));

    $user->refresh();
    expect(Auth::id())->toBe($user->id)
        ->and(Hash::check('new-Password-123', $user->password))->toBeTrue()
        ->and($user->hasPendingInvitation())->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeTrue();

    // The link works once.
    Auth::logout();
    $this->get($invitationUrl)->assertOk()->assertSee(__('invitations.page.invalid_heading'));
});

test('the password has to be confirmed', function () {
    [$user, $invitationUrl] = invitedUser();

    $this->from($invitationUrl)
        ->post($invitationUrl, ['password' => 'new-Password-123', 'password_confirmation' => 'other'])
        ->assertSessionHasErrors('password');

    expect($user->refresh()->hasPendingInvitation())->toBeTrue()
        ->and(Auth::check())->toBeFalse();
});

test('a tampered, expired or replaced link sets no password', function (Closure $makeUrl) {
    [$user, $invitationUrl] = invitedUser();
    $url = $makeUrl($user, $invitationUrl);

    $this->get($url)->assertOk()->assertSee(__('invitations.page.invalid_heading'));
    $this->post($url, ['password' => 'new-Password-123', 'password_confirmation' => 'new-Password-123'])
        ->assertOk()
        ->assertSee(__('invitations.page.invalid_heading'));

    expect($user->refresh()->hasPendingInvitation())->toBeTrue()
        ->and(Auth::check())->toBeFalse();
})->with([
    'another user' => [fn (User $user, string $url) => str_replace('/invitations/'.$user->id, '/invitations/'.User::factory()->create()->id, $url)],
    'expired' => [function (User $user, string $url) {
        test()->travel(UserInvitationMail::LINK_LIFETIME_IN_DAYS + 1)->days();

        return $url;
    }],
    'replaced by a new invitation' => [function (User $user, string $url) {
        test()->travel(1)->minutes();
        $user->sendInvitation('Admin');

        return $url;
    }],
]);

test('a pending invitation can be sent again from the list, which replaces the old link', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersCreate));
    [$user, $oldUrl] = invitedUser();
    $this->travel(2)->minutes();

    Livewire::test('pages::users.index-page')
        ->assertSee(__('invitations.status.invited'))
        ->call('resendInvitation', $user->id)
        ->assertHasNoErrors();

    $user->refresh();
    Mail::assertQueued(UserInvitationMail::class, 2);
    expect(UserInvitationMail::invitationUrl($user))->not->toBe($oldUrl);

    Auth::logout();
    $this->get($oldUrl)->assertSee(__('invitations.page.invalid_heading'));
    $this->get(UserInvitationMail::invitationUrl($user))->assertSee(__('invitations.page.description', ['email' => 'anna@example.com']));
});

test('the list shows expired invitations, and resending needs the create permission', function () {
    [$user] = invitedUser();
    $this->travel(UserInvitationMail::LINK_LIFETIME_IN_DAYS + 1)->days();
    $this->actingAs(userWithPermissions(Permission::UsersView));

    Livewire::test('pages::users.index-page')
        ->assertSee(__('invitations.status.expired'))
        ->assertDontSeeHtml('data-test="resend-invitation"')
        ->call('resendInvitation', $user->id)
        ->assertForbidden();

    Mail::assertQueued(UserInvitationMail::class, 1);
});

test('a user who accepted cannot be sent an invitation again', function () {
    $this->actingAs(superAdmin());
    $user = User::factory()->create();

    Livewire::test('pages::users.index-page')->call('resendInvitation', $user->id);

    Mail::assertNothingQueued();
    expect($user->refresh()->invited_at)->toBeNull();
});
