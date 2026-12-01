<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A date (YYYY-MM-DD). */
final class Date extends Column
{
    /** A date column (YYYY-MM-DD): its label, whether it is required or indexed, and a help text. */
    public function __construct(string $label, bool $required = false, bool $index = false, ?string $help = null)
    {
        parent::__construct('date', $label, $required, index: $index, help: $help);
    }
}
