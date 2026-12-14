<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** On or off. */
final class Toggle extends Field
{
    /** Yes or no: its label, its default, a help text, and its group. */
    public function __construct(string $label, bool $default = false, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('toggle', $label, $default, $help, $group, translatable: $translatable);
    }
}
