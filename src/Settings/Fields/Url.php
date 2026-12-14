<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** A web address. */
final class Url extends Field
{
    /** A link (a path or an https address): its label, its default, a help text, and its group. */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('url', $label, $default, $help, $group, translatable: $translatable);
    }
}
