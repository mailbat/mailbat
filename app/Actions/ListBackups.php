<?php

namespace App\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * The backups made by mailbat:backup, newest first. Other files of the folder (e.g. the MySQL dump an earlier update of
 * the Docker installation left there) are not listed.
 */
class ListBackups
{
    /**
     * The disk the backups are stored on.
     */
    public const string DISK = 'backups';

    /**
     * The start and the end of a backup's file name, e.g. mailbat-2026-12-28-023000.zip.
     */
    public const string FILE_PREFIX = 'mailbat-';

    public const string FILE_EXTENSION = '.zip';

    /**
     * @return list<array{name: string, size: int, created_at: Carbon}>
     */
    public function __invoke(): array
    {
        $disk = Storage::disk(self::DISK);

        if (! is_dir($disk->path(''))) {
            return [];
        }

        $backups = [];

        foreach ($disk->files() as $name) {
            if (! str_starts_with($name, self::FILE_PREFIX) || ! str_ends_with($name, self::FILE_EXTENSION)) {
                continue;
            }

            $backups[] = [
                'name' => $name,
                'size' => $disk->size($name),
                'created_at' => Carbon::createFromTimestamp($disk->lastModified($name)),
            ];
        }

        // The names hold the time, so they sort the same way; the name decides between backups of the same second.
        usort($backups, fn (array $first, array $second): int => [$second['created_at'], $second['name']] <=> [$first['created_at'], $first['name']]);

        return $backups;
    }
}
