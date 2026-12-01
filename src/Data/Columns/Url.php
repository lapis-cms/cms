<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A web address. */
final class Url extends Column
{
    /** A link column (a path or an https address): its label, whether it is required, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('url', $label, $required, help: $help);
    }
}
