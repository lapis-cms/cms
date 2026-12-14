<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** An e-mail address. */
final class Email extends Field
{
    /** An e-mail address: its label, its default, a help text, and its group. */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('email', $label, $default, $help, $group, translatable: $translatable);
    }
}
