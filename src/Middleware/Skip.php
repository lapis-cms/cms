<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Closure;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function array_any;
use function array_values;

/**
 * Removes inherited middleware by class, e.g. a sub-folder that should not
 * be password protected like the rest:
 *
 *   pages/clients/public/_middleware.php:  return [new Skip(BasicAuth::class)];
 *
 * Closures cannot be skipped. Has no effect of its own when it runs.
 */
#[SkipDiscovery]
final readonly class Skip implements HttpMiddleware
{
    /** @var list<class-string> */
    private array $classes;

    /** @param class-string ...$classes */
    public function __construct(string ...$classes)
    {
        $this->classes = array_values($classes);
    }

    /** Whether this skips a middleware (closures cannot be skipped). */
    public function skips(HttpMiddleware|Closure $middleware): bool
    {
        return ! $middleware instanceof Closure && array_any($this->classes, static fn (string $c): bool => $middleware instanceof $c);
    }

    /** Does nothing of its own: the page middleware reads skips(). */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        return $next($request);
    }
}
