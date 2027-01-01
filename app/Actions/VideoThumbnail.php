<?php

namespace App\Actions;

use App\Models\EmailImage;
use App\Models\User;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The preview picture of a video block. The email clients cannot play a video, so the email shows a picture of it
 * that links to the video: for a YouTube or Vimeo address its own thumbnail, which can also get a play button drawn
 * on it and be stored in the image library.
 *
 * Only the thumbnails of the video services are downloaded, from their own addresses, never an address typed in.
 */
class VideoThumbnail
{
    private const int TIMEOUT_SECONDS = 10;

    /**
     * The hosts the thumbnails are downloaded from.
     *
     * @var list<string>
     */
    private const array THUMBNAIL_HOSTS = ['i.ytimg.com', 'i.vimeocdn.com'];

    /**
     * The id of a YouTube video, from a watch, short, embed or youtu.be address.
     */
    public static function youTubeId(string $videoUrl): ?string
    {
        $pattern = '~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})(?:[?&#/].*)?$~i';

        return preg_match($pattern, trim($videoUrl), $match) === 1 ? $match[1] : null;
    }

    public static function isVimeo(string $videoUrl): bool
    {
        return preg_match('~^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?\d+~i', trim($videoUrl)) === 1;
    }

    /**
     * The address of the video's thumbnail at its service, or null for another address (or a Vimeo video that cannot
     * be looked up).
     */
    public function urlFor(string $videoUrl): ?string
    {
        if (! is_null($id = self::youTubeId($videoUrl))) {
            return "https://i.ytimg.com/vi/{$id}/hqdefault.jpg";
        }

        if (! self::isVimeo($videoUrl)) {
            return null;
        }

        try {
            $thumbnail = Http::timeout(self::TIMEOUT_SECONDS)
                ->get('https://vimeo.com/api/oembed.json', ['url' => trim($videoUrl), 'width' => 640])
                ->json('thumbnail_url');
        } catch (Throwable) {
            return null;
        }

        return is_string($thumbnail) && $this->isServiceThumbnail($thumbnail) ? $thumbnail : null;
    }

    /**
     * The thumbnail of the video with a play button in its middle, stored in the image library. Null when the video
     * has no thumbnail, or it cannot be downloaded or read.
     */
    public function withPlayButton(string $videoUrl, ?User $uploader = null): ?EmailImage
    {
        $thumbnailUrl = $this->urlFor($videoUrl);

        if (is_null($thumbnailUrl)) {
            return null;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->withOptions(['allow_redirects' => false])->get($thumbnailUrl);
            $image = $response->successful() && strlen($response->body()) <= EmailImage::MAX_KILOBYTES * 1024
                ? @imagecreatefromstring($response->body())
                : false;
        } catch (Throwable) {
            return null;
        }

        if ($image === false) {
            return null;
        }

        $this->drawPlayButton($image);

        $path = tempnam(sys_get_temp_dir(), 'mailbat-video-');
        imagejpeg($image, $path, 88);
        imagedestroy($image);

        try {
            $name = Str::limit(__('campaigns.blocks.video_thumbnail_name', ['id' => self::youTubeId($videoUrl) ?? Str::afterLast(trim($videoUrl, '/'), '/')]), 200, '');

            return EmailImage::storeUpload(new UploadedFile($path, Str::slug($name).'.jpg', 'image/jpeg', null, true), $uploader);
        } finally {
            @unlink($path);
        }
    }

    private function isServiceThumbnail(string $url): bool
    {
        return Str::startsWith($url, 'https://') && in_array(parse_url($url, PHP_URL_HOST), self::THUMBNAIL_HOSTS, true);
    }

    /**
     * A round, half-transparent dark button with a white triangle, a third as wide as the picture's shorter side.
     */
    private function drawPlayButton(GdImage $image): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $centerX = intdiv($width, 2);
        $centerY = intdiv($height, 2);
        $diameter = max(24, intdiv(min($width, $height), 3));

        imagealphablending($image, true);
        imagefilledellipse($image, $centerX, $centerY, $diameter, $diameter, (int) imagecolorallocatealpha($image, 0, 0, 0, 40));

        $side = $diameter * 0.42;
        imagefilledpolygon($image, [
            (int) ($centerX - $side * 0.4), (int) ($centerY - $side / 2),
            (int) ($centerX - $side * 0.4), (int) ($centerY + $side / 2),
            (int) ($centerX + $side * 0.55), $centerY,
        ], (int) imagecolorallocate($image, 255, 255, 255));
    }
}
