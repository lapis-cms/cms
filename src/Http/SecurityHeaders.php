<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\View\EditorInjector;
use Override;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;
use Tempest\Support\Priority;

use function str_starts_with;

/**
 * Baseline headers on every response, and strict ones on the editor's own
 * endpoints. Site pages set their own Content-Security-Policy with the
 * Headers middleware (supporting `'nonce'` / `{nonce}` placeholders for
 * per-request nonces).
 */
#[Priority(Priority::HIGH)]
final readonly class SecurityHeaders implements HttpMiddleware
{
    /** Who is signed in (editors' pages are never cached) and the per-request CSP nonce. */
    public function __construct(
        private Auth $auth,
        private CspNonce $nonce,
    ) {}

    /** Resets the per-request nonce and adds the baseline headers to the response. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $this->nonce->reset($request);
        $response = $next($request);

        self::set($response, 'X-Content-Type-Options', 'nosniff');
        self::set($response, 'Referrer-Policy', 'strict-origin-when-cross-origin');

        if (str_starts_with($request->path, EditorInjector::PREFIX . '/')) {
            $isApi = str_starts_with($request->path, EditorInjector::PREFIX . '/api/');

            self::set($response, 'X-Frame-Options', 'DENY');
            self::set(
                $response,
                'Content-Security-Policy',
                $isApi
                    ? "default-src 'none'; frame-ancestors 'none'"
                    : "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            );

            if ($isApi) {
                self::set($response, 'Cache-Control', 'no-store');
            }

            return $response;
        }

        $this->nonce->applyToResponse($response);

        // Pages rendered for an editor carry drafts and the editor token.
        $signedIn = $this->auth->check();

        if ($signedIn) {
            self::set($response, 'X-Frame-Options', 'SAMEORIGIN');

            return self::replace($response, 'Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /**
     * Whether a CSP policy string contains a `'nonce'` or `{nonce}` placeholder.
     *
     * @pure
     */
    public static function usesNonce(string $policy): bool
    {
        return CspNonce::usesNonce($policy);
    }

    /**
     * Substitutes `'nonce'` and `{nonce}` placeholders in a CSP header with `'nonce-<value>'`.
     *
     * @api
     *
     * @pure
     */
    public static function cspWithNonce(string $policy, string $nonce): string
    {
        return CspNonce::applyToPolicy($policy, $nonce);
    }

    /** Sets a header, replacing any existing one case-insensitively. */
    public static function replace(Response $response, string $name, string $value): Response
    {
        $existing = $response->getHeader($name);

        if (null !== $existing) {
            $response->removeHeader($existing->name);
        }

        return $response->addHeader($name, $value);
    }

    /** Sets a header the response does not have yet (the page's own wins). */
    private static function set(Response $response, string $name, string $value): void
    {
        $given = null !== $response->getHeader($name);

        if ($given) {
            return;
        }

        $response->addHeader($name, $value);
    }
}
