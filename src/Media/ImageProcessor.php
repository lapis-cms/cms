<?php

declare(strict_types=1);

namespace Lapis\Media;

use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\DriverException;
use Intervention\Image\Exceptions\InvalidArgumentException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Intervention\Image\Typography\Font;
use RuntimeException;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Throwable;

use function bin2hex;
use function exif_read_data;
use function floor;
use function function_exists;
use function in_array;
use function ini_get;
use function is_array;
use function is_file;
use function max;
use function memory_get_usage;
use function min;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function round;
use function set_error_handler;
use function strtolower;
use function substr;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;
use function unlink;

/**
 * Images through Intervention Image (its Tempest integration: GD, or Imagick
 * with IMAGE_DRIVER): read upright (EXIF orientation applied), resize or crop
 * around a focus point, save as WebP (or the original format) without any
 * metadata, GPS included. What Lapis adds: whether an image fits in
 * memory_limit, checked before it is opened.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods the image driver's edge: capabilities, memory limits, rotation and resizing.
final class ImageProcessor
{
    /** The image types variants are made of. */
    public const array RASTER = ['image/jpeg', 'image/png', 'image/webp'];

    /** Resolved on first use: without ext-gd (or the driver IMAGE_DRIVER names) there is none. */
    private ?ImageManager $manager = null;

    /** Whether manager() has looked for an image driver. */
    private bool $resolved = false;

    /** The container the image driver is made with. */
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * Fitted to measurements (3 variants each): 12 MP → 70.5 MB, 24 MP → 114.5 MB,
     * 48.8 MP → 212 MB peak. 4.2 bytes per pixel of source and output plus the
     * reserve estimates slightly above each of them.
     */
    private const float BYTES_PER_PIXEL = 4.2;

    /** Headroom for the encoders and PHP itself. */
    private const int RESERVE = 8 * 1024 * 1024;

    /** Tests set the free memory (bytes) instead of reading memory_limit. */
    public static ?int $availableOverride = null;

    /**
     * Whether an image of this size can be processed within memory_limit.
     * A PHP out-of-memory error cannot be caught, so this is checked first.
     *
     * @param int $outputPixels the largest image made from it (e.g. a 2000 px wide variant)
     */
    // @mago-expect lint:no-boolean-flag-parameter the rotation is a fact about the image, called with rotate: true.
    public static function fits(int $width, int $height, int $outputPixels = 4_000_000, bool $rotate = false): bool
    {
        $available = self::available();

        if (null === $available) {
            return true;
        }

        $source = $width * $height;
        $needed = ((($source * ($rotate ? 2 : 1)) + $outputPixels) * self::BYTES_PER_PIXEL) + self::RESERVE;

        return $needed <= $available;
    }

    /** The largest image (megapixels) this server can process now, or null when there is no limit. */
    public static function maxMegapixels(int $outputPixels = 4_000_000, ?int $available = null): ?float
    {
        $available ??= self::available();

        return null === $available ? null : max(0.0, ((($available - self::RESERVE) / self::BYTES_PER_PIXEL) - $outputPixels) / 1_000_000);
    }

    /** Free bytes in a typical web request (with OPcache a request uses about 3 MB), for reports like doctor. */
    public static function availableInWebRequest(): ?int
    {
        $limit = self::bytes(ini_get('memory_limit'));

        return $limit <= 0 ? null : $limit - (4 * 1024 * 1024);
    }

    /** Free bytes under memory_limit, or null for no limit. */
    public static function available(): ?int
    {
        if (null !== self::$availableOverride) {
            return self::$availableOverride;
        }

        $limit = self::bytes(ini_get('memory_limit'));

        return $limit <= 0 ? null : $limit - memory_get_usage();
    }

    /** A php.ini size (128M, 1G, -1) in bytes. */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * (1024 ** 3),
            'm' => $number * (1024 ** 2),
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** A JPEG whose EXIF asks for a rotation (the rotated copy needs memory too). Reads only the header. */
    public static function needsRotation(string $file, string $mime): bool
    {
        if ('image/jpeg' !== $mime || ! function_exists('exif_read_data')) {
            return false;
        }

        // A file with broken EXIF data warns; it is no reason to stop, the image is shown as it is.
        set_error_handler(static fn (): bool => true);

        try {
            $exif = exif_read_data($file);
        } finally {
            restore_error_handler();
        }

        return is_array($exif) && (int) ($exif['Orientation'] ?? 1) > 1;
    }

    /** A raster type the image driver reads and writes (none without a driver: the original is shown). */
    public function supports(string $mime): bool
    {
        return in_array($mime, self::RASTER, strict: true) && (bool) $this->manager()?->driver->supports($mime);
    }

    /** Whether the driver can write WebP. */
    public function webp(): bool
    {
        return (bool) $this->manager()?->driver->supports('image/webp');
    }

    /** Whether the driver can write AVIF. */
    public function avif(): bool
    {
        return (bool) $this->manager()?->driver->supports('image/avif');
    }

    /** The driver's name for doctor (GD, Imagick…), null without one. */
    public function driver(): ?string
    {
        return $this->manager()?->driver->id();
    }

    /** Whether text can be drawn: GD needs FreeType for a font file. */
    public function drawsText(): bool
    {
        $driver = $this->driver();

        return null !== $driver && ('GD' !== $driver || function_exists('imagettftext'));
    }

    /**
     * An empty image of this size, filled with $color.
     *
     * @throws RuntimeException no image driver
     */
    public function canvas(int $width, int $height, string $color): ImageInterface
    {
        try {
            return $this->images()->createImage($width, $height)->fill($color);
        } catch (DriverException|InvalidArgumentException $e) {
            throw new RuntimeException("Cannot make a {$width}×{$height} image.", previous: $e);
        }
    }

    /**
     * How wide $text is, in pixels, in this font file at $size pixels.
     *
     * @throws RuntimeException no image driver
     */
    public function textWidth(string $text, string $font, float $size): int
    {
        return $this->images()->driver->fontProcessor()->boxSize($text, new Font($font, $size))->width();
    }

    /** Intervention's ImageManager (its driver is a property of the class, not of the interface), or null. */
    private function manager(): ?ImageManager
    {
        if (! $this->resolved) {
            $this->resolved = true;

            try {
                $manager = $this->container->get(ImageManagerInterface::class);
                $this->manager = $manager instanceof ImageManager ? $manager : null;
            } catch (Throwable) {
                $this->manager = null; // no ext-gd, or an IMAGE_DRIVER that cannot load
            }
        }

        return $this->manager;
    }

    /** @throws RuntimeException */
    private function images(): ImageManager
    {
        return $this->manager() ?? throw new RuntimeException('No image driver: install ext-gd (or ext-imagick with IMAGE_DRIVER).');
    }

    /**
     * The image, upright.
     *
     * @throws RuntimeException
     */
    public function load(string $file): ImageInterface
    {
        try {
            return $this->images()->decodePath($file);
        } catch (Throwable $e) {
            throw new RuntimeException("Cannot read image: {$file}", previous: $e);
        }
    }

    /**
     * Resizes the image in place (no copy: an original can be big) and returns it.
     * Never upscales: a 2x request for a small original gives the original size.
     *
     * @param array{0: float, 1: float} $focus 0..1 from the left / top
     */
    // @mago-expect lint:halstead the crop and fit arithmetic of one resize, kept in one place to be read with its comments.
    public function resize(ImageInterface $image, ImageSize $size, array $focus = [0.5, 0.5]): ImageInterface
    {
        if ('contain' === $size->fit || null === $size->width || null === $size->height) {
            return $image->scaleDown($size->width, $size->height);
        }

        // cover: the largest crop with the target ratio, centred on the focus point.
        $sw = $image->width();
        $sh = $image->height();
        $ratio = $size->width / $size->height;
        [$cw, $ch] = ($sw / $sh) > $ratio ? [$sh * $ratio, $sh] : [$sw, $sw / $ratio];
        $cx = min(max(($focus[0] * $sw) - ($cw / 2), 0), $sw - $cw);
        $cy = min(max(($focus[1] * $sh) - ($ch / 2), 0), $sh - $ch);
        $w = max(1, min($size->width, (int) floor($cw)));
        $h = max(1, (int) round($w / $ratio));
        // Scaled first, then cut: the crop is made from the small image, so memory holds
        // the original and something near the output, never two originals.
        $scale = $w / $cw;

        return $image
            ->resize(max($w, (int) round($sw * $scale)), max($h, (int) round($sh * $scale)))
            ->crop($w, $h, (int) round($cx * $scale), (int) round($cy * $scale));
    }

    /**
     * Saves as $format ('webp', 'avif', 'jpeg', 'png'), without metadata, atomically.
     *
     * @throws RuntimeException
     */
    public function save(ImageInterface $image, string $file, string $format, int $quality): void
    {
        create_directory_for_file($file, permissions: 0o775);
        $tmp = $file . '.' . bin2hex(random_bytes(3)) . '.tmp';

        try {
            $image->encode(match ($format) {
                'webp' => new WebpEncoder($quality, strip: true),
                'avif' => new AvifEncoder($quality, strip: true),
                'png' => new PngEncoder(strip: true),
                default => new JpegEncoder($quality, strip: true),
            })->save($tmp);
        } catch (Throwable $e) {
            is_file($tmp) && unlink($tmp);

            throw new RuntimeException("Cannot write image: {$file}", previous: $e);
        }

        // Atomic: a parallel request never sees half a file.
        rename($tmp, $file);
    }
}
