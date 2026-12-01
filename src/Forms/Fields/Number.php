<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A number. */
final class Number extends FormField
{
    /** A number input: its label, whether it is required, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('number', $label, $required, 30, null, $help);
    }
}
