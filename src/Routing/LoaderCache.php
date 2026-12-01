<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Lapis\Events\DataChanged;
use Tempest\Cache\Cache;
use Tempest\Container\Singleton;
use Tempest\Container\Tag;
use Tempest\DateTime\Duration;
use Tempest\EventBus\EventHandler;

use function array_unique;
use function array_values;
use function hash;
use function in_array;
use function is_array;
use function is_scalar;

/**
 * @internal Results of #[Cached] loaders, in Tempest's cache: a cache of
 * their own (tag "lapis-loaders", storage/cache/loaders; CACHE_LAPIS_LOADERS_ENABLED=false
 * switches it off). A loader with tables is forgotten when one of them changes:
 * each table keeps the list of the entries that depend on it.
 */
#[Singleton]
final readonly class LoaderCache
{
    /** The cache's container tag (Kernel\Configuration gives it storage/cache/loaders). */
    public const string TAG = 'lapis-loaders';

    /** The loaders' own cache (storage/cache/loaders). */
    public function __construct(
        #[Tag(self::TAG)]
        private Cache $cache,
    ) {}

    /** A loader's cached result, or null. The rule is the loader's #[Cached] (unused when reading). */
    public function get(string $key, Cached $_rule): mixed
    {
        return $this->cache->get(self::entry($key));
    }

    /** Only plain data (arrays and scalars) is cached. */
    public function put(string $key, Cached $rule, mixed $value): void
    {
        if (! self::plain($value)) {
            return;
        }

        $entry = self::entry($key);
        $this->cache->put($entry, $value, null === $rule->ttl ? null : Duration::seconds($rule->ttl));

        foreach ($rule->tables as $table) {
            /** @var mixed $stored */
            $stored = $this->cache->get(self::index($table));
            $entries = is_array($stored) ? $stored : [];

            if (! in_array($entry, $entries, strict: true)) {
                $this->cache->put(self::index($table), array_values(array_unique([...$entries, $entry])));
            }
        }
    }

    /** Forgets every result cached for a table (its records changed). */
    public function forgetTable(string $table): void
    {
        /** @var mixed $entries */
        $entries = $this->cache->get(self::index($table));

        /** @var mixed $entry */
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $this->cache->remove((string) $entry);
        }

        $this->cache->remove(self::index($table));
    }

    /** Forgets every cached result. */
    public function flush(): void
    {
        $this->cache->clear();
    }

    /** A record changed: the results that read its table go. */
    #[EventHandler]
    public function onDataChanged(DataChanged $event): void
    {
        $this->forgetTable($event->table);
    }

    /** Cache keys may not hold {}()/\@: and the like: a loader's key is hashed. */
    private static function entry(string $key): string
    {
        return 'loader.' . hash('xxh128', $key);
    }

    /** The key of a table's list of cached results. */
    private static function index(string $table): string
    {
        return 'table.' . hash('xxh128', $table);
    }

    /**
     * Whether a value is only arrays and scalars (no objects, which may not unserialize the same).
     *
     * @pure
     */
    private static function plain(mixed $value): bool
    {
        if (is_array($value)) {
            /** @var mixed $item */
            foreach ($value as $item) {
                if (! self::plain($item)) {
                    return false;
                }
            }

            return true;
        }

        return null === $value || is_scalar($value);
    }
}
