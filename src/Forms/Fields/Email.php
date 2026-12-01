<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** An e-mail address; the notification e-mail replies to it. */
final class Email extends FormField
{
    /** An e-mail address input: its label, whether it is required, a placeholder, and a help text. */
    public function __construct(string $label, bool $required = false, ?string $placeholder = null, ?string $help = null)
    {
        parent::__construct('email', $label, $required, 254, $placeholder, $help, autocomplete: 'email');
    }
}
