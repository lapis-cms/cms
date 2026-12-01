<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Lapis\Support\Files;
use PhpToken;

use function array_filter;
use function array_key_exists;
use function array_unique;
use function array_values;
use function basename;
use function file_get_contents;
use function in_array;
use function str_replace;
use function trim;

use const T_ATTRIBUTE;
use const T_CLOSE_TAG;
use const T_INLINE_HTML;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_RETURN;
use const T_STRING;

/**
 * A page file without a template: only PHP, returning a function (or an
 * array of them). Told apart from templates without running it: a template
 * has HTML outside the PHP tags.
 */
// @mago-expect lint:cyclomatic-complexity reads a page file's tokens to tell a route file and its attributes, cached by file time.
final class RouteFile
{
    /** @var array<string, bool> */
    private static array $known = [];

    /** Whether a page file is a route file: PHP only, returning handlers, no HTML (cached by file time); no file is none. */
    public static function is(?string $file): bool
    {
        if (null === $file) {
            return false;
        }

        $key = $file . ':' . Files::modified($file);

        return self::$known[$key] ??= self::detect($file);
    }

    /** @var array<string, list<string>> */
    private static array $attributes = [];

    /**
     * Attribute names used in the file (e.g. Get, Post, Paths), read from its
     * tokens without running it: a dynamic template with a #[Get] loader is a
     * data-driven page and needs no page record.
     *
     * @return list<string>
     */
    public static function attributes(string $file): array
    {
        $key = $file . ':' . Files::modified($file);

        if (array_key_exists($key, self::$attributes)) {
            return self::$attributes[$key];
        }

        $names = [];
        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $depth = 0;
        $expectName = false;

        foreach ($tokens as $token) {
            if (T_ATTRIBUTE === $token->id) {
                $depth = 1;
                $expectName = true;

                continue;
            }

            if (0 === $depth) {
                continue;
            }

            // Inside #[...]: the names at its top level, after #[ or a comma.
            $depth += match ($token->text) {
                '[', '(' => 1,
                ']', ')' => -1,
                default => 0,
            };
            $top = 1 === $depth;

            if ($top && ',' === $token->text) {
                $expectName = true;

                continue;
            }

            if ($top && $expectName && in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], strict: true)) {
                $names[] = basename(str_replace('\\', replace: '/', subject: $token->text));
                $expectName = false;
            }
        }

        return self::$attributes[$key] = array_values(array_unique($names));
    }

    /** Whether a route file handles GET; no file has no loader. */
    public static function hasLoader(?string $file): bool
    {
        if (null === $file) {
            return false;
        }

        return in_array('Get', self::attributes($file), strict: true);
    }

    /** Reads a file's tokens: no inline HTML, and a return. */
    private static function detect(string $file): bool
    {
        $tokens = PhpToken::tokenize((string) file_get_contents($file));
        $hasReturn = false;

        foreach ($tokens as $token) {
            if (T_INLINE_HTML === $token->id && trim($token->text) !== '') {
                return false;
            }

            if (T_CLOSE_TAG === $token->id) {
                return false; // PHP followed by a template
            }

            $hasReturn = $hasReturn || T_RETURN === $token->id;
        }

        return $hasReturn;
    }
}
