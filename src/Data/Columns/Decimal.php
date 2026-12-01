<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A decimal number. */
final class Decimal extends Column
{
    /** A decimal number column: its label, whether it is required, its default, whether it is indexed, and a help text. */
    public function __construct(string $label, bool $required = false, ?float $default = null, bool $index = false, ?string $help = null)
    {
        parent::__construct('decimal', $label, $required, $default, index: $index, help: $help);
    }
}
