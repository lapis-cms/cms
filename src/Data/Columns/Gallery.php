<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** A list of images from the media library (their URLs, stored as JSON). */
final class Gallery extends Column
{
    /** A gallery column: its label, whether it is required, the maximum number of images, and a help text. */
    public function __construct(string $label, bool $required = false, ?int $max = null, ?string $help = null)
    {
        parent::__construct('gallery', $label, $required, max: $max, help: $help);
    }
}
