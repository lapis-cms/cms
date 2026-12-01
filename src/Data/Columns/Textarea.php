<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** Plain text on several lines. */
final class Textarea extends Column
{
    /** A text column of several lines: its label, whether it is required, its longest length, and a help text. */
    public function __construct(string $label, bool $required = false, ?int $max = null, ?string $help = null)
    {
        parent::__construct('textarea', $label, $required, max: $max, help: $help);
    }
}
