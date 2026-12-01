<?php

declare(strict_types=1);

namespace Lapis\Support;

use function htmlspecialchars;
use function in_array;
use function preg_replace;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/** @internal HTML escaping for the package's own rendering (blocks, forms). */
final class Html
{
    /** Text and attribute values: quotes too, invalid UTF-8 replaced. */
    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, encoding: 'UTF-8');
    }

    /**
     * Attributes for a tag, each with a space before it: true and '' are a
     * bare attribute (except alt and value, which keep =""), null and false
     * are left out, names are cleaned and values escaped.
     *
     * @param array<array-key, mixed> $attributes
     */
    public static function attributes(array $attributes): string
    {
        $out = '';

        /** @var mixed $value */
        foreach ($attributes as $key => $value) {
            if (null === $value || false === $value) {
                continue;
            }

            $key = (string) preg_replace('/[^a-zA-Z0-9_:.-]/', replacement: '', subject: (string) $key);

            if ('' === $key) {
                continue;
            }

            $bare = true === $value || '' === $value && ! in_array($key, ['alt', 'value'], strict: true);
            $out .= $bare ? " {$key}" : " {$key}=\"" . self::e((string) $value) . '"';
        }

        return $out;
    }
}
