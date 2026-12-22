<?php

use App\Actions\CheckSetupStatus;
use App\Actions\SetupToken;
use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // These tests start from an installation that has not been set up yet.
    Cache::forget(CheckSetupStatus::CACHE_KEY);
    Storage::fake('local');
});

test('on a new installation it creates the super admin and completes the setup', function () {
    $token = app(SetupToken::class)->current();

    $this->artisan('mailbat:create-admin', ['--name' => 'Kiss Anna', '--email' => 'Anna@Example.com', '--password' => 'a-strong-password'])
        ->expectsOutputToContain('anna@example.com')
        ->assertSuccessful();

    $user = User::sole();
    expect($user)
        ->name->toBe('Kiss Anna')
        ->email->toBe('anna@example.com')
        ->email_verified_at->not->toBeNull()
        ->and($user->hasRole(SystemRole::SuperAdmin->value))->toBeTrue()
        ->and(Hash::check('a-strong-password', $user->password))->toBeTrue()
        ->and(app(CheckSetupStatus::class)())->toBeTrue()
        ->and(app(SetupToken::class)->matches($token))->toBeFalse();
});

test('it asks for the details that are not given', function () {
    $this->artisan('mailbat:create-admin')
        ->expectsQuestion('Name', 'Kiss Anna')
        ->expectsQuestion('Email address', 'anna@example.com')
        ->expectsQuestion('Password', 'a-strong-password')
        ->expectsQuestion('Password again', 'a-strong-password')
        ->assertSuccessful();

    $this->assertDatabaseHas('users', ['name' => 'Kiss Anna', 'email' => 'anna@example.com']);
});

test('on an installation that is set up it adds another super admin', function () {
    $this->artisan('mailbat:create-admin', ['--name' => 'Kiss Anna', '--email' => 'anna@example.com', '--password' => 'a-strong-password']);

    $this->artisan('mailbat:create-admin', ['--name' => 'Nagy Béla', '--email' => 'bela@example.com', '--password' => 'a-strong-password'])
        ->assertSuccessful();

    expect(User::where('email', 'bela@example.com')->sole()->hasRole(SystemRole::SuperAdmin->value))->toBeTrue();
});

test('with --initial it does nothing on an installation that is set up', function () {
    User::factory()->create();

    $this->artisan('mailbat:create-admin', ['--initial' => true, '--name' => 'Kiss Anna', '--email' => 'anna@example.com', '--password' => 'a-strong-password'])
        ->assertSuccessful();

    expect(User::count())->toBe(1);
});

test('invalid details create nobody and leave the setup open', function (array $options, string $expectedError) {
    $this->artisan('mailbat:create-admin', ['--no-interaction' => true, ...$options])
        ->expectsOutputToContain($expectedError)
        ->assertFailed();

    expect(User::count())->toBe(0)
        ->and(app(CheckSetupStatus::class)())->toBeFalse();
})->with([
    'missing name' => fn () => [['--email' => 'anna@example.com', '--password' => 'a-strong-password'], __('validation.required', ['attribute' => __('setup.account.name')])],
    'invalid email address' => fn () => [['--name' => 'Kiss Anna', '--email' => 'not-an-email', '--password' => 'a-strong-password'], __('validation.email', ['attribute' => __('setup.account.email')])],
    'missing password' => fn () => [['--name' => 'Kiss Anna', '--email' => 'anna@example.com'], __('validation.required', ['attribute' => __('setup.account.password')])],
    'too short password' => fn () => [['--name' => 'Kiss Anna', '--email' => 'anna@example.com', '--password' => 'short'], __('validation.min.string', ['attribute' => __('setup.account.password'), 'min' => 8])],
]);

test('an email address that is taken is refused', function () {
    $existing = User::factory()->create(['email' => 'anna@example.com']);

    $this->artisan('mailbat:create-admin', ['--name' => 'Kiss Anna', '--email' => 'anna@example.com', '--password' => 'a-strong-password'])
        ->expectsOutputToContain(__('validation.unique', ['attribute' => __('setup.account.email')]))
        ->assertFailed();

    expect(User::sole()->is($existing))->toBeTrue();
});
