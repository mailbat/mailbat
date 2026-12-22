<?php

use App\Actions\CheckSetupStatus;
use App\Actions\SetupToken;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // These tests start from an installation that has not been set up yet.
    Cache::forget(CheckSetupStatus::CACHE_KEY);
    Storage::fake('local');
});

test('it prints the address of the wizard with the setup token, which stays the same', function () {
    $this->artisan('mailbat:setup-url')->assertSuccessful();
    $token = app(SetupToken::class)->current();

    $this->artisan('mailbat:setup-url')
        ->expectsOutputToContain(route('setup', ['token' => $token]))
        ->assertSuccessful();
});

test('with --regenerate the addresses printed before stop working', function () {
    $oldToken = app(SetupToken::class)->current();

    $this->artisan('mailbat:setup-url', ['--regenerate' => true])->assertSuccessful();

    expect(app(SetupToken::class)->matches($oldToken))->toBeFalse();
});

test('on an installation that is set up it prints no setup address', function () {
    User::factory()->create();

    $this->artisan('mailbat:setup-url')
        ->doesntExpectOutputToContain('token=')
        ->assertSuccessful();

    Storage::disk('local')->assertMissing(SetupToken::FILE);
});
