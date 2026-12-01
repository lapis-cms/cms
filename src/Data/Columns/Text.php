<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A single line of text. */
final class Text extends Column
{
    /** A one-line text column: its label, whether it is required, its longest length, whether it is unique or indexed, its default, and a help text. */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(string $label, bool $required = false, ?int $max = null, bool $unique = false, bool $index = false, ?string $default = null, ?string $help = null)
    {
        parent::__construct('text', $label, $required, $default, max: $max, unique: $unique, index: $index, help: $help);
    }
}
