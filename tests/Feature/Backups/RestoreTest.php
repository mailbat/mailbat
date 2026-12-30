<?php

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // In memory, so a restore of one test does not put the whole local installation (or a parallel test) in
    // maintenance mode.
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
});

/**
 * Write a backup archive by hand, with the manifest of the running version unless it is overridden.
 *
 * @param  array<string, mixed>  $manifest
 * @param  array<string, string>  $entries
 */
function handMadeBackup(string $name, array $manifest = [], array $entries = ['database.sql' => "-- dump\n"]): string
{
    $path = Storage::disk('backups')->path($name);
    @mkdir(dirname($path), 0700, true);

    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('manifest.json', (string) json_encode([
        'format' => 1,
        'application' => 'mailbat',
        'created_at' => now()->toIso8601String(),
        'app_url' => config('app.url'),
        'app_key' => config('app.key'),
        'migrations' => ['2026_12_20_130125_create_subscribers_table'],
        'files' => 0,
        ...$manifest,
    ]));

    foreach ($entries as $entry => $contents) {
        $archive->addFromString($entry, $contents);
    }

    $archive->close();

    return $name;
}

test('a backup replaces the database and the public files, after the current data is backed up', function () {
    Storage::fake('backups');
    Storage::fake('public');
    $databaseDump = fakeDatabaseDump("-- the data of the backup\n");
    Storage::disk('public')->put('email-images/kept.png', 'from the backup');
    $this->artisan('mailbat:backup')->assertSuccessful();
    $backup = Storage::disk('backups')->files()[0];
    Storage::disk('public')->put('email-images/added-later.png', 'not in the backup');
    Storage::disk('public')->put('email-images/kept.png', 'changed later');
    $this->travel(1)->minute();

    $this->artisan('mailbat:restore', ['backup' => $backup, '--force' => true])
        ->expectsOutputToContain('The backup was restored.')
        ->assertSuccessful();

    expect($databaseDump->loadedDumps)->toBe(["-- the data of the backup\n"])
        ->and(Storage::disk('public')->allFiles())->toBe(['email-images/kept.png'])
        ->and(Storage::disk('public')->get('email-images/kept.png'))->toBe('from the backup')
        ->and(Storage::disk('backups')->files())->toHaveCount(2)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

test('nothing changes when the restore is not confirmed', function () {
    Storage::fake('backups');
    Storage::fake('public');
    $databaseDump = fakeDatabaseDump();
    $backup = handMadeBackup('mailbat-2026-12-27-023000.zip');

    $this->artisan('mailbat:restore', ['backup' => $backup])
        ->expectsConfirmation('The current database and uploaded files are replaced with those of the backup. Continue?', 'no')
        ->assertFailed();

    expect($databaseDump->loadedDumps)->toBe([])
        ->and(Storage::disk('backups')->files())->toBe([$backup]);
});

test('a backup that cannot be restored here is refused before anything changes', function (array $manifest, array $entries, string $error) {
    Storage::fake('backups');
    Storage::fake('public');
    $databaseDump = fakeDatabaseDump();
    $backup = handMadeBackup('mailbat-2026-12-27-023000.zip', $manifest, $entries);

    $this->artisan('mailbat:restore', ['backup' => $backup, '--force' => true])
        ->expectsOutputToContain($error)
        ->assertFailed();

    expect($databaseDump->loadedDumps)->toBe([])
        ->and(Storage::disk('backups')->files())->toBe([$backup]);
})->with([
    'of a newer version' => [['migrations' => ['2099_01_01_000000_create_future_table']], ['database.sql' => ''], 'newer version of Mailbat'],
    'of another layout' => [['format' => 2], ['database.sql' => ''], 'different version of Mailbat'],
    'of another application' => [['application' => 'listmonk'], ['database.sql' => ''], 'is not a Mailbat backup'],
    'without a dump' => [[], [], 'has no database dump'],
    'with a file outside its folders' => [[], ['database.sql' => '', 'files/../../../.env' => 'APP_KEY='], 'outside of its folders'],
]);

test('a file that is not a backup is refused', function () {
    Storage::fake('backups');
    Storage::disk('backups')->put('notes.zip', 'not a zip');

    $this->artisan('mailbat:restore', ['backup' => 'notes.zip', '--force' => true])
        ->expectsOutputToContain('cannot be opened as a backup')
        ->assertFailed();
});

test('the app key of a backup can be read on its own, for the installers', function () {
    Storage::fake('backups');
    $backup = handMadeBackup('mailbat-2026-12-27-023000.zip', ['app_key' => 'base64:the-old-key']);

    $this->artisan('mailbat:restore', ['backup' => $backup, '--app-key' => true])
        ->expectsOutput('base64:the-old-key')
        ->assertSuccessful();
});

test('a failed restore keeps the site in maintenance mode and tells how to go back', function () {
    Storage::fake('backups');
    Storage::fake('public');
    Exceptions::fake();
    fakeDatabaseDump(loadFailure: new RuntimeException('ERROR 1045: Access denied'));
    $backup = handMadeBackup('mailbat-2026-12-27-023000.zip');
    $this->travel(1)->minute();

    $this->artisan('mailbat:restore', ['backup' => $backup, '--force' => true])
        ->expectsOutputToContain('ERROR 1045: Access denied')
        ->expectsOutputToContain('php artisan mailbat:restore mailbat-'.now()->format('Y-m-d-His').'.zip --force')
        ->assertFailed();

    expect(app()->isDownForMaintenance())->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
});

test('a backup made with another app key is restored with a warning to set it', function () {
    Storage::fake('backups');
    Storage::fake('public');
    fakeDatabaseDump();
    $backup = handMadeBackup('mailbat-2026-12-27-023000.zip', ['app_key' => 'base64:the-old-key']);

    $this->artisan('mailbat:restore', ['backup' => $backup, '--force' => true])
        ->expectsOutputToContain('base64:the-old-key')
        ->assertSuccessful();
});
