<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** An image from the media library (its URL). */
final class Image extends Field
{
    /** An image from the media library: its label, its default address, a help text, and its group. */
    public function __construct(string $label, ?string $default = null, ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        parent::__construct('image', $label, $default, $help, $group, translatable: $translatable);
    }
}
