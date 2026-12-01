<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** One of the given options. @see $options value => label */
final class Select extends Column
{
    /** @param array<string, string> $options value => label */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(string $label, array $options, bool $required = false, ?string $default = null, bool $index = false, ?string $help = null)
    {
        parent::__construct('select', $label, $required, $default, $options, index: $index, help: $help);
    }
}
