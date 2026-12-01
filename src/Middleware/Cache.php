<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Http\PageCacheRules;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function Tempest\Container\get;

/**
 * Page cache rules for guests (the page cache is on in production).
 *
 *   new Cache(enabled: false)                 never cache, e.g. a page showing the time
 *   new Cache(ttl: 300)                       refresh at least every 5 minutes
 *   new Cache(bypassCookies: ['lang'])        do not cache visitors with these cookies
 */
#[SkipDiscovery]
final readonly class Cache implements HttpMiddleware
{
    /** @param list<string> $bypassCookies */
    public function __construct(
        private bool $enabled = true,
        private ?int $ttl = null,
        private array $bypassCookies = [],
    ) {}

    /** Sets this page's cache rules for the page controller. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $rules = get(PageCacheRules::class);
        $rules->enabled = $rules->enabled && $this->enabled;
        $rules->ttl = $this->ttl ?? $rules->ttl;
        $rules->bypassCookies = [...$rules->bypassCookies, ...$this->bypassCookies];

        return $next($request);
    }
}
