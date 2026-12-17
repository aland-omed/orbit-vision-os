<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Decode and normalize uploaded raster bytes; never accept a local filename or SVG/HTML. */
final readonly class RasterUpload
{
    public function __construct(public string $png, public string $sha256, public string $originalSha256, public int $width, public int $height) {}

    public static function fromUpload(UploadedFile $file): self
    {
        if (! $file->isValid() || ($file->getSize() ?: 0) > 8 * 1024 * 1024) {
            throw ValidationException::withMessages(['image' => 'Upload a PNG, JPEG or WebP no larger than 8 MiB.']);
        }
        $bytes = $file->getContent();
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > 16_000_000) {
            throw ValidationException::withMessages(['image' => 'The image must be a valid raster within 8192 pixels per side and 16 megapixels.']);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['image' => 'The image could not be decoded.']);
        }
        $temp = tmpfile();
        if ($temp === false) {
            throw new RuntimeException('Image normalization storage is unavailable.');
        }
        try {
            imagesavealpha($image, true);
            if (! imagepng($image, $temp, 6)) {
                throw new RuntimeException('Image normalization failed.');
            }
            $size = ftell($temp);
            if ($size === false || $size > 8 * 1024 * 1024) {
                throw ValidationException::withMessages(['image' => 'The normalized PNG exceeds the 8 MiB storage limit.']);
            }
            rewind($temp);
            $png = stream_get_contents($temp);
            if ($png === false) {
                throw new RuntimeException('Image normalization failed.');
            }
        } finally {
            fclose($temp);
        }

        return new self($png, hash('sha256', $png), hash('sha256', $bytes), $info[0], $info[1]);
    }
}
