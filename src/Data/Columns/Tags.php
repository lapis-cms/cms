<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** Free-form list of tags (stored as JSON). */
final class Tags extends Column
{
    /** @param list<string>|null $default */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(string $label, bool $required = false, ?int $max = null, int $maxLength = 60, ?array $default = null, ?string $help = null)
    {
        parent::__construct('tags', $label, $required, $default, max: $max, help: $help, maxLength: $maxLength);
    }
}
