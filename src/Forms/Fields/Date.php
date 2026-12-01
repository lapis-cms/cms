<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A date (YYYY-MM-DD). */
final class Date extends FormField
{
    /** A date input: its label, whether it is required, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('date', $label, $required, 10, null, $help);
    }
}
