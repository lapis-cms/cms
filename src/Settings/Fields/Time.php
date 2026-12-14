<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** A time of day, stored as "HH:MM" (24 hours). Anything else is dropped on save. */
final class Time extends Field
{
    /** @param ?string $default e.g. '09:00' */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('time', $label, $default, $help, $group, translatable: $translatable);
    }
}
