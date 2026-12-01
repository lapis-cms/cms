<?php

declare(strict_types=1);

namespace Lapis\Routing;

use SensitiveParameter;
use Tempest\Http\Request;

use function base64_encode;
use function bin2hex;
use function hash_equals;
use function hash_hmac;
use function str_starts_with;

/**
 * Checks that a webhook really comes from the service: an HMAC of the raw
 * body with a shared secret, compared in constant time.
 *
 *   return #[Post, CrossSite] function (Request $request) {
 *       if (! Webhook::verify($request, env('SHOP_WEBHOOK_SECRET'), header: 'X-Signature')) {
 *           return new Forbidden();
 *       }
 *       …
 *   };
 *
 * GitHub style ("sha256=…"): Webhook::verify($request, $secret, 'X-Hub-Signature-256', prefix: 'sha256=').
 */
final class Webhook
{
    /** Whether the request's signature header is the HMAC of its raw body with the secret (false without a secret). */
    // @mago-expect lint:excessive-parameter-list the options of a signature check, given by name: only the request and the secret are needed.
    public static function verify(
        Request $request,
        #[SensitiveParameter]
        ?string $secret,
        string $header = 'X-Signature',
        string $algorithm = 'sha256',
        string $prefix = '',
        // @mago-expect lint:no-boolean-flag-parameter whether the signature is base64, as the sender documents it; called with base64: true.
        bool $base64 = false,
    ): bool {
        $given = (string) $request->headers->get($header);

        if (null === $secret || '' === $secret || '' === $given || '' !== $prefix && ! str_starts_with($given, $prefix)) {
            return false;
        }

        $raw = hash_hmac($algorithm, (string) $request->raw, $secret, binary: true);
        $expected = $prefix . ($base64 ? base64_encode($raw) : bin2hex($raw));

        return hash_equals($expected, $given);
    }
}
