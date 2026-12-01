<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** Yes or no. */
final class Toggle extends Column
{
    /** A yes/no column: its label, its default, whether it is indexed, and a help text. */
    public function __construct(string $label, bool $default = false, bool $index = false, ?string $help = null)
    {
        parent::__construct('toggle', $label, false, $default ? 1 : 0, index: $index, help: $help);
    }
}
