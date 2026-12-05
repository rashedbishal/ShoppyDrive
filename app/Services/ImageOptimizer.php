<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\ImageVariants;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * PERF-004: uploaded photos are saved at a sensible size instead of as they
 * came off a camera. Uses PHP's GD, so there's no new dependency.
 *
 * Anything GD can't safely improve keeps working exactly as before: videos,
 * GIFs (GD would flatten an animation), animated WebP, images too large to
 * decode in the available memory, and hosts without WebP support are all
 * stored as uploaded. The one exception is an MP4/MOV video, which has its
 * index moved in front of its data first (DISC-71, Mp4Video) so a browser
 * can start playing it before the whole file arrives; the video itself is
 * not re-encoded.
 *
 * DISC-159: admin uploads pass `alwaysWebp`, so a JPEG, PNG, AVIF or BMP is
 * stored as WebP even when that comes out larger; customer uploads (avatars,
 * review photos) keep the smaller-file rule above.
 */
class ImageOptimizer
{
    public function __construct(private readonly Mp4Video $mp4Video) {}

    public const int MAX_SIDE = 1600;

    /** Hero slides, banners and testimonial screenshots (tall phone captures whose small text must stay legible) keep more pixels. */
    public const int WIDE_MAX_SIDE = 2400;

    /** @var list<string> Public-disk folders holding edge-to-edge images. */
    public const array WIDE_DIRECTORIES = ['hero-slides', 'promotional-banners', 'landing-testimonials'];

    private const int WEBP_QUALITY = 80;

    private const int JPEG_QUALITY = 82;

    /** GD holds about 4 bytes per pixel, plus its own overhead. */
    private const int BYTES_PER_PIXEL = 5;

    /**
     * Store an upload on the public disk and return its path there.
     *
     * @param  int|null  $maxSide  longest side to fit within; null picks the
     *                             directory's default (MAX_SIDE / WIDE_MAX_SIDE)
     * @param  bool  $alwaysWebp  DISC-159 (admin uploads): a JPEG, PNG, AVIF or
     *                            BMP is stored as WebP even when the WebP
     *                            comes out larger. A WebP upload is treated
     *                            exactly as without it, and a GIF, video or
     *                            image GD can't decode is still stored as
     *                            uploaded.
     *
     * @throws RuntimeException when the file can't be written.
     */
    public function store(UploadedFile $file, string $directory, ?int $maxSide = null, bool $alwaysWebp = false): string
    {
        $maxSide ??= in_array($directory, self::WIDE_DIRECTORIES, true) ? self::WIDE_MAX_SIDE : self::MAX_SIDE;
        $path = (string) $file->getRealPath();
        $webp = function_exists('imagewebp') ? $this->encode($path, $maxSide, IMAGETYPE_WEBP) : null;
        $convertRegardlessOfSize = $alwaysWebp && (@getimagesize($path)[2] ?? null) !== IMAGETYPE_WEBP;

        // A small, already-compressed file can come out larger as WebP.
        if ($webp !== null && ($convertRegardlessOfSize || strlen($webp) < (int) $file->getSize())) {
            $storedPath = $directory.'/'.Str::random(40).'.webp';

            if (Storage::disk('public')->put($storedPath, $webp)) {
                $this->storeVariants($storedPath);

                return $storedPath;
            }
        }

        if (in_array((string) $file->getMimeType(), ['video/mp4', 'video/quicktime'], true)) {
            $this->moveVideoIndexToFront($path);
        }

        $storedPath = $file->store($directory, 'public');

        if ($storedPath === false) {
            throw new RuntimeException('An uploaded file could not be stored.');
        }

        $this->storeVariants($storedPath);

        return $storedPath;
    }

    /**
     * IMG-F5: the smaller WebP copies of a stored storefront image (see
     * ImageVariants), each only when narrower than the original and not
     * already there. Never fails the caller: an image whose copies can't be
     * made (video, GIF, animated WebP, too big for memory, no WebP support)
     * is simply served at its one size, as before.
     *
     * @return int the number of copies written
     */
    public function storeVariants(string $path): int
    {
        if (! ImageVariants::supports($path) || ! function_exists('imagewebp')) {
            return 0;
        }

        $disk = Storage::disk('public');

        try {
            $absolutePath = $disk->path($path);
            $originalWidth = (int) (@getimagesize($absolutePath)[0] ?? 0);
            $missing = array_values(array_filter(
                ImageVariants::WIDTHS,
                fn (int $width): bool => $width < $originalWidth && ! $disk->exists(ImageVariants::variantPath($path, $width)),
            ));

            if ($missing === []) {
                return 0;
            }

            $image = $this->load($absolutePath);

            if ($image === null) {
                return 0;
            }

            $written = 0;

            foreach ($missing as $width) {
                $bytes = $this->toBytes($this->scaleToWidth($image, $width), IMAGETYPE_WEBP);

                if ($bytes !== null && $disk->put(ImageVariants::variantPath($path, $width), $bytes)) {
                    $written++;
                }
            }

            return $written;
        } catch (Throwable $exception) {
            Log::warning('[Images] Could not make smaller copies of an image', ['path' => $path, 'message' => $exception->getMessage()]);

            return 0;
        }
    }

    /**
     * The image re-encoded in its own format, so a file that already has a
     * public address can be replaced without that address changing. Null when
     * it can't be safely decoded.
     */
    public function reencode(string $absolutePath, int $maxSide): ?string
    {
        $type = @getimagesize($absolutePath)[2] ?? null;

        return $type === null ? null : $this->encode($absolutePath, $maxSide, $type);
    }

    /**
     * A copy every email app can show: JPEG (Outlook on desktop can't show
     * WebP), transparent areas filled white, longest side at most $maxSide.
     * Null when the image can't be safely decoded.
     */
    public function emailJpeg(string $absolutePath, int $maxSide): ?string
    {
        try {
            $image = $this->load($absolutePath);

            if ($image === null) {
                return null;
            }

            $image = $this->fitWithin($image, $maxSide);
            $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagealphablending($canvas, true);
            imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

            return $this->toBytes($canvas, IMAGETYPE_JPEG);
        } catch (Throwable $exception) {
            Log::warning('[Images] Could not make an email copy of an image', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    /** A video that can't be rearranged is still stored, exactly as uploaded. */
    private function moveVideoIndexToFront(string $path): void
    {
        try {
            $this->mp4Video->moveIndexToFront($path);
        } catch (Throwable $exception) {
            Log::warning('An uploaded video was stored without moving its index to the front.', ['exception' => $exception]);
        }
    }

    private function encode(string $absolutePath, int $maxSide, int $outputType): ?string
    {
        try {
            $image = $this->load($absolutePath);

            if ($image === null) {
                return null;
            }

            return $this->toBytes($this->fitWithin($image, $maxSide), $outputType);
        } catch (Throwable $exception) {
            Log::warning('[Images] Could not optimize an image', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Upright and in true colour. Palette images must be converted because
     * imagewebp() refuses them.
     */
    private function load(string $absolutePath): ?GdImage
    {
        $info = @getimagesize($absolutePath);

        if ($info === false || ! $this->fitsInMemory($info[0], $info[1])) {
            return null;
        }

        // DISC-159: AVIF and BMP only when this host's GD can read them;
        // otherwise the upload is stored as it came, like any other file
        // GD can't decode.
        $image = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($absolutePath),
            IMAGETYPE_PNG => @imagecreatefrompng($absolutePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($absolutePath),
            IMAGETYPE_AVIF => function_exists('imagecreatefromavif') ? @imagecreatefromavif($absolutePath) : false,
            IMAGETYPE_BMP => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($absolutePath) : false,
            default => false,
        };

        if ($image === false) {
            return null;
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $info[2] === IMAGETYPE_JPEG ? $this->applyExifOrientation($image, $absolutePath) : $image;
    }

    /**
     * Running out of memory ends PHP outright, so no catch block could fall
     * back to the original: refuse before decoding.
     */
    private function fitsInMemory(int $width, int $height): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $width * $height * self::BYTES_PER_PIXEL < $limit - memory_get_usage(true);
    }

    /**
     * Phones save a photo sideways and record the turn in EXIF, which GD
     * neither reads nor keeps: without this it would be stored sideways.
     */
    private function applyExifOrientation(GdImage $image, string $absolutePath): GdImage
    {
        $orientation = function_exists('exif_read_data')
            ? (int) ((@exif_read_data($absolutePath) ?: [])['Orientation'] ?? 1)
            : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $degrees = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($degrees === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $degrees, 0);

        return $rotated === false ? $image : $rotated;
    }

    private function fitWithin(GdImage $image, int $maxSide): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longestSide = max($width, $height);

        if ($longestSide <= $maxSide) {
            return $image;
        }

        $newWidth = max(1, (int) round($width * $maxSide / $longestSide));
        $newHeight = max(1, (int) round($height * $maxSide / $longestSide));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
    }

    /** Exactly $width wide (the srcset descriptor promises it), height in proportion. */
    private function scaleToWidth(GdImage $image, int $width): GdImage
    {
        $height = max(1, (int) round(imagesy($image) * $width / imagesx($image)));
        $resized = imagecreatetruecolor($width, $height);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $resized;
    }

    private function toBytes(GdImage $image, int $outputType): ?string
    {
        ob_start();

        $encoded = match ($outputType) {
            IMAGETYPE_WEBP => imagewebp($image, null, self::WEBP_QUALITY),
            IMAGETYPE_JPEG => imagejpeg($image, null, self::JPEG_QUALITY),
            IMAGETYPE_PNG => imagepng($image, null, 9),
            default => false,
        };

        $bytes = (string) ob_get_clean();

        return $encoded && $bytes !== '' ? $bytes : null;
    }
}
