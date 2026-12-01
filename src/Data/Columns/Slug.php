<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A unique, URL-safe identifier; made from another column when empty. */
final class Slug extends Column
{
    /** A URL-safe name column (lowercase letters, digits, dashes), made from another column when left empty: its label, that column, and a help text. */
    public function __construct(string $label = 'Path', ?string $from = null, ?string $help = null)
    {
        parent::__construct('slug', $label, unique: true, index: true, from: $from, help: $help);
    }
}
