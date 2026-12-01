<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

/** Keeps pages out of search engines (X-Robots-Tag: noindex). */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class NoIndex implements HttpMiddleware
{
    /** Adds X-Robots-Tag: noindex to the response. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        return $next($request)->addHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
