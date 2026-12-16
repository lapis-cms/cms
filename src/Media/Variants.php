<?php

declare(strict_types=1);

namespace Lapis\Media;

use finfo;
use Intervention\Image\Interfaces\ImageInterface;
use Lapis\Content\MediaLibrary;
use Lapis\Paths;
use Lapis\Support\Files;
use RuntimeException;
use Tempest\Container\Singleton;
use Throwable;

use function array_filter;
use function getimagesize;
use function is_file;
use function is_string;
use function max;
use function min;
use function parse_url;
use function pathinfo;
use function rawurldecode;
use function rawurlencode;
use function round;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

use const FILEINFO_MIME_TYPE;
use const PHP_URL_PATH;

/**
 * Image variants made for the place an image is shown in. The original
 * upload stays untouched; pages get variants: the requested size at 1x and
 * 2x, WebP when the server can, cropped around the image's focus point.
 *
 * Variants are files in storage/uploads/_variants, made the first time a
 * page needs them. Their names contain the size and the focus point, so a
 * new size in a template or a moved focus point simply makes new files
 * (`./lapis media:prune` removes the stale ones).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity finds or makes the variants of an image, with the checks that keep a server from running out of memory.
final class Variants
{
    /** The folder under uploads/ the variants are written to. */
    public const string DIR = '_variants';

    /** The site's folders, the media library and the image processor. */
    public function __construct(
        private readonly Paths $paths,
        private readonly MediaLibrary $media,
        private readonly ImageProcessor $images,
    ) {}

    /**
     * @param ?Placement $placement this placement's rotation and crop, made before the resize
     * @return array{src: string, srcset: ?string, width: int, height: int}|null
     *         null: not an uploaded raster image (SVG, GIF, assets, external), or it failed
     */
    // @mago-expect lint:halstead the guard clauses before a variant is made, each with its reason.
    public function sources(string $url, ImageSize $size, ?Placement $placement = null): ?array
    {
        $placement ??= Placement::of(0, null);
        $transform = $placement->key();
        $relative = self::relative($url);

        if (null === $relative) {
            return null;
        }

        $original = $this->paths->uploads($relative);
        $exists = is_file($original);

        if (! $exists) {
            return null;
        }

        $record = $this->media->findByPath($relative);
        $mime = $record['mime'] ?? (string) new finfo(FILEINFO_MIME_TYPE)->file($original);

        $supported = $this->images->supports($mime);

        if (! $supported) {
            return null;
        }

        // Too big for memory_limit (an out-of-memory error cannot be caught): show the original.
        $width = (int) ($record['width'] ?? 0);
        $height = (int) ($record['height'] ?? 0);

        $unknown = 0 === $width || 0 === $height;
        $info = $unknown ? getimagesize($original) : false;

        if (false !== $info) {
            [$width, $height] = $info;
        }

        // Variants made before (by a bigger server or with more memory) are still served.
        // Rotating or cropping holds a second copy of the original, like an EXIF rotation.
        $exifRotation = ImageProcessor::needsRotation($original, $mime);
        $copy = $placement->transforms() || $exifRotation;
        $fits = ImageProcessor::fits($width, $height, self::outputPixels($size, $width, $height), rotate: $copy);
        $usable = $fits ? true : $this->allExist($relative, $size, $transform);

        if (! $usable) {
            return null;
        }

        $focus = $placement->focus([(float) ($record['focus_x'] ?? 0.5), (float) ($record['focus_y'] ?? 0.5)]);
        $webp = $this->images->webp();
        $format = match (true) {
            $webp => 'webp',
            'image/png' === $mime => 'png',
            default => 'jpeg',
        };

        try {
            [$oneFile, $oneUrl] = $this->file($relative, $size, $transform, $focus, $format);
            [$twoFile, $twoUrl] = $this->file($relative, $size->scaled(2), $transform, $focus, $format);

            $isFile = is_file($oneFile);

            if (! $isFile) {
                $this->make($placement->apply($this->images->load($original)), $size, $focus, $format, $oneFile, $twoFile);
            }
        } catch (Throwable) {
            return null;
        }

        $one = ['url' => $oneUrl, ...self::dimensions($oneFile)];
        $twoExists = is_file($twoFile);
        $two = $twoExists ? ['url' => $twoUrl, ...self::dimensions($twoFile)] : null;

        return [
            'src' => $one['url'],
            // A 2x only when the original was big enough to make a bigger one.
            'srcset' => null !== $two && $two['width'] > $one['width'] ? "{$one['url']} 1x, {$two['url']} 2x" : null,
            'width' => $one['width'],
            'height' => $one['height'],
        ];
    }

    /**
     * Pixels of the 2x variant (the biggest one made), capped at the original.
     *
     * @pure
     */
    private static function outputPixels(ImageSize $size, int $width, int $height): int
    {
        $w = min(($size->width ?? $width) * 2, $width);
        $h = min(($size->height ?? $height) * 2, $height);

        return max(1, $w * $h);
    }

    /** Variants made earlier (e.g. before memory_limit was lowered) can still be used. */
    private function allExist(string $relative, ImageSize $size, string $transform): bool
    {
        $files = self::filesOf($this->paths, $relative);
        $key = "--{$size->key()}{$transform}-f";

        return array_filter($files, static fn (string $f): bool => str_contains($f, $key)) !== [];
    }

    /**
     * All variant files of an upload (e.g. to delete them).
     *
     * @return list<string>
     */
    public static function filesOf(Paths $paths, string $relative): array
    {
        $info = pathinfo($relative);
        $dirname = $info['dirname'] ?? '.';
        $dir = $paths->uploads(self::DIR, '.' === $dirname ? '' : $dirname);

        return Files::glob("{$dir}/{$info['filename']}--*");
    }

    /** /uploads/2026/11/a.jpg → 2026/11/a.jpg, or null if not a plain upload URL. */
    public static function relative(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || ! str_starts_with($path, '/uploads/')) {
            return null;
        }

        // Decode before checking for traversal or internal directories (e.g. %2e%2e).
        $relative = rawurldecode(substr($path, strlen('/uploads/')));

        $unsafe =
            '' === $relative
            || str_starts_with($relative, '/')
            || str_contains($relative, '..')
            || str_contains($relative, '\\')
            || str_contains($relative, "\0")
            || str_starts_with($relative, self::DIR . '/')
            || str_contains($relative, '/' . self::DIR . '/');

        return $unsafe ? null : $relative;
    }

    /**
     * The 2x straight from the original, then the 1x from it: the same crop, smaller,
     * and only one copy of the original in memory (it is changed in place). When the
     * original cannot even fill the 1x, there is no 2x: it would be the same file.
     *
     * @param array{0: float, 1: float} $focus
     *
     * @throws RuntimeException the image driver failed
     */
    // @mago-expect lint:excessive-parameter-list the source, size, crop focus, format and both target files of one 1x/2x pair.
    private function make(ImageInterface $image, ImageSize $size, array $focus, string $format, string $oneFile, string $twoFile): void
    {
        $image = $this->images->resize($image, $size->scaled(2), $focus);
        $width = $image->width();
        $height = $image->height();
        $bigger = null !== $size->width && $width > $size->width || null !== $size->height && $height > $size->height;

        if ($bigger) {
            $this->images->save($image, $twoFile, $format, $size->quality);
            $this->images->resize($image, $size, $focus);
        }

        $this->images->save($image, $oneFile, $format, $size->quality);
    }

    /**
     * @param array{0: float, 1: float} $focus
     * @return array{0: string, 1: string} the variant's file and URL
     */
    private function file(string $relative, ImageSize $size, string $transform, array $focus, string $format): array
    {
        $info = pathinfo($relative);
        $name = sprintf('%s--%s%s-f%02d%02d.%s', $info['filename'], $size->key(), $transform, (int) round($focus[0] * 99), (int) round($focus[1] * 99), $format);
        $dirname = $info['dirname'] ?? '.';
        $dir = '.' === $dirname ? '' : "{$dirname}/";

        return [$this->paths->uploads(self::DIR, $dir . $name), '/uploads/' . self::DIR . '/' . $dir . rawurlencode($name)];
    }

    /** @return array{width: int, height: int} */
    private static function dimensions(string $file): array
    {
        $size = getimagesize($file);
        [$width, $height] = false === $size ? [0, 0] : $size;

        return ['width' => (int) $width, 'height' => (int) $height];
    }
}
