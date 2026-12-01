<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A drop-down list. */
final class Select extends FormField
{
    /** @param array<array-key, string> $options value => label (PHP turns a numeric value into an int key) */
    public function __construct(string $label, array $options, bool $required = false, ?string $help = null)
    {
        parent::__construct('select', $label, $required, help: $help, options: $options);
    }
}
