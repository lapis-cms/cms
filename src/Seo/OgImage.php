<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Closure;
use Intervention\Image\Geometry\Factories\RectangleFactory;
use Intervention\Image\Typography\FontFactory;
use Lapis\LapisConfig;
use Lapis\Media\ImageProcessor;
use Lapis\Paths;
use RuntimeException;
use Tempest\Container\Singleton;
use Throwable;

use function array_key_last;
use function array_slice;
use function count;
use function hash;
use function is_file;
use function json_encode;
use function max;
use function mb_strimwidth;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_split;
use function round;
use function rtrim;
use function substr;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * A 1200×630 sharing image for pages without one: the site name and the
 * page title on a plain background (colors: lapis.config.php ogImage).
 * A static PNG in storage/uploads/_og, named after its content, made the
 * first time a page needs it.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect draws the generated og:image: text layout and drawing share the font and the sizes.
final readonly class OgImage
{
    /** The folder under uploads/ the images are written to. */
    public const string DIR = '_og';

    /** The width of an og:image, in pixels. */
    private const int WIDTH = 1200;
    /** The height of an og:image, in pixels. */
    private const int HEIGHT = 630;
    /** The space around the text, in pixels. */
    private const int PADDING = 80;

    /** Font sizes in pixels (Intervention's unit): 26 pt for the site name, the title from 76 pt down. */
    private const float SITE_SIZE = 26 / 0.76;

    /** @var list<float> */
    private const array TITLE_SIZES = [76 / 0.76, 66 / 0.76, 58 / 0.76, 50 / 0.76, self::SMALLEST_TITLE];

    /** The smallest title size before it is cut, in pixels. */
    private const float SMALLEST_TITLE = 44 / 0.76;

    /** The site's folders, the config and the image processor. */
    public function __construct(
        private Paths $paths,
        private LapisConfig $config,
        private ImageProcessor $images,
    ) {}

    /** URL of the image, or null when there is none (ogImage: false) or the image driver cannot draw text (GD without FreeType). */
    public function url(string $title, string $siteName): ?string
    {
        $draws = $this->images->drawsText();
        $noImage = ! $draws || trim($title) === '';

        if ($noImage) {
            return null;
        }

        $config = $this->config->ogImage;

        if (! $config instanceof OgImageStyle) {
            return null;
        }

        $style = ['background' => $config->background, 'color' => $config->color, 'accent' => $config->accent];
        $name = substr(hash('xxh128', (string) json_encode([$title, $siteName, $style, 4], JSON_INVALID_UTF8_SUBSTITUTE)), offset: 0, length: 16) . '.png';
        $file = $this->paths->uploads(self::DIR, $name);

        $isFile = is_file($file);

        if (! $isFile) {
            try {
                $this->render($title, $siteName, $style, $file);
            } catch (Throwable) {
                return null;
            }
        }

        return '/uploads/' . self::DIR . '/' . $name;
    }

    /**
     * @param array{background: string, color: string, accent: string} $style
     *
     * @throws RuntimeException the image driver failed
     */
    private function render(string $title, string $siteName, array $style, string $file): void
    {
        $bold = $this->paths->package('resources/og/schibsted-grotesk-700.ttf');
        $medium = $this->paths->package('resources/og/schibsted-grotesk-500.ttf');
        $image = $this->images
            ->canvas(self::WIDTH, self::HEIGHT, $style['background'])
            ->drawRectangle(static fn (RectangleFactory $bar): RectangleFactory => $bar->at(0, self::HEIGHT - 16)->size(self::WIDTH, 16)->background($style['accent']));
        $maxWidth = self::WIDTH - (2 * self::PADDING);
        $text = static fn (string $font, float $size, string $color): Closure => static fn (FontFactory $f): FontFactory => $f
            ->filename($font)
            ->size($size)
            ->color($color)
            ->align('left', 'bottom');

        if ('' !== $siteName) {
            $image->text(mb_strimwidth($siteName, start: 0, width: 60, trim_marker: '…'), self::PADDING, self::PADDING + 26, $text($medium, self::SITE_SIZE, $style['accent']));
        }

        // The biggest size at which the title fits in three lines (the smallest when none does).
        $size = self::SMALLEST_TITLE;
        $lines = [];

        foreach (self::TITLE_SIZES as $size) {
            $lines = $this->wrap($title, $bold, $size, $maxWidth);

            if (count($lines) <= 3) {
                break;
            }
        }

        $lines = array_slice($lines, offset: 0, length: 3);
        $lineHeight = (int) round($size * 0.76 * 1.3); // room for Hungarian accents above the next line
        $y = (int) (self::HEIGHT - 16 - self::PADDING - ($lineHeight * (count($lines) - 1)));

        foreach ($lines as $line) {
            $image->text($line, self::PADDING, $y, $text($bold, $size, $style['color']));
            $y += $lineHeight;
        }

        $this->images->save($image, $file, 'png', 100);
    }

    /** @return list<string> */
    private function wrap(string $text, string $font, float $size, int $maxWidth): array
    {
        $lines = [];
        $line = '';

        // A dash stays at the end of the line, never starts one.
        $words = [];

        $split = preg_split('/\s+/u', trim($text));

        foreach (false === $split ? [] : $split as $word) {
            $last = array_key_last($words);

            $dash = null !== $last && preg_match('/^[–—-]$/u', $word);

            if ($dash) {
                $words[$last] .= " {$word}";

                continue;
            }

            $words[] = $word;
        }

        foreach ($words as $word) {
            $candidate = '' === $line ? $word : "{$line} {$word}";
            $fits = '' === $line || $this->images->textWidth($candidate, $font, $size) <= $maxWidth;

            if ($fits) {
                $line = $candidate;

                continue;
            }

            $lines[] = $line;
            $line = $word;
        }

        if ('' !== $line) {
            $lines[] = $line;
        }

        // Too many lines at the smallest size: the third one ends with an ellipsis.
        if (count($lines) > 3) {
            $third = $lines[2] ?? '';
            $lines[2] = rtrim(mb_substr($third, start: 0, length: max(1, mb_strlen($third) - 2))) . '…';
        }

        return $lines;
    }
}
