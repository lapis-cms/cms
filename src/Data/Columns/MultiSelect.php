<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** Several of the given options (stored as JSON). @see $options value => label */
final class MultiSelect extends Column
{
    /**
     * @param array<string, string> $options value => label
     * @param list<string>|null $default
     */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label and options are needed.
    public function __construct(string $label, array $options, bool $required = false, ?int $max = null, ?array $default = null, ?string $help = null)
    {
        parent::__construct('multiselect', $label, $required, $default, $options, max: $max, help: $help);
    }
}
