<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A phone number. */
final class Tel extends FormField
{
    /** A phone number input: its label, whether it is required, a placeholder, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $placeholder = null, ?string $help = null)
    {
        parent::__construct('tel', $label, $required, 25, $placeholder, $help, autocomplete: 'tel');
    }
}
