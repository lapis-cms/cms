<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

use function array_key_first;

/** One of the given options; the first one when there is no default. */
final class Select extends Field
{
    /** @param array<array-key, string> $options value => label; a numeric value ('17') is an int key in PHP, and is stored as a string */
    public function __construct(string $label, array $options, ?string $default = null, ?string $help = null, string $group = self::GENERAL)
    {
        $first = array_key_first($options);

        parent::__construct('select', $label, $default ?? (null === $first ? null : (string) $first), $help, $group, $options);
    }
}
