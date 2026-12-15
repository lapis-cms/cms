<?php

declare(strict_types=1);

namespace Lapis\Seo;

use function abs;
use function array_key_exists;
use function explode;
use function hexdec;
use function is_numeric;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function round;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Pure-PHP WCAG 2.1 color parsing, relative luminance and contrast ratio calculator.
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods CSS color parsing (#hex, rgb/rgba, named) and WCAG 2.1 contrast math.
final readonly class Contrast
{
    /** WCAG 2.1 AA minimum contrast ratio for normal text. */
    public const float AA_NORMAL = 4.5;

    /** WCAG 2.1 AA minimum contrast ratio for large text. */
    public const float AA_LARGE = 3.0;

    /**
     * Standard CSS named colors mapped to [r, g, b].
     *
     * @var array<string, array{0: int, 1: int, 2: int}>
     */
    private const array NAMED = [
        'aqua' => [0, 255, 255],
        'black' => [0, 0, 0],
        'blue' => [0, 0, 255],
        'cyan' => [0, 255, 255],
        'darkgray' => [169, 169, 169],
        'darkgrey' => [169, 169, 169],
        'dimgray' => [105, 105, 105],
        'dimgrey' => [105, 105, 105],
        'fuchsia' => [255, 0, 255],
        'gray' => [128, 128, 128],
        'green' => [0, 128, 0],
        'grey' => [128, 128, 128],
        'ivory' => [255, 255, 240],
        'lightgray' => [211, 211, 211],
        'lightgrey' => [211, 211, 211],
        'lime' => [0, 255, 0],
        'magenta' => [255, 0, 255],
        'maroon' => [128, 0, 0],
        'navy' => [0, 0, 128],
        'olive' => [128, 128, 0],
        'orange' => [255, 165, 0],
        'purple' => [128, 0, 128],
        'red' => [255, 0, 0],
        'silver' => [192, 192, 192],
        'teal' => [0, 128, 128],
        'white' => [255, 255, 255],
        'whitesmoke' => [245, 245, 245],
        'yellow' => [255, 255, 0],
    ];

    /**
     * Parses a CSS color string (#hex, rgb/rgba, or named color) into an [r, g, b] tuple.
     * Returns null when the value is transparent, semi-transparent, or unsupported.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    public static function parse(string $color): ?array
    {
        $normalized = strtolower(trim($color));

        if ('' === $normalized || 'transparent' === $normalized || 'inherit' === $normalized || 'currentcolor' === $normalized) {
            return null;
        }

        if (array_key_exists($normalized, self::NAMED)) {
            return self::NAMED[$normalized];
        }

        if (str_starts_with($normalized, '#')) {
            return self::parseHex(substr($normalized, offset: 1));
        }

        if (str_starts_with($normalized, 'rgb')) {
            return self::parseRgb($normalized);
        }

        return null;
    }

    /**
     * WCAG 2.1 relative luminance for an sRGB color (0.0 = black, 1.0 = white).
     */
    public static function luminance(int $red, int $green, int $blue): float
    {
        return (0.2126 * self::linearize($red)) + (0.7152 * self::linearize($green)) + (0.0722 * self::linearize($blue));
    }

    /**
     * WCAG 2.1 contrast ratio between two CSS color strings (1.0 to 21.0), or null if either cannot be parsed.
     */
    public static function ratio(string $foreground, string $background): ?float
    {
        $fg = self::parse($foreground);
        $bg = self::parse($background);

        if (null === $fg || null === $bg) {
            return null;
        }

        $l1 = self::luminance($fg[0], $fg[1], $fg[2]);
        $l2 = self::luminance($bg[0], $bg[1], $bg[2]);

        $lighter = max($l1, $l2);
        $darker = min($l1, $l2);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * Whether two CSS color strings meet the minimum WCAG contrast ratio (default: 4.5:1 AA).
     */
    public static function passes(string $foreground, string $background, float $minimum = self::AA_NORMAL): ?bool
    {
        $ratio = self::ratio($foreground, $background);

        return null === $ratio ? null : $ratio >= $minimum;
    }

    /**
     * Extracts a foreground + background color pair from an inline CSS style string when both are present and parseable.
     *
     * @return array{foreground: string, background: string}|null
     */
    public static function extractInlinePair(string $style): ?array
    {
        $foreground = null;
        $background = null;

        foreach (explode(';', $style) as $declaration) {
            if (! str_contains($declaration, ':')) {
                continue;
            }

            $parts = explode(':', $declaration, limit: 2);
            $rawValue = $parts[1] ?? null;

            if (null === $rawValue) {
                continue;
            }

            $name = strtolower(trim($parts[0]));
            $value = trim((string) preg_replace('/\s*!important\s*$/i', replacement: '', subject: trim($rawValue)));

            if ('color' === $name) {
                $parsed = self::parse($value);

                if (null !== $parsed) {
                    $foreground = $value;
                }
            }

            if ('background-color' === $name) {
                $parsed = self::parse($value);

                if (null !== $parsed) {
                    $background = $value;
                }
            }

            if ('background' === $name) {
                $bgColor = self::extractColorFromShorthand($value);

                if (null !== $bgColor) {
                    $background = $bgColor;
                }
            }
        }

        if (null === $foreground || null === $background) {
            return null;
        }

        return ['foreground' => $foreground, 'background' => $background];
    }

    /** Converts a single 0–255 sRGB channel to linear light. */
    private static function linearize(int $channel): float
    {
        $srgb = max(0, min(255, $channel)) / 255.0;

        return $srgb <= 0.040_45 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
    }

    /**
     * Parses a hex string without the leading '#'.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function parseHex(string $hex): ?array
    {
        $valid = 1 === preg_match('/^[0-9a-f]+$/', $hex);

        if (! $valid) {
            return null;
        }

        $len = strlen($hex);

        if (3 === $len || 4 === $len) {
            if (4 === $len && 'f' !== $hex[3]) {
                return null;
            }

            return [
                (int) hexdec(str_repeat($hex[0], times: 2)),
                (int) hexdec(str_repeat($hex[1], times: 2)),
                (int) hexdec(str_repeat($hex[2], times: 2)),
            ];
        }

        if (6 === $len || 8 === $len) {
            if (8 === $len && 'ff' !== substr($hex, offset: 6, length: 2)) {
                return null;
            }

            return [
                (int) hexdec(substr($hex, offset: 0, length: 2)),
                (int) hexdec(substr($hex, offset: 2, length: 2)),
                (int) hexdec(substr($hex, offset: 4, length: 2)),
            ];
        }

        return null;
    }

    /**
     * Parses rgb(...) or rgba(...) with comma or space syntax.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function parseRgb(string $value): ?array
    {
        $matches = [];
        $matched = 1 === preg_match('/^rgba?\(\s*([0-9.%]+)\s*[,\s]\s*([0-9.%]+)\s*[,\s]\s*([0-9.%]+)(?:\s*[,\/]\s*([0-9.%]+))?\s*\)$/', $value, $matches);

        if (! $matched) {
            return null;
        }

        if (array_key_exists(4, $matches) && '' !== $matches[4]) {
            $alpha = self::parseAlpha($matches[4]);

            if (null === $alpha || abs($alpha - 1.0) > 0.001) {
                return null;
            }
        }

        $red = self::parseChannel($matches[1]);
        $green = self::parseChannel($matches[2]);
        $blue = self::parseChannel($matches[3]);

        if (null === $red || null === $green || null === $blue) {
            return null;
        }

        return [$red, $green, $blue];
    }

    /** Parses a single RGB channel (0–255 or 0%–100%). */
    private static function parseChannel(string $part): ?int
    {
        if (str_ends_with($part, '%')) {
            $raw = substr($part, offset: 0, length: -1);

            if (! is_numeric($raw)) {
                return null;
            }

            $percent = (float) $raw;

            return $percent >= 0.0 && $percent <= 100.0 ? (int) round(($percent / 100.0) * 255.0) : null;
        }

        if (! is_numeric($part)) {
            return null;
        }

        $number = (float) $part;

        return $number >= 0.0 && $number <= 255.0 ? (int) round($number) : null;
    }

    /** Parses an alpha value (0–1 or 0%–100%). */
    private static function parseAlpha(string $part): ?float
    {
        if (str_ends_with($part, '%')) {
            $raw = substr($part, offset: 0, length: -1);

            if (! is_numeric($raw)) {
                return null;
            }

            $percent = (float) $raw;

            return $percent >= 0.0 && $percent <= 100.0 ? $percent / 100.0 : null;
        }

        if (! is_numeric($part)) {
            return null;
        }

        $number = (float) $part;

        return $number >= 0.0 && $number <= 1.0 ? $number : null;
    }

    /** Finds a parseable color token inside a CSS `background:` shorthand value. */
    private static function extractColorFromShorthand(string $value): ?string
    {
        $direct = self::parse($value);

        if (null !== $direct) {
            return $value;
        }

        $matches = [];
        preg_match_all('/rgba?\([^)]*\)|#[0-9a-fA-F]{3,8}|\b[a-zA-Z]+\b/', $value, $matches);
        $candidates = $matches[0] ?? [];

        foreach ($candidates as $candidate) {
            $parsed = self::parse($candidate);

            if (null !== $parsed) {
                return $candidate;
            }
        }

        return null;
    }
}
