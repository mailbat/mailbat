<?php

use App\Actions\DatabaseDump;
use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * The entries of a backup archive, with their contents.
 *
 * @return array<string, string>
 */
function backupEntries(string $path): array
{
    $archive = new ZipArchive;
    $archive->open($path);

    $entries = [];

    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = (string) $archive->getNameIndex($index);
        $entries[$name] = (string) $archive->getFromName($name);
    }

    $archive->close();

    return $entries;
}

function scheduledBackup(): Event
{
    return collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'mailbat:backup'));
}

test('a backup holds the database, the public files and the app key, readable only by its owner', function () {
    Storage::fake('backups');
    Storage::fake('public');
    $this->travelTo('2026-12-28 02:30:00');
    fakeDatabaseDump("CREATE TABLE `subscribers` (...);\n");
    Storage::disk('public')->put('email-images/header.png', 'png bytes');
    Storage::disk('public')->put('branding/logo.svg', '<svg/>');

    $this->artisan('mailbat:backup')->assertSuccessful();

    expect(Storage::disk('backups')->files())->toBe(['mailbat-2026-12-28-023000.zip']);
    $path = Storage::disk('backups')->path('mailbat-2026-12-28-023000.zip');
    $entries = backupEntries($path);
    expect(array_keys($entries))->toEqualCanonicalizing(['manifest.json', 'database.sql', 'files/email-images/header.png', 'files/branding/logo.svg'])
        ->and($entries['database.sql'])->toBe("CREATE TABLE `subscribers` (...);\n")
        ->and($entries['files/email-images/header.png'])->toBe('png bytes')
        ->and(json_decode($entries['manifest.json'], true))->toMatchArray([
            'format' => 1,
            'application' => 'mailbat',
            'app_url' => config('app.url'),
            'app_key' => config('app.key'),
            'files' => 2,
        ])
        ->and(json_decode($entries['manifest.json'], true)['migrations'])->toContain('2026_12_20_141647_create_campaign_deliveries_table')
        ->and(fileperms($path) & 0777)->toBe(0600);
});

test('only the newest backups are kept, and other files of the folder are left alone', function () {
    Storage::fake('backups');
    Storage::fake('public');
    fakeDatabaseDump();
    Setting::setValue(SettingField::BackupsKeep->value, 2);
    foreach (['mailbat-2026-12-25-023000.zip' => 3, 'mailbat-2026-12-26-023000.zip' => 2, 'mysql-20261201-101010.sql' => 30] as $name => $daysAgo) {
        Storage::disk('backups')->put($name, 'old');
        touch(Storage::disk('backups')->path($name), now()->subDays($daysAgo)->getTimestamp());
    }

    $this->artisan('mailbat:backup')->assertSuccessful();

    expect(Storage::disk('backups')->files())->toEqualCanonicalizing([
        'mailbat-2026-12-26-023000.zip',
        'mailbat-'.now()->format('Y-m-d-His').'.zip',
        'mysql-20261201-101010.sql',
    ]);
});

test('a failed backup leaves no file behind and alerts the admins', function () {
    Storage::fake('backups');
    Storage::fake('public');
    Exceptions::fake();
    app()->instance(DatabaseDump::class, new class extends DatabaseDump
    {
        public function create(string $path): void
        {
            file_put_contents($path, '-- half a dump');

            throw new RuntimeException('Access denied for user mailbat');
        }
    });

    $this->artisan('mailbat:backup')
        ->expectsOutputToContain('Access denied for user mailbat')
        ->assertFailed();

    expect(Storage::disk('backups')->allFiles())->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Access denied for user mailbat');
});

test('the backup runs every night unless the daily backup is switched off', function () {
    $backup = scheduledBackup();

    expect($backup->expression)->toBe('30 2 * * *')
        ->and($backup->filtersPass(app()))->toBeTrue();

    Setting::setValue(SettingField::BackupsDaily->value, 'disabled');

    expect($backup->filtersPass(app()))->toBeFalse();
});

test('the backups tab lists the backups on the server, newest first', function () {
    Storage::fake('backups');
    $this->actingAs(superAdmin());
    Storage::disk('backups')->put('mailbat-2026-12-26-023000.zip', str_repeat('x', 2048));
    Storage::disk('backups')->put('mailbat-2026-12-27-023000.zip', 'x');
    touch(Storage::disk('backups')->path('mailbat-2026-12-26-023000.zip'), now()->subDays(2)->getTimestamp());
    touch(Storage::disk('backups')->path('mailbat-2026-12-27-023000.zip'), now()->subDay()->getTimestamp());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'backups')
        ->assertSeeInOrder(['mailbat-2026-12-27-023000.zip', 'mailbat-2026-12-26-023000.zip'])
        ->assertSee('2.0 KB');
});

test('the backups tab says when there is no backup yet', function () {
    Storage::fake('backups');
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'backups')
        ->assertSee(__('system_settings.backups.empty'));
});
