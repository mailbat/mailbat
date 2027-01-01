<?php

namespace App\Actions;

use App\Enums\SettingField;
use App\Models\EmailImage;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Where the image library keeps the uploaded images: on the public disk of the server, or in the S3-compatible storage
 * of the System settings (the connection of the Storage tab, with the bucket and the public address of the Image
 * library tab). Only new uploads go to the storage chosen: every image keeps the disk it was stored on, so the images
 * of the emails already sent stay where their addresses point.
 *
 * The images are stored without an ACL, as many buckets refuse them: the bucket (or its folder of the images) has to
 * be made readable by everyone with a bucket policy, or served from a public address (e.g. a CDN or the public domain
 * of a Cloudflare R2 bucket), as the email clients load them from there.
 */
class MediaStorage
{
    /**
     * The disk of the images in the storage (config/filesystems.php), built from the settings by its driver.
     */
    public const string DISK = 'media-s3';

    public const string DRIVER = 'mailbat-media-s3';

    /**
     * The images get unique names and never change, so the mail clients and CDNs may keep them for a year.
     */
    private const string CACHE_CONTROL = 'public, max-age=31536000, immutable';

    /**
     * Whether new images go to the storage: chosen, and the connection of the Storage tab is filled in.
     */
    public static function usesS3(): bool
    {
        return Setting::getValue(SettingField::MediaStorage->value, SettingField::MediaStorage->default()) === 's3'
            && OffsiteStorage::isConfigured();
    }

    /**
     * The disk new images are stored on.
     */
    public static function uploadDisk(): string
    {
        return self::usesS3() ? self::DISK : EmailImage::DISK;
    }

    /**
     * The configuration of the disk: the connection of the Storage tab, the bucket of the images (that of the Storage
     * tab when none is given), the folder of the Storage tab as root, and the public address.
     *
     * @return array<string, mixed>
     */
    public static function diskConfig(): array
    {
        $bucket = Setting::getValue(SettingField::MediaS3Bucket->value);
        $publicUrl = Setting::getValue(SettingField::MediaPublicUrl->value);

        return [
            ...OffsiteStorage::s3Config(),
            ...(filled($bucket) ? ['bucket' => (string) $bucket] : []),
            'root' => trim((string) Setting::getValue(SettingField::StorageS3Prefix->value), '/'),
            'url' => filled($publicUrl) ? rtrim((string) $publicUrl, '/') : null,
            'options' => ['CacheControl' => self::CACHE_CONTROL],
        ];
    }

    /**
     * Try the storage of the images the way the emails use it: store a small file, load it from its public address
     * like a mail client, and delete it. Null when it works, the error otherwise.
     */
    public function check(): ?string
    {
        if (! OffsiteStorage::isConfigured()) {
            return __('system_settings.offsite.not_configured');
        }

        $path = EmailImage::DIRECTORY.'/mailbat-test-'.Str::lower(Str::random(12)).'.txt';
        $contents = 'Mailbat image library test';
        $disk = Storage::disk(self::DISK);

        try {
            $disk->put($path, $contents);
            $url = $disk->url($path);

            if (! Str::startsWith($url, ['https://', 'http://'])) {
                return __('system_settings.media.not_absolute', ['url' => $url]);
            }

            $response = Http::timeout(15)->get($url);

            if (! $response->successful() || $response->body() !== $contents) {
                return __('system_settings.media.not_public', ['url' => $url, 'status' => $response->status()]);
            }
        } catch (Throwable $exception) {
            return Str::limit(trim($exception->getMessage()), 500);
        } finally {
            try {
                $disk->delete($path);
            } catch (Throwable) {
                // The file could not be stored or the storage went away: there is nothing to clean up, or nothing to do.
            }
        }

        return null;
    }
}
