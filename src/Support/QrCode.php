<?php

declare(strict_types=1);

namespace Lapis\Support;

use InvalidArgumentException;

use function abs;
use function array_fill;
use function array_shift;
use function array_slice;
use function bindec;
use function count;
use function decbin;
use function implode;
use function intdiv;
use function max;
use function min;
use function ord;
use function preg_match_all;
use function str_pad;
use function str_repeat;
use function str_split;
use function strlen;
use function substr;

use const PHP_INT_MAX;
use const STR_PAD_LEFT;

/**
 * @internal A QR code as an SVG, made here: byte mode, error correction level L, versions 1 to 10
 * (up to 271 bytes), the mask with the lowest penalty. No library, no network: what the editor shows
 * for an authenticator app's otpauth:// address.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the QR standard's steps, each one a small static method of one encoder.
// @mago-expect analysis:possibly-undefined-int-array-index,possibly-null-operand,possibly-null-argument,possibly-null-array-access,possibly-null-iterator,possibly-invalid-argument,invalid-return-statement the version tables and the module matrix are indexed by computed positions; the bounds follow from the version, and the tests decode every version with an independent reader.
final class QrCode
{
    /** Data codewords of each version (index 0 is version 1), level L. */
    private const array DATA = [19, 34, 55, 80, 108, 136, 156, 194, 232, 274];

    /** Error correction codewords per block of each version, level L. */
    private const array EC = [7, 10, 15, 20, 26, 18, 20, 24, 30, 18];

    /** Blocks of each version, level L. */
    private const array BLOCKS = [1, 1, 1, 1, 1, 2, 2, 2, 2, 4];

    /** Alignment pattern centres of each version. */
    private const array ALIGN = [[], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];

    /** The quiet zone around the code, in modules (the standard says 4). */
    private const int QUIET = 4;

    /**
     * Powers of 2 in GF(256) (primitive polynomial 0x11D), twice around so a sum of logs needs no modulo.
     *
     * @var array<int, int>
     */
    private static array $exp = [];

    /**
     * Logarithms in GF(256).
     *
     * @var array<int, int>
     */
    private static array $log = [];

    /**
     * The code as an SVG image (dark modules on a transparent ground, scaled by the viewer).
     *
     * @throws InvalidArgumentException the text is longer than 271 bytes
     */
    public static function svg(string $text, string $label = ''): string
    {
        $matrix = self::matrix($text);
        $size = count($matrix);
        $total = $size + (2 * self::QUIET);
        $path = '';

        foreach ($matrix as $y => $row) {
            for ($x = 0; $x < $size; $x++) {
                if (! $row[$x]) {
                    continue;
                }

                $start = $x;

                while (($x + 1) < $size && $row[$x + 1]) {
                    $x++;
                }

                $path .= 'M' . ($start + self::QUIET) . ' ' . ($y + self::QUIET) . 'h' . ($x - $start + 1) . 'v1h-' . ($x - $start + 1) . 'z';
            }
        }

        $title = '' === $label ? '' : '<title>' . Html::e($label) . '</title>';

        return (
            "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$total} {$total}\" shape-rendering=\"crispEdges\" role=\"img\">{$title}"
            . "<rect width=\"{$total}\" height=\"{$total}\" fill=\"#fff\"/><path d=\"{$path}\" fill=\"#000\"/></svg>"
        );
    }

    /**
     * The modules, true for a dark one, row by row (no quiet zone). $mask forces a mask pattern (0 to 7), for tests.
     *
     * @return list<list<bool>>
     *
     * @throws InvalidArgumentException the text is longer than 271 bytes
     */
    public static function matrix(string $text, ?int $mask = null): array
    {
        $length = strlen($text);
        $version = 1;

        while ($version <= 10 && $length > (self::DATA[$version - 1] - ($version < 10 ? 2 : 3))) {
            $version++;
        }

        if ($version > 10) {
            throw new InvalidArgumentException('The text is too long for a QR code of this size.');
        }

        $size = 17 + (4 * $version);
        [$base, $function] = self::frame($version, $size);
        $bits = self::bits(self::codewords($text, $version));

        $best = null;
        $bestScore = PHP_INT_MAX;

        foreach (null === $mask ? [0, 1, 2, 3, 4, 5, 6, 7] : [$mask] as $candidate) {
            $modules = self::place($base, $function, $bits, $size, $candidate);
            self::formatBits($modules, $size, $candidate);
            $score = self::penalty($modules, $size);

            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $modules;
            }
        }

        /** @var list<list<bool>> $best */
        return $best;
    }

    /**
     * The function patterns (finders, timing, alignment, version) and which modules they own.
     *
     * @return array{0: list<list<bool>>, 1: list<list<bool>>}
     */
    // @mago-expect lint:halstead the standard's fixed patterns drawn one after the other.
    private static function frame(int $version, int $size): array
    {
        $modules = array_fill(start_index: 0, count: $size, value: array_fill(start_index: 0, count: $size, value: false));
        $function = $modules;
        $set = static function (int $x, int $y, bool $dark) use (&$modules, &$function): void {
            $modules[$y][$x] = $dark;
            $function[$y][$x] = true;
        };

        for ($i = 0; $i < $size; $i++) {
            $set(x: 6, y: $i, dark: 0 === ($i % 2));
            $set(x: $i, y: 6, dark: 0 === ($i % 2));
        }

        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $distance = max(abs($dx), abs($dy));
                    $x = $cx + $dx;
                    $y = $cy + $dy;

                    if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                        $set($x, $y, 2 !== $distance && 4 !== $distance);
                    }
                }
            }
        }

        $centres = self::ALIGN[$version - 1];
        $last = count($centres) - 1;

        foreach ($centres as $i => $cx) {
            foreach ($centres as $j => $cy) {
                if (0 === $i && (0 === $j || $last === $j) || $last === $i && 0 === $j) {
                    continue; // under a finder
                }

                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, 1 !== max(abs($dx), abs($dy)));
                    }
                }
            }
        }

        // The format bits' places (written per mask), and the version bits from version 7.
        for ($i = 0; $i < 9; $i++) {
            if (6 === $i) {
                continue; // the timing lines run through here
            }

            $set(x: 8, y: $i, dark: false);
            $set(x: $i, y: 8, dark: false);
        }

        for ($i = 0; $i < 8; $i++) {
            $set(x: $size - 1 - $i, y: 8, dark: false);
            $set(x: 8, y: $size - 1 - $i, dark: false);
        }

        $set(x: 8, y: $size - 8, dark: true);

        if ($version >= 7) {
            $remainder = $version;

            for ($i = 0; $i < 12; $i++) {
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            }

            $info = ($version << 12) | $remainder;

            for ($i = 0; $i < 18; $i++) {
                $a = $size - 11 + ($i % 3);
                $b = intdiv(num1: $i, num2: 3);
                $set($a, $b, 1 === (($info >> $i) & 1));
                $set($b, $a, 1 === (($info >> $i) & 1));
            }
        }

        return [$modules, $function];
    }

    /**
     * The message as data codewords, with error correction, in the order they are placed.
     *
     * @return list<int>
     */
    // @mago-expect lint:halstead the standard's data and error correction layout, in one place to be read against it.
    private static function codewords(string $text, int $version): array
    {
        $capacity = self::DATA[$version - 1];
        $bits = '0100' . self::binary(strlen($text), $version < 10 ? 8 : 16);

        foreach (str_split($text) as $char) {
            $bits .= self::binary(ord($char), 8);
        }

        $bits .= str_repeat('0', min(4, ($capacity * 8) - strlen($bits)));
        $bits .= str_repeat('0', (8 - (strlen($bits) % 8)) % 8);

        $data = [];

        for ($i = 0, $n = strlen($bits); $i < $n; $i += 8) {
            $data[] = (int) bindec(substr($bits, $i, length: 8));
        }

        for ($pad = 0xEC; count($data) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $data[] = $pad;
        }

        self::tables();
        $blocks = self::BLOCKS[$version - 1];
        $short = $blocks - ($capacity % $blocks);
        $per = intdiv($capacity, $blocks);
        $generator = self::generator(self::EC[$version - 1]);
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;

        for ($b = 0; $b < $blocks; $b++) {
            $block = array_slice($data, $offset, $per + ($b < $short ? 0 : 1));
            $offset += count($block);
            $dataBlocks[] = $block;
            $ecBlocks[] = self::remainder($block, $generator);
        }

        $out = [];

        for ($i = 0; $i <= $per; $i++) {
            foreach ($dataBlocks as $block) {
                if (count($block) <= $i) {
                    continue;
                }

                $out[] = $block[$i];
            }
        }

        for ($i = 0; $i < self::EC[$version - 1]; $i++) {
            foreach ($ecBlocks as $block) {
                $out[] = $block[$i];
            }
        }

        return $out;
    }

    /**
     * The codewords as bits, the remainder bits (0) left to the placing.
     *
     * @param list<int> $codewords
     * @return list<bool>
     */
    private static function bits(array $codewords): array
    {
        $bits = [];

        foreach ($codewords as $word) {
            for ($i = 7; $i >= 0; $i--) {
                $bits[] = 1 === (($word >> $i) & 1);
            }
        }

        return $bits;
    }

    /**
     * The data in the free modules, zig-zag from the bottom right, with a mask.
     *
     * @param list<list<bool>> $modules
     * @param list<list<bool>> $function
     * @param list<bool> $bits
     * @return list<list<bool>>
     */
    private static function place(array $modules, array $function, array $bits, int $size, int $mask): array
    {
        $i = 0;
        $total = count($bits);

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if (6 === $right) {
                $right = 5;
            }

            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $y = 0 === (($right + 1) & 2) ? $size - 1 - $vert : $vert;

                    if ($function[$y][$x]) {
                        continue;
                    }

                    $dark = $i < $total && $bits[$i];
                    $i++;
                    $modules[$y][$x] = $dark !== self::masked($mask, $x, $y);
                }
            }
        }

        return $modules;
    }

    /** Whether the mask pattern flips this module. */
    private static function masked(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => 0 === (($x + $y) % 2),
            1 => 0 === ($y % 2),
            2 => 0 === ($x % 3),
            3 => 0 === (($x + $y) % 3),
            4 => 0 === ((intdiv(num1: $x, num2: 3) + intdiv(num1: $y, num2: 2)) % 2),
            5 => 0 === ((($x * $y) % 2) + (($x * $y) % 3)),
            6 => 0 === (((($x * $y) % 2) + (($x * $y) % 3)) % 2),
            default => 0 === (((($x + $y) % 2) + (($x * $y) % 3)) % 2),
        };
    }

    /**
     * Writes the 15 format bits (level L, the mask) twice, next to the finders.
     *
     * @param list<list<bool>> $modules
     */
    private static function formatBits(array &$modules, int $size, int $mask): void
    {
        $data = (1 << 3) | $mask; // level L is 01
        $remainder = $data;

        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }

        $bits = (($data << 10) | $remainder) ^ 0x5412;
        $bit = static fn (int $i): bool => 1 === (($bits >> $i) & 1);

        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = $bit($i);
        }

        $modules[7][8] = $bit(6);
        $modules[8][8] = $bit(7);
        $modules[8][7] = $bit(8);

        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = $bit($i);
        }

        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 1 - $i] = $bit($i);
        }

        for ($i = 8; $i < 15; $i++) {
            $modules[$size - 15 + $i][8] = $bit($i);
        }
    }

    /**
     * How hard the pattern is to read (the standard's four rules): lower is better.
     *
     * @param list<list<bool>> $modules
     */
    // @mago-expect lint:halstead the standard's four penalty rules, in one place to be read against it.
    private static function penalty(array $modules, int $size): int
    {
        $score = 0;
        $dark = 0;

        for ($y = 0; $y < $size; $y++) {
            $row = '';
            $column = '';

            for ($x = 0; $x < $size; $x++) {
                $row .= $modules[$y][$x] ? '1' : '0';
                $column .= $modules[$x][$y] ? '1' : '0';
                $dark += $modules[$y][$x] ? 1 : 0;

                if ($x < ($size - 1) && $y < ($size - 1)) {
                    $same = $modules[$y][$x] === $modules[$y][$x + 1] && $modules[$y][$x] === $modules[$y + 1][$x] && $modules[$y][$x] === $modules[$y + 1][$x + 1];
                    $score += $same ? 3 : 0;
                }
            }

            foreach ([$row, $column] as $line) {
                $score += (int) preg_match_all('/(?:0{5,}|1{5,})/', $line, $runs) * 3;
                $score += strlen(implode('', $runs[0])) - (5 * count($runs[0]));
                $score += 40 * (int) preg_match_all('/(?=(?:10111010000|00001011101))/', $line);
            }
        }

        return $score + (10 * (int) (abs(($dark * 20) - ($size * $size * 10)) / ($size * $size)));
    }

    /** A number as $width bits. */
    private static function binary(int $number, int $width): string
    {
        return str_pad(decbin($number), $width, pad_string: '0', pad_type: STR_PAD_LEFT);
    }

    /** The GF(256) tables. */
    private static function tables(): void
    {
        if ([] !== self::$exp) {
            return;
        }

        $x = 1;

        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$exp[$i + 255] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            $x = $x > 255 ? $x ^ 0x11D : $x;
        }
    }

    /**
     * The generator polynomial of $degree error correction codewords (without its leading 1).
     *
     * @return list<int>
     */
    private static function generator(int $degree): array
    {
        $poly = [1];

        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(start_index: 0, count: count($poly) + 1, value: 0);

            foreach ($poly as $j => $coefficient) {
                $next[$j] ^= $coefficient;
                $next[$j + 1] ^= 0 === $coefficient ? 0 : self::$exp[self::$log[$coefficient] + $i];
            }

            $poly = $next;
        }

        return array_slice($poly, offset: 1);
    }

    /**
     * The error correction codewords of a block.
     *
     * @param list<int> $block
     * @param list<int> $generator
     * @return list<int>
     */
    private static function remainder(array $block, array $generator): array
    {
        $result = array_fill(start_index: 0, count: count($generator), value: 0);

        foreach ($block as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;

            if (0 === $factor) {
                continue;
            }

            foreach ($generator as $i => $coefficient) {
                $result[$i] ^= 0 === $coefficient ? 0 : self::$exp[self::$log[$coefficient] + self::$log[$factor]];
            }
        }

        return $result;
    }
}
