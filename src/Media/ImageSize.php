<?php

declare(strict_types=1);

namespace Lapis\Media;

use InvalidArgumentException;
use Lapis\SiteCodeWasInvalid;

use function floor;
use function in_array;
use function max;
use function min;
use function preg_match;
use function trim;

/**
 * The size a place (an image block) needs: `size="440x528"`, `size="800"`
 * (width only), `size="x300"` (height only), or a name from
 * lapis.config.php imageSizes. fit: cover (crop to fill, around the focus
 * point) or contain (fit inside, keep the ratio).
 */
// @mago-expect lint:cyclomatic-complexity parses and scales a size: small methods over the same three numbers.
final readonly class ImageSize
{
    /** The longest side an image size may have, in pixels. */
    public const int MAX = 6000;

    /** A size outside 1–6000 px, or a fit other than cover and contain, is a bug in the site's code (SiteCodeWasInvalid). */
    public function __construct(
        public ?int $width,
        public ?int $height,
        public string $fit = 'cover',
        public int $quality = 82,
    ) {
        if (null === $width && null === $height || ($width ?? 1) < 1 || ($height ?? 1) < 1 || ($width ?? 0) > self::MAX || ($height ?? 0) > self::MAX) {
            throw new SiteCodeWasInvalid('Invalid image size.');
        }

        if (! in_array($fit, ['cover', 'contain'], strict: true)) {
            throw new SiteCodeWasInvalid("Invalid fit: {$fit} (cover or contain)");
        }
    }

    /**
     * @param array<string, self> $named lapis.config.php imageSizes
     *
     * @throws InvalidArgumentException a size that is neither WxH nor a name
     */
    public static function parse(string $size, ?string $fit, array $named, int $quality = 82): self
    {
        $n = $named[$size] ?? null;

        if (null !== $n) {
            return null === $fit ? $n : new self($n->width, $n->height, $fit, $n->quality);
        }

        $m = [];

        $parsed = 1 === preg_match('/^(\d+)?(?:x(\d+))?$/', trim($size), $m);
        $invalid = ! $parsed || ($m[1] ?? '') === '' && ($m[2] ?? '') === '';

        if ($invalid) {
            throw new InvalidArgumentException("Unknown image size \"{$size}\": use 440x528, 800, x300 or a name from imageSizes.");
        }

        $w = $m[1] ?? '';
        $h = $m[2] ?? '';
        $width = '' === $w ? null : (int) $w;
        $height = '' === $h ? null : (int) $h;

        // One dimension only: nothing to crop.
        return new self($width, $height, null !== $width && null !== $height ? $fit ?? 'cover' : 'contain', $quality);
    }

    /** The same size times $factor (for 2x screens), at most 6000 px on its longer side, in the same proportions. */
    public function scaled(int $factor): self
    {
        $factor = min($factor, self::MAX / max($this->width ?? 1, $this->height ?? 1));
        $scale = static fn (?int $px): ?int => null === $px ? null : max(1, (int) floor($px * $factor));

        return new self($scale($this->width), $scale($this->height), $this->fit, $this->quality);
    }

    /** The size as part of a variant's file name. */
    public function key(): string
    {
        return ($this->width ?? '') . 'x' . ($this->height ?? '') . '-' . $this->fit . '-q' . $this->quality;
    }
}
