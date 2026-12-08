<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Layer 2+3 of the upload defence.
 *
 * 1. Decode the upload with GD and draw it onto a NEW canvas, then encode a
 *    fresh JPEG. Only pixel data survives: appended PHP, EXIF/comment
 *    payloads, polyglot tails and GPS metadata are all discarded.
 * 2. Store under a random UUID with an extension WE choose (.jpg), on the
 *    private "local" disk (storage/app/private), which is outside the web
 *    root. The file is never reachable by URL, so it can never be handed to
 *    PHP-FPM, whatever it contains.
 * 3. It is served only through AvatarController@show with a fixed
 *    Content-Type and nosniff.
 */
class AvatarProcessor
{
    public const DISK = 'local';

    public const SIZE = 256;

    private const MAX_PIXELS = 4000 * 4000;

    public function store(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;

        if ($info === false
            || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['avatar' => 'The avatar must be a valid JPG, PNG or WebP image.']);
        }

        $source = @imagecreatefromstring((string) file_get_contents($path));

        if ($source === false) {
            throw ValidationException::withMessages(['avatar' => 'The avatar could not be read as an image.']);
        }

        $jpeg = $this->reencode($source, $info[0], $info[1]);

        $storedPath = 'avatars/'.Str::uuid()->toString().'.jpg';
        Storage::disk(self::DISK)->put($storedPath, $jpeg);

        return $storedPath;
    }

    public function delete(?string $storedPath): void
    {
        if ($storedPath) {
            Storage::disk(self::DISK)->delete($storedPath);
        }
    }

    /**
     * Centre-crop to a square and redraw onto a fresh true-colour canvas.
     */
    private function reencode(\GdImage $source, int $width, int $height): string
    {
        $side = min($width, $height);
        $srcX = intdiv($width - $side, 2);
        $srcY = intdiv($height - $side, 2);

        $canvas = imagecreatetruecolor(self::SIZE, self::SIZE);
        $white = $canvas === false ? false : imagecolorallocate($canvas, 255, 255, 255);

        if ($canvas === false || $white === false) {
            throw new \RuntimeException('Could not allocate the avatar canvas.');
        }

        // White background so transparent PNG/WebP areas don't turn black in JPEG.
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $source, 0, 0, $srcX, $srcY, self::SIZE, self::SIZE, $side, $side);

        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }
}
