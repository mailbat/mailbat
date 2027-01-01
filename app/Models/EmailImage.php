<?php

namespace App\Models;

use App\Actions\MediaStorage;
use App\Observers\EmailImageObserver;
use Database\Factories\EmailImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * An image of the image library, uploaded for the campaign emails. The file lives on a public disk, as the email
 * clients load it from there; deleting the image deletes the file (EmailImageObserver).
 *
 * @property int $id
 * @property int|null $user_id Who uploaded it.
 * @property string $disk
 * @property string $path
 * @property string $name A readable name, from the uploaded file's name.
 * @property string $mime_type
 * @property int $size In bytes.
 * @property int|null $width
 * @property int|null $height
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'disk', 'path', 'name', 'mime_type', 'size', 'width', 'height'])]
#[ObservedBy(EmailImageObserver::class)]
class EmailImage extends Model
{
    /** @use HasFactory<EmailImageFactory> */
    use HasFactory;

    /**
     * The disk of the server the images are stored on, unless the image library uses the S3-compatible storage (see
     * MediaStorage). It has to be public: the email clients load the images from it.
     */
    public const string DISK = 'public';

    /**
     * The folder of the disk the images are stored in.
     */
    public const string DIRECTORY = 'email-images';

    /**
     * The image types that may be uploaded: the ones every email client shows (no SVG).
     */
    public const array TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * The largest image that may be uploaded, in kilobytes.
     */
    public const int MAX_KILOBYTES = 5120;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /**
     * The validation rules of an uploaded image.
     *
     * @return list<string>
     */
    public static function uploadRules(): array
    {
        return ['required', 'image', 'mimes:'.implode(',', self::TYPES), 'max:'.self::MAX_KILOBYTES];
    }

    /**
     * Store an uploaded (and validated) image in the library.
     */
    public static function storeUpload(UploadedFile $file, ?User $uploader = null): self
    {
        $disk = MediaStorage::uploadDisk();
        $path = $file->store(self::DIRECTORY, $disk);

        if ($path === false) {
            throw new RuntimeException("The image [{$file->getClientOriginalName()}] could not be stored.");
        }
        $dimensions = @getimagesize($file->getRealPath()) ?: null;

        return self::create([
            'user_id' => $uploader?->id,
            'disk' => $disk,
            'path' => $path,
            'name' => Str::of($file->getClientOriginalName())->beforeLast('.')->replace(['-', '_'], ' ')->squish()->limit(255, '')->toString() ?: basename($path),
            'mime_type' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The public address of the image, as the emails carry it.
     */
    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }

    public function sizeForHumans(): string
    {
        return Number::fileSize($this->size, precision: 1);
    }

    /**
     * The emails that show the image. The (unique, hashed, alphanumeric) file name is looked for, as it reads the same in the
     * written content and in the JSON of the blocks, where slashes are escaped.
     *
     * @return Builder<CampaignEmail>
     */
    public function usages(): Builder
    {
        $fileName = '%'.basename($this->path).'%';

        return CampaignEmail::query()->where(fn (Builder $query) => $query
            ->where('blocks', 'like', $fileName)
            ->orWhere('body', 'like', $fileName));
    }

    /**
     * Search the images by name.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        $search = trim($search);

        return $search === '' ? $query : $query->where('name', 'like', '%'.$search.'%');
    }
}
