<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A date and time (stored in UTC). */
final class DateTime extends Column
{
    /** A date and time column, stored in UTC: its label, whether it is required or indexed, and a help text. */
    public function __construct(string $label, bool $required = false, bool $index = false, ?string $help = null)
    {
        parent::__construct('datetime', $label, $required, index: $index, help: $help);
    }
}
