<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * C8.3: turns an uploaded photo into what guests download. The image is decoded and drawn again
 * as a JPEG no larger than MAX_EDGE on its long side, upright as the camera held it. Drawing it
 * again drops everything that is not pixels: camera metadata such as GPS location, embedded
 * thumbnails and any payload hidden in the file.
 */
final class RoomPhotoProcessor
{
    public const DISK = 'local';

    public const MAX_EDGE = 2000;

    public const QUALITY = 82;

    /** Larger images are refused before decoding, so one upload cannot exhaust memory. */
    public const MAX_PIXELS = 40_000_000;

    /**
     * @return array{path: string, width: int, height: int, bytes: int}
     *
     * @throws UnusablePhoto
     */
    public function store(UploadedFile $file, string $path): array
    {
        $source = (string) $file->getRealPath();
        $info = @getimagesize($source);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new UnusablePhoto('The file is not a JPEG or PNG photo.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new UnusablePhoto('The photo is too large. Use one under 40 megapixels.');
        }

        $this->ensureMemoryFor($info[0], $info[1]);
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if ($image === false) {
            throw new UnusablePhoto('The photo could not be read.');
        }

        try {
            if ($info[2] === IMAGETYPE_JPEG) {
                $image = $this->upright($image, $source);
            }

            $width = imagesx($image);
            $height = imagesy($image);
            $scale = min(1, self::MAX_EDGE / max($width, $height));
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));

            // White background so transparent PNG areas do not turn black in the JPEG.
            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

            ob_start();
            imagejpeg($canvas, null, self::QUALITY);
            $jpeg = (string) ob_get_clean();
            imagedestroy($canvas);
        } finally {
            imagedestroy($image);
        }

        Storage::disk(self::DISK)->put($path, $jpeg);

        return ['path' => $path, 'width' => $targetWidth, 'height' => $targetHeight, 'bytes' => strlen($jpeg)];
    }

    /** Phones store photos sideways with an orientation flag; apply it, since the flag is dropped. */
    private function upright(\GdImage $image, string $source): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($source);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $turn = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($turn !== 0) {
            $rotated = imagerotate($image, $turn, 0);
            if ($rotated !== false) {
                imagedestroy($image);
                $image = $rotated;
            }
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** Decoding needs about 5 bytes per pixel for the source plus the resized copy. */
    private function ensureMemoryFor(int $width, int $height): void
    {
        $needed = (int) ($width * $height * 5 + self::MAX_EDGE * self::MAX_EDGE * 5 + 64 * 1024 * 1024);
        $limit = $this->bytes((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < $needed) {
            @ini_set('memory_limit', (string) $needed);
        }
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
