<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Closure;
use Lapis\Database\RateLimiter;
use Lapis\Http\PassThroughExceptionRenderer;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function array_map;
use function in_array;
use function max;
use function Tempest\Container\get;
use function Tempest\Intl\translate;
use function trim;

/**
 * At most $max requests per $seconds window, per client IP (or per a key
 * you derive from the request). Counters live in the database, so they hold
 * across sessions and PHP workers. Over the limit: 429 with Retry-After.
 *
 *   new RateLimit(max: 10, seconds: 60)
 *   new RateLimit(max: 3, seconds: 3600, methods: ['POST'])          e.g. a form
 *   new RateLimit(30, 60, key: fn (Request $r) => $r->headers->get('x-api-key'))
 */
#[SkipDiscovery]
final readonly class RateLimit implements HttpMiddleware
{
    /**
     * @param list<string>|null $methods only count these HTTP methods (null = all)
     * @param (Closure(Request): ?string)|null $key
     */
    public function __construct(
        private int $max,
        private int $seconds = 60,
        private ?array $methods = null,
        private ?Closure $key = null,
        private string $name = 'default',
    ) {}

    /** Counts the request; a 429 once there were more than $max in the window. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $counted = null === $this->methods || in_array($request->method->value, array_map('strtoupper', $this->methods), strict: true);

        if (! $counted) {
            return $next($request);
        }

        $subject = null === $this->key ? $request->ip?->toString() : ($this->key)($request);
        $key = $this->name . '|' . ($subject ?? 'unknown') . '|' . trim($request->path, characters: '/');
        ['hits' => $hits, 'retryAfter' => $retry] = get(RateLimiter::class)->hit($key, $this->seconds);

        if ($hits > $this->max) {
            return PassThroughExceptionRenderer::mark(new GenericResponse(
                status: Status::TOO_MANY_REQUESTS,
                body: translate('lapis.middleware.too_many_requests_please_try'),
                headers: ['Retry-After' => (string) $retry, 'Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            ));
        }

        return $next($request)
            ->addHeader('X-RateLimit-Limit', (string) $this->max)
            ->addHeader('X-RateLimit-Remaining', (string) max(0, $this->max - $hits));
    }
}
