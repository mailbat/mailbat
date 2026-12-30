<?php

namespace App\Console\Commands;

use App\Actions\CreateBackup;
use App\Actions\ListBackups;
use App\Actions\RestoreBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Restores a backup of mailbat:backup, replacing the database and the public files. The data before it is backed up
 * first, so a restore can be undone by restoring that backup. The site is in maintenance mode meanwhile.
 *
 * The APP_KEY is not changed here, as it is in a file the application may not write (.env.production of the Docker
 * installation). The installers read it with --app-key and set it before they run the restore.
 */
#[Signature('mailbat:restore
    {backup : The file name of a backup in storage/backups, or the path of a backup file}
    {--force : Do not ask for confirmation}
    {--app-key : Only print the APP_KEY of the backup}')]
#[Description('Restore a backup of mailbat:backup, replacing the current data')]
class RestoreInstallation extends Command
{
    public function handle(RestoreBackup $restoreBackup, CreateBackup $createBackup): int
    {
        $path = $this->backupPath((string) $this->argument('backup'));

        try {
            $manifest = $restoreBackup->manifest($path);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('app-key')) {
            $this->line($manifest['app_key']);

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Backup', $path);
        $this->components->twoColumnDetail('Made at', $manifest['created_at']);
        $this->components->twoColumnDetail('Site address', $manifest['app_url']);
        $this->components->twoColumnDetail('Files', (string) $manifest['files']);

        if ($manifest['app_url'] !== config('app.url')) {
            $this->components->warn("The backup was made at {$manifest['app_url']}, this site is at ".config('app.url').'. The unsubscribe, confirmation and tracking links of the emails already sent only work at the old address: set APP_URL to it if you can.');
        }

        if (! $this->option('force') && ! $this->confirm('The current database and uploaded files are replaced with those of the backup. Continue?')) {
            $this->components->info('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $safetyBackup = $createBackup();
        } catch (Throwable $exception) {
            $this->components->error('The current data could not be backed up first, so nothing was changed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The current data was backed up first: '.Storage::disk(ListBackups::DISK)->path($safetyBackup));

        $this->call('down', ['--retry' => 60]);

        try {
            $this->components->task('Restoring the database and the files', fn () => $restoreBackup($path));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('The restore failed: '.$exception->getMessage());
            $this->components->error("The site stays in maintenance mode. To go back to the data before the restore, run: php artisan mailbat:restore {$safetyBackup} --force");

            return self::FAILURE;
        }

        $this->call('queue:restart');
        $this->call('up');

        if ($manifest['app_key'] !== config('app.key')) {
            $this->components->warn('The backup was made with a different APP_KEY, so the stored passwords and keys (e.g. the SMTP password) cannot be read. Set this APP_KEY in the configuration and restart the application: '.$manifest['app_key']);
        }

        $this->components->info('The backup was restored.');

        return self::SUCCESS;
    }

    /**
     * A bare file name is looked for among the backups; anything else is taken as a path.
     */
    private function backupPath(string $backup): string
    {
        if (basename($backup) === $backup && ! is_file($backup)) {
            return Storage::disk(ListBackups::DISK)->path($backup);
        }

        return $backup;
    }
}
