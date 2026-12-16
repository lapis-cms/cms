<?php

declare(strict_types=1);

namespace Lapis\Media;

use Intervention\Image\Interfaces\ImageInterface;

use function is_array;
use function is_numeric;
use function max;
use function min;
use function round;
use function sprintf;

/**
 * Where one image block shows an image: turned clockwise by 90, 180 or 270
 * degrees, then cut to a crop given in shares of the turned image. Kept in
 * the block's value, so two places can show the same upload differently;
 * the upload itself is never changed.
 */
final readonly class Placement
{
    /** The smallest crop side, as a share of the image. */
    public const float MIN_CROP = 0.05;

    /** @param array{x: float, y: float, w: float, h: float}|null $crop */
    private function __construct(
        public int $rotate,
        public ?array $crop,
    ) {}

    /** A placement from a block value's rotate and crop, cleaned (see rotation() and crop()). */
    public static function of(mixed $rotate, mixed $crop): self
    {
        return new self(self::rotation($rotate), self::crop($crop));
    }

    /**
     * Clockwise 90, 180 or 270, else 0 (-90 is 270, 45 is 0).
     *
     * @pure
     */
    public static function rotation(mixed $rotate): int
    {
        $degrees = is_numeric($rotate) ? (int) $rotate : 0;
        $degrees = (($degrees % 360) + 360) % 360;

        return 0 === ($degrees % 90) ? $degrees : 0;
    }

    /**
     * Shares of the turned image, clamped to it (each side at least MIN_CROP),
     * or null for the whole image or a crop without four numbers.
     *
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    public static function crop(mixed $crop): ?array
    {
        $values = [];

        foreach (['x', 'y', 'w', 'h'] as $key) {
            /** @var mixed $v */
            $v = is_array($crop) ? $crop[$key] ?? null : null;

            if (! is_numeric($v)) {
                return null;
            }

            $values[$key] = (float) $v;
        }

        $clamp = static fn (float $v, float $min, float $max): float => round(min(max($v, $min), $max), precision: 3);
        $x = $clamp($values['x'], min: 0.0, max: 1.0 - self::MIN_CROP);
        $y = $clamp($values['y'], min: 0.0, max: 1.0 - self::MIN_CROP);
        $crop = ['x' => $x, 'y' => $y, 'w' => $clamp($values['w'], self::MIN_CROP, 1.0 - $x), 'h' => $clamp($values['h'], self::MIN_CROP, 1.0 - $y)];

        return ['x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0] === $crop ? null : $crop;
    }

    /**
     * Whether the image is turned or cut at all.
     *
     * @mutation-free
     */
    public function transforms(): bool
    {
        return 0 !== $this->rotate || null !== $this->crop;
    }

    /** For variant file names: '' when untouched (the names variants always had), else e.g. -r90-c250-250-500-500 (thousandths). */
    public function key(): string
    {
        $key = 0 === $this->rotate ? '' : "-r{$this->rotate}";
        $c = $this->crop;

        return null === $c ? $key : sprintf('%s-c%d-%d-%d-%d', $key, round($c['x'] * 1000), round($c['y'] * 1000), round($c['w'] * 1000), round($c['h'] * 1000));
    }

    /**
     * The original's focus point moved into the turned, cut image (clamped to it).
     *
     * @param array{0: float, 1: float} $focus
     * @return array{0: float, 1: float}
     */
    public function focus(array $focus): array
    {
        [$x, $y] = $focus;
        [$x, $y] = match ($this->rotate) {
            90 => [1 - $y, $x],
            180 => [1 - $x, 1 - $y],
            270 => [$y, 1 - $x],
            default => [$x, $y],
        };
        $c = $this->crop;

        return null === $c ? [$x, $y] : [min(max(($x - $c['x']) / $c['w'], 0.0), 1.0), min(max(($y - $c['y']) / $c['h'], 0.0), 1.0)];
    }

    /** Turns and cuts the image in place (Intervention 4 rotates clockwise) and returns it. */
    public function apply(ImageInterface $image): ImageInterface
    {
        if (0 !== $this->rotate) {
            $image->rotate($this->rotate);
        }

        $c = $this->crop;

        if (null === $c) {
            return $image;
        }

        $w = $image->width();
        $h = $image->height();

        return $image->crop(max(1, (int) round($c['w'] * $w)), max(1, (int) round($c['h'] * $h)), (int) round($c['x'] * $w), (int) round($c['y'] * $h));
    }
}
