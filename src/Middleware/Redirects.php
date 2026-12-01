<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Seo\Redirects as RedirectStore;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function explode;
use function in_array;
use function parse_url;
use function str_contains;
use function Tempest\Container\get;

use const PHP_URL_QUERY;

/**
 * @internal Built in: Lapis runs it on every page.
 *
 * Applies the redirects from the database (moved pages, manual entries).
 * Lapis runs it on every page by itself, before the page cache.
 */
#[SkipDiscovery]
final readonly class Redirects implements HttpMiddleware
{
    /** Sends a redirected path to its new address; everything else on. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        if (! in_array($request->method->value, ['GET', 'HEAD'], strict: true)) {
            return $next($request);
        }

        $redirect = get(RedirectStore::class)->find($request->path);

        if (null === $redirect) {
            return $next($request);
        }

        $to = $redirect['to'];
        $query = (string) parse_url($request->uri, PHP_URL_QUERY);

        if ('' !== $query && ! str_contains($to, '?')) {
            $parts = explode('#', $to, limit: 2);
            $fragment = $parts[1] ?? null;
            $to = null === $fragment ? "{$parts[0]}?{$query}" : "{$parts[0]}?{$query}#{$fragment}";
        }

        return new GenericResponse(
            status: 302 === $redirect['status'] ? Status::FOUND : Status::MOVED_PERMANENTLY,
            headers: ['Location' => $to, 'Cache-Control' => 'public, max-age=3600'],
        );
    }
}
