<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** An e-mail address. */
final class Email extends Column
{
    /** An e-mail address column: its label, whether it is required, unique or indexed, and a help text. */
    public function __construct(string $label, bool $required = false, bool $unique = false, bool $index = false, ?string $help = null)
    {
        parent::__construct('email', $label, $required, unique: $unique, index: $index, help: $help);
    }
}
