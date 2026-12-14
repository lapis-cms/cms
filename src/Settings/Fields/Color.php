<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** A color (#rrggbb); an invalid value falls back to the default. */
final class Color extends Field
{
    /** A #rrggbb color: its label, its default, a help text, and its group (Appearance). */
    public function __construct(string $label, string $default = '#000000', ?string $help = null, string $group = 'lapis.settings.appearance', bool $translatable = false)
    {
        parent::__construct('color', $label, $default, $help, $group, translatable: $translatable);
    }
}
