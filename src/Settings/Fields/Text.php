<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** A single line of text. */
final class Text extends Field
{
    /** One line of text: its label, its default, a help text, and its group. */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('text', $label, $default, $help, $group, translatable: $translatable);
    }
}
