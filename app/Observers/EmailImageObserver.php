<?php

namespace App\Observers;

use App\Models\EmailImage;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the files of the image library in step with its records.
 */
class EmailImageObserver
{
    /**
     * Handle the EmailImage "deleted" event: the file goes too.
     */
    public function deleted(EmailImage $image): void
    {
        Storage::disk($image->disk)->delete($image->path);
    }
}
