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
    foreach (File::files($this->keyPath) as $keyFile) {
        chmod($keyFile->getPathname(), 0600);
    }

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

test('it fails when only one of the keys exists, and does not replace it', function () {
    File::put($this->keyPath.'/oauth-private.key', 'the old private key');

    $this->artisan('mailbat:oauth-keys')
        ->expectsOutputToContain('Only one of the OAuth keys exists')
        ->assertFailed();

    expect(File::get($this->keyPath.'/oauth-private.key'))->toBe('the old private key')
        ->and(File::exists($this->keyPath.'/oauth-public.key'))->toBeFalse();
});

test('it fails when a key cannot be read, and tells whose it is', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root can read every file.');
    }

    $this->artisan('mailbat:oauth-keys')->assertSuccessful();
    chmod($this->keyPath.'/oauth-private.key', 0000);

    $this->artisan('mailbat:oauth-keys')
        ->expectsOutputToContain('cannot read')
        ->expectsOutputToContain('oauth-private.key')
        ->expectsOutputToContain('which belongs to '.posix_getpwuid(posix_geteuid())['name'])
        ->expectsOutputToContain('chmod 600')
        ->assertFailed();
});
