<?php

declare(strict_types=1);

namespace Lapis\Support;

use function explode;
use function in_array;
use function is_scalar;
use function parse_url;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function trim;

use const PHP_URL_SCHEME;

/**
 * Addresses safe to put into href and src: relative ones and http(s), mailto,
 * tel. No javascript:, data: and the like, however they are spelled
 * (browsers drop tabs, line breaks and spaces from URLs, so the check does too).
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
final class SafeUrl
{
    /**
     * Whether an address may go into href or src.
     *
     * @pure
     */
    public static function isSafe(string $url): bool
    {
        $hasControl = 1 === preg_match('/[\x00-\x1f\x7f]/', $url);

        if ($hasControl) {
            return false;
        }

        $trimmed = trim($url, characters: ' ');

        // Refuse protocol-relative hosts (//evil.com, /\evil.com, \\evil.com).
        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
            return false;
        }

        $url = trim((string) preg_replace('/[\x00-\x20]+/', replacement: '', subject: $trimmed));

        if ('' === $url || str_starts_with($url, '/') || str_starts_with($url, '#') || str_starts_with($url, '?') || str_starts_with($url, '.')) {
            return true;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return '' === $scheme ? ! str_contains(explode('/', $url)[0], ':') : in_array($scheme, ['http', 'https', 'mailto', 'tel'], strict: true);
    }

    /** The address trimmed ('' stays ''), or null when it is no string or not safe. */
    public static function normalize(mixed $url): ?string
    {
        if (! is_scalar($url)) {
            return null;
        }

        $url = trim((string) $url);

        return self::isSafe($url) ? $url : null;
    }
}
