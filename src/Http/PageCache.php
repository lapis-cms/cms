<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\LapisConfig;
use Lapis\Paths;
use Tempest\Cache\Cache;
use Tempest\Container\Singleton;
use Tempest\Container\Tag;
use Tempest\DateTime\Duration;

use function hash;
use function is_file;
use function is_string;
use function trim;
use function unlink;

/**
 * Full page HTML for anonymous visitors, in Tempest's cache: a cache of its
 * own (tag "lapis-pages", storage/cache/pages), so emptying it leaves the
 * others alone. Emptied on every content change (FlushPageCache).
 */
#[Singleton]
final readonly class PageCache
{
    /** The cache's container tag (Kernel\Configuration gives it storage/cache/pages). */
    public const string TAG = 'lapis-pages';

    /** The page cache's own store (storage/cache/pages) and the configuration. */
    public function __construct(
        #[Tag(self::TAG)]
        private Cache $cache,
        private Paths $paths,
        private LapisConfig $config,
    ) {}

    /** lapis.config.php's pageCache, on in production by default. */
    public function enabled(): bool
    {
        return $this->config->pageCacheEnabled();
    }

    /** The cached HTML of a path, or null. */
    public function get(string $path): ?string
    {
        return self::html($this->cache->get(self::key($path)));
    }

    /** @param int|null $ttl seconds it is served for; null: until the next change */
    public function put(string $path, string $html, ?int $ttl = null): void
    {
        $this->cache->put(self::key($path), $html, null === $ttl ? null : Duration::seconds($ttl));
    }

    /** The pages, and the route cache with them (a new page file is a new route). */
    public function flush(): void
    {
        $this->cache->clear();
        $routes = $this->paths->cache('routes.php');

        // Another request may have removed it in the meantime.
        $cached = is_file($routes);

        if ($cached) {
            unlink($routes);
        }
    }

    /** The cached value as HTML (null for anything else). */
    private static function html(mixed $cached): ?string
    {
        return is_string($cached) && '' !== $cached ? $cached : null;
    }

    /** Cache keys may not hold / and the like: the path is hashed. */
    private static function key(string $path): string
    {
        return 'page.' . hash('xxh128', '/' . trim($path, characters: '/'));
    }
}
