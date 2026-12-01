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
 * endpoints. Site pages get no CSP: their scripts and styles are the
 * site's business (a CSP middleware for sites comes with v0.3).
 */
#[Priority(Priority::HIGH)]
final readonly class SecurityHeaders implements HttpMiddleware
{
    /** Who is signed in: editors' pages are never cached. */
    public function __construct(
        private Auth $auth,
    ) {}

    /** Adds the headers to the response. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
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

        // Pages rendered for an editor carry drafts and the editor token.
        $signedIn = $this->auth->check();

        if ($signedIn) {
            self::set($response, 'X-Frame-Options', 'SAMEORIGIN');

            return self::replace($response, 'Cache-Control', 'private, no-store');
        }

        return $response;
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
