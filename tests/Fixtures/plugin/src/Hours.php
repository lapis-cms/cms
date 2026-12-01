<?php

declare(strict_types=1);

namespace Lapis\TestPlugin;

use function array_slice;
use function array_values;
use function htmlspecialchars;
use function is_array;
use function is_string;
use function mb_substr;
use function preg_match;
use function sprintf;
use function strip_tags;
use function Tempest\Intl\translate;
use function trim;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * The block's value: a list of rows, e.g.
 *   [['days' => 'Monday–Friday', 'open' => '08:00', 'close' => '16:00'], ['days' => 'Saturday', 'closed' => true]]
 */
// @mago-expect lint:cyclomatic-complexity a test fixture: the opening hours plugin as the plugin API tests need it.
final class Hours
{
    /** Runs on every save: keep only well-formed rows, at most 14. */
    public static function sanitize(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $rows = [];

        foreach (array_slice(array_values($value), offset: 0, length: 14) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $days = trim(mb_substr(strip_tags((string) ($row['days'] ?? '')), start: 0, length: 60));
            $closed = (bool) ($row['closed'] ?? false);
            $open = self::time($row['open'] ?? null);
            $close = self::time($row['close'] ?? null);

            if ('' === $days || ! $closed && (null === $open || null === $close)) {
                continue;
            }

            $rows[] = $closed ? ['days' => $days, 'closed' => true] : ['days' => $days, 'open' => $open, 'close' => $close];
        }

        return [] === $rows ? null : $rows;
    }

    /** The table of the hours. */

    public static function render(mixed $value, array $_attributes): string
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, encoding: 'UTF-8');
        $html = '<table class="opening-hours"><tbody>';

        foreach ((array) $value as $row) {
            $hours = true === ($row['closed'] ?? false) ? $e(translate('opening_hours.closed')) : $e($row['open']) . '–' . $e($row['close']);
            $html .= '<tr><th scope="row">' . $e($row['days']) . '</th><td>' . $hours . '</td></tr>';
        }

        return "{$html}</tbody></table>";
    }

    /** A time as HH:MM, or null. */

    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($value), $m)
            ? sprintf('%02d:%s', $m[1], $m[2])
            : null;
    }
}
