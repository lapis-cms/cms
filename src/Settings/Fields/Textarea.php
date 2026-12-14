<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** Text on several lines. */
final class Textarea extends Field
{
    /** Text of several lines: its label, its default, a help text, and its group. */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('textarea', $label, $default, $help, $group, translatable: $translatable);
    }
}
