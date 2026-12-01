<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A whole number. */
final class Integer extends Column
{
    /** A whole number column: its label, whether it is required, its default, whether it is indexed, and a help text. */
    public function __construct(string $label, bool $required = false, ?int $default = null, bool $index = false, ?string $help = null)
    {
        parent::__construct('integer', $label, $required, $default, index: $index, help: $help);
    }
}
