<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;
use Tempest\Http\Request;

use function explode;
use function hash_equals;
use function preg_match;
use function strlen;
use function Tempest\env;
use function trim;

/**
 * Protects a page function with an API key from .env:
 *
 *   return #[Post, ApiKey('SHOP_API_KEY')] function (Request $request) { … };
 *
 * The caller sends `Authorization: Bearer <key>` or `X-Api-Key: <key>`. The
 * keys come from the .env variable (comma separated, so a key can be rotated
 * without downtime). `browser: true` also lets same-site browser requests pass
 * without a key (CSRF protection via Sec-Fetch-Site, not client authentication).
 * Without a valid key the answer is 401. A key request is never page cached.
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final readonly class ApiKey
{
    /** The .env variable with the keys (several separated by commas), and whether same-site browser requests may skip the key. */
    public function __construct(
        public string $env = 'LAPIS_API_KEY',
        public bool $browser = false,
    ) {}

    /** Whether the request carries one of the keys (compared in constant time). */
    public function accepts(Request $request): bool
    {
        $given = self::given($request);

        if (null === $given) {
            return false;
        }

        foreach (explode(',', (string) env($this->env, default: '')) as $key) {
            $key = trim($key);

            // Short keys are refused: an empty or guessable key must not open the door.
            if (strlen($key) >= 16 && hash_equals($key, $given)) {
                return true;
            }
        }

        return false;
    }

    /** The key a request sends: the Authorization bearer token, or the X-Api-Key header. */
    public static function given(Request $request): ?string
    {
        $authorization = (string) $request->headers->get('authorization');

        $m = [];
        $bearer = preg_match('/^Bearer\s+(\S+)$/i', $authorization, $m);

        if (1 === $bearer) {
            return $m[1] ?? null;
        }

        $header = trim((string) $request->headers->get('x-api-key'));

        return '' === $header ? null : $header;
    }
}
