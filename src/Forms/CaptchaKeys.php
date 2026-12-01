<?php

declare(strict_types=1);

namespace Lapis\Forms;

use function is_string;
use function Tempest\env;

/**
 * What the captchas share: a key from .env, a field of the request body.
 *
 * @internal
 */
final class CaptchaKeys
{
    /** A key from .env: a non-empty string, else null. */
    public static function env(string $name): ?string
    {
        /** @var mixed $value */
        $value = env($name);

        return is_string($value) && '' !== $value ? $value : null;
    }

    /** @param array<array-key, mixed> $input */
    public static function field(array $input, string $name): string
    {
        /** @var mixed $value the request body, typed by anyone */
        $value = $input[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
