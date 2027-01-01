<?php

use App\Actions\OffsiteStorage;
use App\Enums\Permission;
use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('backups');
    Storage::fake('public');
    fakeDatabaseDump();
});

/**
 * Fill in the S3-compatible storage of the settings and switch the offsite copy on or off.
 */
function configureOffsiteStorage(bool $copiesBackups = true): void
{
    Setting::setValue('storage.s3_bucket', 'mailbat-backups');
    Setting::setValue('storage.s3_access_key', 'AKIAEXAMPLE');
    Setting::setValue('storage.s3_secret_key', 'secret', encrypted: true);
    Setting::setValue('backups.offsite', $copiesBackups ? 'enabled' : 'disabled');
}

test('every backup is copied to the offsite storage, where only the newest ones are kept', function () {
    configureOffsiteStorage();
    Setting::setValue('backups.offsite_keep', 2);
    $offsite = OffsiteStorage::fake();
    $offsite->put('backups/mailbat-2026-12-01-023000.zip', 'old');
    $offsite->put('backups/mailbat-2026-12-02-023000.zip', 'older but kept');
    $offsite->put('backups/notes.txt', 'not a backup');
    $this->travelTo('2026-12-28 02:30:00');

    $this->artisan('mailbat:backup')
        ->expectsOutputToContain('Backup copied to the offsite storage.')
        ->assertSuccessful();

    expect($offsite->files('backups'))->toBe(['backups/mailbat-2026-12-02-023000.zip', 'backups/mailbat-2026-12-28-023000.zip', 'backups/notes.txt'])
        ->and($offsite->get('backups/mailbat-2026-12-28-023000.zip'))->toBe(Storage::disk('backups')->get('mailbat-2026-12-28-023000.zip'))
        ->and(OffsiteStorage::lastUpload())->toBe(['uploaded_at' => now()->toIso8601String(), 'name' => 'mailbat-2026-12-28-023000.zip', 'error' => null]);
});

test('nothing is copied while the offsite copy is off or the storage is not filled in', function (Closure $configure) {
    $configure();
    $offsite = OffsiteStorage::fake();

    $this->artisan('mailbat:backup')->assertSuccessful();

    expect($offsite->allFiles())->toBe([])
        ->and(OffsiteStorage::lastUpload())->toBeNull();
})->with([
    'switched off' => fn () => fn () => configureOffsiteStorage(copiesBackups: false),
    'no secret key' => fn () => function () {
        configureOffsiteStorage();
        Setting::forget('storage.s3_secret_key');
    },
]);

test('a failed copy is reported and remembered, but the backup on the server stays', function () {
    Exceptions::fake();
    configureOffsiteStorage();
    $failingDisk = Mockery::mock(Filesystem::class);
    $failingDisk->shouldReceive('writeStream')->andThrow(new RuntimeException('Access Denied'));
    app()->instance(OffsiteStorage::FAKE_BINDING, $failingDisk);

    $this->artisan('mailbat:backup')
        ->expectsOutputToContain('Access Denied')
        ->assertSuccessful();

    expect(Storage::disk('backups')->files())->toHaveCount(1)
        ->and(OffsiteStorage::lastUpload()['error'])->toBe('Access Denied');
    Exceptions::assertReported(RuntimeException::class);

    $this->actingAs(superAdmin());
    Livewire::test('pages::system-settings.index-page', ['group' => 'backups'])
        ->assertSeeHtml('data-test="offsite-error"')
        ->assertSee('Access Denied');
});

test('the backups tab warns while the backups are only on the server', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'backups'])
        ->assertSeeHtml('data-test="offsite-warning"')
        ->assertDontSeeHtml('data-test="offsite-card"');

    configureOffsiteStorage();
    OffsiteStorage::fake();
    $this->artisan('mailbat:backup');

    Livewire::test('pages::system-settings.index-page', ['group' => 'backups'])
        ->assertDontSeeHtml('data-test="offsite-warning"')
        ->assertSeeHtml('data-test="offsite-last-upload"');
});

test('the connection to the storage can be tried', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'storage'])
        ->call('checkOffsiteStorage')
        ->assertDispatched('toast', variant: 'danger', text: __('system_settings.offsite.check_failed', ['error' => __('system_settings.offsite.not_configured')]));

    configureOffsiteStorage();
    $offsite = OffsiteStorage::fake();

    Livewire::test('pages::system-settings.index-page', ['group' => 'storage'])
        ->call('checkOffsiteStorage')
        ->assertDispatched('toast', variant: 'success');

    expect($offsite->allFiles())->toBe([]);
});

test('only those who may update the settings can try the connection', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));

    Livewire::test('pages::system-settings.index-page', ['group' => 'storage'])
        ->assertDontSeeHtml('data-test="check-storage"')
        ->call('checkOffsiteStorage')
        ->assertForbidden();
});

test('the storage settings are validated', function (string $key, string $value) {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'storage'])
        ->set("values.storage.{$key}", $value)
        ->call('save')
        ->assertHasErrors("values.storage.{$key}");
})->with([
    'a bucket name with capitals' => ['s3_bucket', 'My_Bucket'],
    'a folder going up' => ['s3_prefix', 'mailbat/../other'],
    'an endpoint that is no address' => ['s3_endpoint', 'minio'],
]);

test('the secret key is stored encrypted and not sent back', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'storage'])
        ->set('values.storage.s3_bucket', 'mailbat-backups')
        ->set('values.storage.s3_secret_key', 'very-secret-key')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('values.storage.s3_secret_key', '')
        ->assertDontSee('very-secret-key');

    expect(Setting::getValue('storage.s3_secret_key'))->toBe('very-secret-key')
        ->and(DB::table('settings')->where('group', 'storage')->where('key', 's3_secret_key')->value('value'))->not->toContain('very-secret-key');
});
