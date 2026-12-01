<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A single checkbox (e.g. accepting the privacy policy). */
final class Checkbox extends FormField
{
    /** A checkbox: its label, whether it must be ticked (a consent), and a help text. */
    public function __construct(string $label, bool $required = false, ?string $help = null)
    {
        parent::__construct('checkbox', $label, $required, help: $help);
    }
}
