<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A full web address (https://…). */
final class Url extends FormField
{
    /** A web address input: its label, whether it is required, a placeholder, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $placeholder = null, ?string $help = null)
    {
        parent::__construct('url', $label, $required, 500, $placeholder, $help, autocomplete: 'url');
    }
}
