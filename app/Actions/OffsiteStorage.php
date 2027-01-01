<?php

namespace App\Actions;

use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The S3-compatible storage of the System settings (AWS S3, Cloudflare R2, Backblaze B2, MinIO and the like), and the
 * copies of the backups kept there, so a backup survives the loss of the server. The backups go into the "backups"
 * folder under the prefix of the settings; the newest BackupsOffsiteKeep of them are kept.
 *
 * @phpstan-type UploadResult array{uploaded_at: string, name: string|null, error: string|null}
 */
class OffsiteStorage
{
    /**
     * The folder of the backups in the bucket, under the prefix.
     */
    public const string BACKUPS_FOLDER = 'backups';

    public const string LAST_UPLOAD_CACHE_KEY = 'backups.offsite.last-upload';

    private const int CONNECT_TIMEOUT_SECONDS = 15;

    /**
     * The container binding a test puts a fake disk under (see fake()).
     */
    public const string FAKE_BINDING = 'mailbat.offsite-storage.fake';

    /**
     * Whether the bucket and the keys are filled in.
     */
    public static function isConfigured(): bool
    {
        return filled(Setting::getValue(SettingField::StorageS3Bucket->value))
            && filled(Setting::getValue(SettingField::StorageS3AccessKey->value))
            && filled(Setting::getValue(SettingField::StorageS3SecretKey->value));
    }

    /**
     * Whether the backups are to be copied to the storage: switched on and configured.
     */
    public static function copiesBackups(): bool
    {
        return Setting::getValue(SettingField::BackupsOffsite->value, SettingField::BackupsOffsite->default()) === 'enabled'
            && self::isConfigured();
    }

    /**
     * Use a fake disk in place of the storage, for the tests.
     */
    public static function fake(): Filesystem
    {
        $disk = Storage::fake('offsite');
        app()->instance(self::FAKE_BINDING, $disk);

        return $disk;
    }

    /**
     * The storage as a disk, its root the prefix of the settings.
     */
    public function disk(): Filesystem
    {
        if (app()->bound(self::FAKE_BINDING)) {
            /** @var Filesystem */
            return app(self::FAKE_BINDING);
        }

        return Storage::build([
            ...self::s3Config(),
            'root' => trim((string) Setting::getValue(SettingField::StorageS3Prefix->value), '/'),
            'visibility' => 'private',
        ]);
    }

    /**
     * The connection to the storage as the configuration of an s3 disk, without its root: the backups and the image
     * library (MediaStorage) share it.
     *
     * @return array<string, mixed>
     */
    public static function s3Config(): array
    {
        $endpoint = Setting::getValue(SettingField::StorageS3Endpoint->value);

        return [
            'driver' => 's3',
            'key' => (string) Setting::getValue(SettingField::StorageS3AccessKey->value),
            'secret' => (string) Setting::getValue(SettingField::StorageS3SecretKey->value),
            'region' => (string) (Setting::getValue(SettingField::StorageS3Region->value) ?: SettingField::StorageS3Region->default()),
            'bucket' => (string) Setting::getValue(SettingField::StorageS3Bucket->value),
            'endpoint' => filled($endpoint) ? (string) $endpoint : null,
            'use_path_style_endpoint' => Setting::getValue(SettingField::StorageS3PathStyle->value) === 'enabled',
            // A storage that does not answer fails the connection soon; an upload itself may take as long as it needs.
            'http' => ['connect_timeout' => self::CONNECT_TIMEOUT_SECONDS],
            'throw' => true,
            'report' => false,
        ];
    }

    /**
     * Try the connection: write a small file, read it back and delete it. Null when it works, the error otherwise.
     */
    public function check(): ?string
    {
        if (! self::isConfigured()) {
            return __('system_settings.offsite.not_configured');
        }

        $path = self::BACKUPS_FOLDER.'/mailbat-connection-test-'.Str::random(8).'.txt';

        try {
            $disk = $this->disk();
            $disk->put($path, 'Mailbat connection test');

            if ($disk->get($path) !== 'Mailbat connection test') {
                throw new RuntimeException('The test file could not be read back.');
            }

            $disk->delete($path);
        } catch (Throwable $exception) {
            return $this->messageOf($exception);
        }

        return null;
    }

    /**
     * Copy a backup of the backups disk to the storage, then delete the copies over the number to keep there. The
     * outcome is remembered for the Backups tab; a failure is thrown.
     */
    public function uploadBackup(string $name): void
    {
        try {
            $stream = Storage::disk(ListBackups::DISK)->readStream($name);

            if (! is_resource($stream)) {
                throw new RuntimeException("The backup {$name} could not be read.");
            }

            $disk = $this->disk();

            try {
                // A stream is sent in parts, so a large backup is not read into memory.
                $disk->writeStream(self::BACKUPS_FOLDER.'/'.$name, $stream);
            } finally {
                // The S3 client may have closed the stream already, which leaves a resource of the type "Unknown".
                if (get_resource_type($stream) === 'stream') {
                    fclose($stream);
                }
            }

            $this->deleteOldBackups($disk);
        } catch (Throwable $exception) {
            $this->remember(['uploaded_at' => now()->toIso8601String(), 'name' => $name, 'error' => $this->messageOf($exception)]);

            throw $exception;
        }

        $this->remember(['uploaded_at' => now()->toIso8601String(), 'name' => $name, 'error' => null]);
    }

    /**
     * The backups in the storage, newest first (their names hold the time).
     *
     * @return list<string>
     */
    public function backups(): array
    {
        return $this->backupsOn($this->disk());
    }

    /**
     * The outcome of the last upload, if there was one.
     *
     * @return UploadResult|null
     */
    public static function lastUpload(): ?array
    {
        $lastUpload = Cache::get(self::LAST_UPLOAD_CACHE_KEY);

        if (! is_array($lastUpload) || ! is_string($lastUpload['uploaded_at'] ?? null)) {
            return null;
        }

        return [
            'uploaded_at' => $lastUpload['uploaded_at'],
            'name' => is_string($lastUpload['name'] ?? null) ? $lastUpload['name'] : null,
            'error' => is_string($lastUpload['error'] ?? null) ? $lastUpload['error'] : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function backupsOn(Filesystem $disk): array
    {
        $names = array_values(array_filter(
            array_map(fn (string $path): string => basename($path), $disk->files(self::BACKUPS_FOLDER)),
            fn (string $name): bool => str_starts_with($name, ListBackups::FILE_PREFIX) && str_ends_with($name, ListBackups::FILE_EXTENSION),
        ));

        rsort($names);

        return $names;
    }

    private function deleteOldBackups(Filesystem $disk): void
    {
        $keep = max(1, (int) Setting::getValue(SettingField::BackupsOffsiteKeep->value, SettingField::BackupsOffsiteKeep->default()));

        foreach (array_slice($this->backupsOn($disk), $keep) as $name) {
            $disk->delete(self::BACKUPS_FOLDER.'/'.$name);
        }
    }

    /**
     * @param  UploadResult  $result
     */
    private function remember(array $result): void
    {
        Cache::forever(self::LAST_UPLOAD_CACHE_KEY, $result);
    }

    /**
     * The message of a failure, with the reason the storage gave, which the S3 client keeps in the previous exception.
     */
    private function messageOf(Throwable $exception): string
    {
        $message = $exception->getMessage();
        $previous = $exception->getPrevious();

        if ($previous && $previous->getMessage() !== '' && ! str_contains($message, $previous->getMessage())) {
            $message .= ' '.$previous->getMessage();
        }

        return Str::limit(trim($message), 500);
    }
}
