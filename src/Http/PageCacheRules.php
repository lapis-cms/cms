<?php

declare(strict_types=1);

namespace Lapis\Http;

use Tempest\Container\Singleton;
use Tempest\Http\Request;

use function preg_match;
use function preg_quote;

/**
 * Per-request page cache rules, set by the Cache middleware before the
 * page controller looks into the cache. Reset at the start of every request.
 */
#[Singleton]
final class PageCacheRules
{
    /** Whether this request's page may be cached (a Cache middleware may say no). */
    public bool $enabled = true;

    /** Seconds a cached page stays valid; null = until the next content change. */
    public ?int $ttl = null;

    /** @var list<string> cookie names that make a request uncacheable (e.g. a language or cart cookie) */
    public array $bypassCookies = [];

    /** @var array<string, true> what this request's page read, as PageCache tags ('data:products' => true) */
    public array $tags = [];

    /** Records cache tags of what the page shows (Records, $cms->pages(), $cms->cacheTag()…), for PageCache::invalidateTag(). */
    public function tag(string ...$tags): void
    {
        foreach ($tags as $tag) {
            $this->tags[$tag] = true;
        }
    }

    /** Back to the defaults, at the start of a request. */
    public function reset(): void
    {
        $this->enabled = true;
        $this->ttl = null;
        $this->bypassCookies = [];
        $this->tags = [];
    }

    /** Whether this request may be answered from and stored in the page cache. */
    public function allows(Request $request): bool
    {
        if (! $this->enabled) {
            return false;
        }

        // The raw header: cookies set by the site's own JavaScript are not encrypted,
        // so Tempest's decrypted $request->cookies would not list them.
        $header = (string) $request->headers->get('cookie');

        foreach ($this->bypassCookies as $cookie) {
            $sent = preg_match('/(?:^|;\s*)' . preg_quote($cookie, delimiter: '/') . '=/', $header);

            if (1 === $sent) {
                return false;
            }
        }

        return true;
    }
}
