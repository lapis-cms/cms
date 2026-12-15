<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\LapisConfig;
use Lapis\Paths;
use Tempest\Cache\Cache;
use Tempest\Container\Singleton;
use Tempest\Container\Tag;
use Tempest\DateTime\Duration;

use function bin2hex;
use function hash;
use function is_array;
use function is_file;
use function is_string;
use function random_bytes;
use function str_contains;
use function str_replace;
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

    /** The page cache's own store (storage/cache/pages), configuration, and per-request CSP nonce. */
    public function __construct(
        #[Tag(self::TAG)]
        private Cache $cache,
        private Paths $paths,
        private LapisConfig $config,
        private CspNonce $nonce,
    ) {}

    /** lapis.config.php's pageCache, on in production by default. */
    public function enabled(): bool
    {
        return $this->config->pageCacheEnabled();
    }

    /** The cached HTML of a path, or null. Any stored nonce marker is replaced with a fresh request nonce. */
    public function get(string $path): ?string
    {
        return $this->resolve($this->cache->get(self::key($path)));
    }

    /** @param int|null $ttl seconds it is served for; null: until the next change */
    public function put(string $path, string $html, ?int $ttl = null): void
    {
        $nonce = $this->nonce->current();
        $value = null !== $nonce && '' !== $nonce && str_contains($html, $nonce) ? self::tokenize($html, $nonce) : $html;

        $this->cache->put(self::key($path), $value, null === $ttl ? null : Duration::seconds($ttl));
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

    /**
     * Replaces the request's nonce in HTML with a unique marker before storing,
     * so cached pages never persist or leak a previous visitor's nonce.
     *
     * @return array{html: string, nonce_marker: string}
     */
    private static function tokenize(string $html, string $nonce): array
    {
        $marker = '__lapis_csp_nonce_' . bin2hex(random_bytes(16)) . '__';

        return [
            'html' => str_replace($nonce, $marker, $html),
            'nonce_marker' => $marker,
        ];
    }

    /** The cached value as HTML (null for anything else), substituting a fresh nonce on cache hit. */
    private function resolve(mixed $cached): ?string
    {
        if (is_string($cached)) {
            return '' === $cached ? null : $cached;
        }

        if (! is_array($cached)) {
            return null;
        }

        /** @var mixed $html */
        $html = $cached['html'] ?? null;
        /** @var mixed $marker */
        $marker = $cached['nonce_marker'] ?? null;

        if (! is_string($html) || '' === $html || ! is_string($marker) || '' === $marker) {
            return null;
        }

        return str_replace($marker, $this->nonce->value(), $html);
    }

    /** Cache keys may not hold / and the like: the path is hashed. */
    private static function key(string $path): string
    {
        return 'page.' . hash('xxh128', '/' . trim($path, characters: '/'));
    }
}
