<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

/**
 * Adds response headers, e.g. the site's own Content-Security-Policy.
 *
 *   return [new Headers(['Content-Security-Policy' => "default-src 'self'"])];
 */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class Headers implements HttpMiddleware
{
    /** @param array<string, string> $headers */
    public function __construct(
        private array $headers,
        private bool $replace = true,
    ) {}

    /** Adds the headers to the page's response (without replacing the page's own). */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $response = $next($request);

        foreach ($this->headers as $name => $value) {
            $existing = $response->getHeader($name);

            if (null !== $existing) {
                if (! $this->replace) {
                    continue;
                }

                $response->removeHeader($existing->name);
            }

            $response->addHeader($name, $value);
        }

        return $response;
    }
}
