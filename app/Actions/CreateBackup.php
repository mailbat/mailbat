<?php

namespace App\Actions;

use App\Models\EmailImage;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Backs up everything a new server needs to take over the installation, in one ZIP file on the backups disk:
 * - manifest.json: when and where it was made, the migrations it is at and the APP_KEY (without it the encrypted
 *   settings, e.g. the SMTP password, cannot be read);
 * - database.sql: the dump of the database;
 * - files/: the public files (the image library and the logos).
 *
 * The file is only readable by its owner, as it holds the APP_KEY. A file is only given its final name once it is
 * complete, and the oldest backups over the number to keep are deleted afterwards.
 */
class CreateBackup
{
    /**
     * The version of the archive's layout; RestoreBackup refuses the ones it does not know.
     */
    public const int FORMAT = 1;

    public function __construct(
        private DatabaseDump $databaseDump,
        private ListBackups $listBackups,
        private Migrator $migrator,
    ) {}

    /**
     * @return string the name of the backup on the backups disk
     */
    public function __invoke(): string
    {
        $directory = Storage::disk(ListBackups::DISK)->path('');
        File::ensureDirectoryExists($directory, 0700);

        $name = $this->newName($directory);
        $archivePath = $directory.'/'.$name.'.partial';
        $dumpPath = $directory.'/'.$name.'.sql.partial';

        try {
            touch($dumpPath);
            chmod($dumpPath, 0600);
            $this->databaseDump->create($dumpPath);

            $this->writeArchive($archivePath, $dumpPath);

            if (! rename($archivePath, $directory.'/'.$name)) {
                throw new RuntimeException("The backup could not be renamed to {$name}.");
            }
        } finally {
            File::delete([$dumpPath, $archivePath]);
        }

        $this->deleteOldBackups();

        return $name;
    }

    private function writeArchive(string $archivePath, string $dumpPath): void
    {
        $archive = new ZipArchive;

        if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("The backup {$archivePath} could not be created.");
        }

        try {
            $files = File::allFiles(Storage::disk(EmailImage::DISK)->path(''), hidden: true);

            $archive->addFromString('manifest.json', (string) json_encode($this->manifest(count($files)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $archive->addFile($dumpPath, 'database.sql');

            foreach ($files as $file) {
                $archive->addFile($file->getPathname(), 'files/'.str_replace('\\', '/', $file->getRelativePathname()));
            }
        } catch (Throwable $exception) {
            $archive->close();

            throw $exception;
        }

        // The files are read and compressed here.
        if (! $archive->close()) {
            throw new RuntimeException("The backup {$archivePath} could not be written: ".$archive->getStatusString());
        }

        chmod($archivePath, 0600);
    }

    /**
     * @return array{format: int, application: string, created_at: string, app_url: string, app_key: string, migrations: list<string>, files: int}
     */
    private function manifest(int $fileCount): array
    {
        return [
            'format' => self::FORMAT,
            'application' => 'mailbat',
            'created_at' => now()->toIso8601String(),
            'app_url' => (string) config('app.url'),
            'app_key' => (string) config('app.key'),
            'migrations' => array_values($this->migrator->getRepository()->getRan()),
            'files' => $fileCount,
        ];
    }

    /**
     * mailbat-2026-12-28-023000.zip; a number is added when a backup of the same second exists.
     */
    private function newName(string $directory): string
    {
        $base = ListBackups::FILE_PREFIX.now()->format('Y-m-d-His');
        $name = $base.ListBackups::FILE_EXTENSION;

        for ($number = 2; file_exists($directory.'/'.$name); $number++) {
            $name = "{$base}-{$number}".ListBackups::FILE_EXTENSION;
        }

        return $name;
    }

    private function deleteOldBackups(): void
    {
        $oldBackups = array_slice(($this->listBackups)(), Setting::backupsToKeep());

        foreach ($oldBackups as $backup) {
            Storage::disk(ListBackups::DISK)->delete($backup['name']);
        }
    }
}
