<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** Formatted text (sanitized HTML). */
final class RichText extends Column
{
    /** A formatted text column (cleaned HTML): its label, whether it is required, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('richtext', $label, $required, help: $help);
    }
}
