<?php

namespace App\Services\Ai;

use App\Models\AiListing;
use App\Traits\SecureFileUpload;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The listing helper's photos (docs/AI_LISTING_BUILD.md, Part 2).
 *
 * An upload is turned upright (its EXIF orientation) and saved again as a JPEG of at most 2,400 px: saving
 * it again drops everything hidden in the file, the location included. It is kept on the private disk until
 * the product is saved; a copy of at most 1,400 px is what is sent to be read. When the shop saves the
 * product, the photos it kept are copied to the product images like any upload.
 */
class ListingPhotos
{
    use SecureFileUpload;

    public const KEEP_EDGE = 2400;

    public const SEND_EDGE = 1400;

    public const MAX_KB = 8192;

    /** The largest picture opened on the server (the upload page shrinks photos in the browser first). */
    public const MAX_PIXELS = 30_000_000;

    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * @param  list<UploadedFile>  $files
     * @return list<string> private paths, in the order given; a file that is not a usable picture is left out
     */
    public function store(AiListing $listing, array $files): array
    {
        $paths = [];
        foreach ($files as $i => $file) {
            $jpeg = $this->clean((string) file_get_contents($file->getRealPath()), $file->getRealPath(), self::KEEP_EDGE);
            if ($jpeg === null) {
                continue;
            }
            $path = 'ai-listings/'.$listing->id.'/'.($i + 1).'-'.Str::random(16).'.jpg';
            Storage::disk(AiListing::DISK)->put($path, $jpeg);
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * One uploaded picture cleaned the same way (upright, at most KEEP_EDGE px, a plain JPEG with nothing
     * hidden in it): for other private photos, such as Business tools receipts. Null when not a picture.
     */
    public function cleanUpload(UploadedFile $file): ?string
    {
        return $this->clean((string) file_get_contents($file->getRealPath()), $file->getRealPath(), self::KEEP_EDGE);
    }

    /** @return array{bytes: string, mime: string}|null the smaller copy that is sent to be read */
    public function forSending(string $path): ?array
    {
        $bytes = $this->bytes($path);
        $jpeg = $bytes === null ? null : $this->clean($bytes, null, self::SEND_EDGE);

        return $jpeg === null ? null : ['bytes' => $jpeg, 'mime' => 'image/jpeg'];
    }

    public function bytes(string $path): ?string
    {
        if (! str_starts_with($path, 'ai-listings/') || ! Storage::disk(AiListing::DISK)->exists($path)) {
            return null;
        }
        $bytes = Storage::disk(AiListing::DISK)->get($path);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /** A kept photo copied to the public product images (with its WebP copies); its public path, or null. */
    public function toPublic(string $path): ?string
    {
        $bytes = $this->bytes($path);
        if ($bytes === null) {
            return null;
        }
        $temp = tempnam(sys_get_temp_dir(), 'ail');
        if ($temp === false) {
            return null;
        }
        try {
            file_put_contents($temp, $bytes);

            return $this->storeFileSecurely(new UploadedFile($temp, 'photo.jpg', 'image/jpeg', null, true), 'products', ['image/jpeg'], self::MAX_KB);
        } finally {
            @unlink($temp);
        }
    }

    public function deleteAll(AiListing $listing): void
    {
        foreach ((array) $listing->photos as $path) {
            if (is_string($path) && str_starts_with($path, 'ai-listings/')) {
                Storage::disk(AiListing::DISK)->delete($path);
            }
        }
        Storage::disk(AiListing::DISK)->deleteDirectory('ai-listings/'.$listing->id);
    }

    /** Upright, at most $edge px on the long side, saved again as a JPEG with nothing else in it. */
    protected function clean(string $bytes, ?string $file, int $edge): ?string
    {
        $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
        // Opening a picture takes about four bytes of memory a pixel: a 100-megapixel photo would stop the request
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img instanceof GdImage) {
            return null;
        }
        $img = $this->upright($img, $file ?? $bytes, $file === null);

        [$w, $h] = [imagesx($img), imagesy($img)];
        $k = min(1.0, $edge / max($w, $h));
        $out = imagecreatetruecolor((int) max(1, round($w * $k)), (int) max(1, round($h * $k)));
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255)); // a see-through PNG on white
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        ob_start();
        imagejpeg($out, null, 88);
        $jpeg = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($out);

        return $jpeg !== '' ? $jpeg : null;
    }

    /** Turned as the camera's EXIF orientation says (phone photos are often stored on their side). */
    protected function upright(GdImage $img, string $source, bool $isBytes): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($isBytes ? 'data://image/jpeg;base64,'.base64_encode($source) : $source);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $turned = match ($orientation) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };

        return $turned instanceof GdImage ? $turned : $img;
    }
}
