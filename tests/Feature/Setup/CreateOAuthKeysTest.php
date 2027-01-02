<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->keyPath = storage_path('framework/testing/oauth-keys-'.Str::random(8));
    File::ensureDirectoryExists($this->keyPath);
    Passport::loadKeysFrom($this->keyPath);
});

afterEach(function () {
    File::deleteDirectory($this->keyPath);
    Passport::$keyPath = null;
});

test('the keys are created once and then left alone', function () {
    $this->artisan('mailbat:oauth-keys')->assertSuccessful();

    $privateKey = File::get($this->keyPath.'/oauth-private.key');
    expect($privateKey)->toContain('PRIVATE KEY')
        ->and(File::exists($this->keyPath.'/oauth-public.key'))->toBeTrue();

    $this->artisan('mailbat:oauth-keys')->assertSuccessful();

    expect(File::get($this->keyPath.'/oauth-private.key'))->toBe($privateKey);
});

test('no files are created when the keys are in the environment', function () {
    config(['passport.private_key' => 'a key from the environment']);

    $this->artisan('mailbat:oauth-keys')->assertSuccessful();

    expect(File::exists($this->keyPath.'/oauth-private.key'))->toBeFalse();
});
