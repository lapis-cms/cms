<?php

declare(strict_types=1);

namespace Lapis\Support;

use function is_iterable;
use function is_scalar;
use function is_string;

/** @internal Untyped values (settings, meta, template attributes, what a site file returns) in the form the code needs. */
final class Value
{
    /**
     * A scalar as a string; anything else is ''.
     *
     * @pure
     */
    public static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The named entries (view variables, attributes, route parameters); a list's items have no name and are left out.
     *
     * @return array<string, mixed>
     */
    public static function named(mixed $values): array
    {
        if (! is_iterable($values)) {
            return [];
        }

        $named = [];

        /**
         * @var mixed $key
         * @var mixed $value
         */
        foreach ($values as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $named[$key] = $value;
        }

        return $named;
    }
}
