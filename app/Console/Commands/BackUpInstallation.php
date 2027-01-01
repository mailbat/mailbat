<?php

namespace App\Console\Commands;

use App\Actions\CreateBackup;
use App\Actions\ListBackups;
use App\Actions\OffsiteStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Backs up the database, the public files and the APP_KEY into one file (see CreateBackup). The scheduler runs it every
 * night while the daily backup is on, and the installers run it before an update. A failure is reported, so the super
 * admins get an alert: nobody watches the nightly run. With the offsite copy on, the backup is also copied to the
 * S3-compatible storage of the settings.
 */
#[Signature('mailbat:backup')]
#[Description('Back up the database, the uploaded files and the APP_KEY')]
class BackUpInstallation extends Command
{
    public function handle(CreateBackup $createBackup, OffsiteStorage $offsiteStorage): int
    {
        try {
            $name = $createBackup();
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('The backup failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $disk = Storage::disk(ListBackups::DISK);
        $this->components->info("Backup created: {$disk->path($name)} (".Number::fileSize($disk->size($name), precision: 1).')');

        if (OffsiteStorage::copiesBackups()) {
            $this->copyOffsite($offsiteStorage, $name);
        }

        return self::SUCCESS;
    }

    /**
     * Copy the backup to the S3-compatible storage. A failure is reported (the super admins get an alert) but does not
     * fail the command: the backup on the server is made, and an update must not stop because the storage is away.
     */
    private function copyOffsite(OffsiteStorage $offsiteStorage, string $name): void
    {
        try {
            $offsiteStorage->uploadBackup($name);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->warn('The backup could not be copied to the offsite storage: '.(OffsiteStorage::lastUpload()['error'] ?? $exception->getMessage()));

            return;
        }

        $this->components->info('Backup copied to the offsite storage.');
    }
}
