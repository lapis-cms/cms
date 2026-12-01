<?php

declare(strict_types=1);

namespace Lapis\TestPlugin;

use function htmlspecialchars;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/** The `schedule` block: rows of event, time and a live flag, edited with fields. */
final class Schedule
{
    /** @param array<string, mixed> $_attributes */
    public static function render(mixed $value, array $_attributes): string
    {
        $html = '<ul class="schedule">';

        foreach ((array) $value as $row) {
            $text = htmlspecialchars(($row['at'] ?? '') . ' ' . ($row['event'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, encoding: 'UTF-8');
            $html .= '<li>' . $text . ($row['live'] ?? false ? ' (live)' : '') . '</li>';
        }

        return "{$html}</ul>";
    }
}
