<?php

namespace App\Console\Commands;

use App\Actions\CreateBackup;
use App\Actions\ListBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Backs up the database, the public files and the APP_KEY into one file (see CreateBackup). The scheduler runs it every
 * night while the daily backup is on, and the installers run it before an update. A failure is reported, so the super
 * admins get an alert: nobody watches the nightly run.
 */
#[Signature('mailbat:backup')]
#[Description('Back up the database, the uploaded files and the APP_KEY')]
class BackUpInstallation extends Command
{
    public function handle(CreateBackup $createBackup): int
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

        return self::SUCCESS;
    }
}
