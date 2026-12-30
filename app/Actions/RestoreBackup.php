<?php

namespace App\Actions;

use App\Models\EmailImage;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Puts a backup of CreateBackup back: the database is replaced with the dump, the public files with those of the
 * backup, and the migrations of a newer version than the backup's are run on it. A backup of a newer version than the
 * running one is refused, as its database would not fit the code.
 *
 * It does not touch the APP_KEY: the installers set it from the manifest before they restore (see install.sh restore).
 */
class RestoreBackup
{
    public function __construct(
        private DatabaseDump $databaseDump,
        private Migrator $migrator,
    ) {}

    /**
     * Check the backup and read its manifest.
     *
     * @return array{format: int, application: string, created_at: string, app_url: string, app_key: string, migrations: list<string>, files: int}
     *
     * @throws InvalidArgumentException when it is not a backup that can be restored here
     */
    public function manifest(string $path): array
    {
        $archive = $this->open($path);

        try {
            $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);

            if (! is_array($manifest) || ($manifest['application'] ?? null) !== 'mailbat' || ! is_array($manifest['migrations'] ?? null)) {
                throw new InvalidArgumentException("{$path} is not a Mailbat backup.");
            }

            if (($manifest['format'] ?? null) !== CreateBackup::FORMAT) {
                throw new InvalidArgumentException("{$path} was made by a different version of Mailbat, whose backups this one cannot read.");
            }

            if ($archive->locateName('database.sql') === false) {
                throw new InvalidArgumentException("{$path} has no database dump in it.");
            }

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = (string) $archive->getNameIndex($index);

                if (str_starts_with($entry, '/') || str_contains($entry, '\\') || in_array('..', explode('/', $entry), true)) {
                    throw new InvalidArgumentException("{$path} holds a file outside of its folders ({$entry}).");
                }
            }
        } finally {
            $archive->close();
        }

        $unknownMigrations = array_diff($manifest['migrations'], $this->knownMigrations());

        if ($unknownMigrations !== []) {
            throw new InvalidArgumentException('The backup was made by a newer version of Mailbat (it has migrations this version does not know, e.g. '.reset($unknownMigrations).'). Update Mailbat first, then restore it.');
        }

        /** @var array{format: int, application: string, created_at: string, app_url: string, app_key: string, migrations: list<string>, files: int} $manifest */
        return $manifest;
    }

    /**
     * Restore the backup. The application must not use the database meanwhile (maintenance mode, the queue worker
     * stopped), and the backup must have passed manifest().
     */
    public function __invoke(string $path): void
    {
        $workDirectory = storage_path('framework/restore-'.Str::random(8));
        File::ensureDirectoryExists($workDirectory, 0700);

        try {
            $archive = $this->open($path);

            if (! $archive->extractTo($workDirectory)) {
                $archive->close();

                throw new RuntimeException("{$path} could not be unpacked.");
            }

            $archive->close();

            $this->databaseDump->load($workDirectory.'/database.sql');
            $this->replacePublicFiles($workDirectory.'/files');

            Artisan::call('migrate', ['--force' => true]);
        } finally {
            File::deleteDirectory($workDirectory);
        }
    }

    private function replacePublicFiles(string $backupFiles): void
    {
        $publicRoot = Storage::disk(EmailImage::DISK)->path('');

        File::ensureDirectoryExists($publicRoot);
        File::cleanDirectory($publicRoot);

        if (is_dir($backupFiles) && ! File::copyDirectory($backupFiles, $publicRoot)) {
            throw new RuntimeException('The files of the backup could not be copied to '.$publicRoot);
        }
    }

    private function open(string $path): ZipArchive
    {
        $archive = new ZipArchive;

        if (! is_file($path) || $archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException("{$path} cannot be opened as a backup.");
        }

        return $archive;
    }

    /**
     * The names of the migrations of the running version.
     *
     * @return list<string>
     */
    private function knownMigrations(): array
    {
        $files = $this->migrator->getMigrationFiles([database_path('migrations'), ...$this->migrator->paths()]);

        return array_map(strval(...), array_keys($files));
    }
}
