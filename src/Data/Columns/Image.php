<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** An image from the media library (its URL). */
final class Image extends Column
{
    /** An image column (an address from the media library): its label, whether it is required, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('image', $label, $required, help: $help);
    }
}
