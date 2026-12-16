<?php

declare(strict_types=1);

namespace Lapis;

use function array_filter;
use function array_map;
use function dirname;
use function implode;
use function rtrim;
use function Tempest\Support\Filesystem\create_directory;
use function trim;

/**
 * Knows where everything lives in a Lapis project.
 */
// @mago-expect lint:too-many-methods one accessor per site folder, each a single line.
final readonly class Paths
{
    /** The site's root folder, and where its storage is. */
    public function __construct(
        public string $root,
        /** Defaults to {root}/storage; tests point it at a temporary folder. */
        public ?string $storageRoot = null,
    ) {}

    /**
     * A path in the site's root folder.
     *
     * @mutation-free
     */
    public function root(string ...$parts): string
    {
        return self::join($this->root, ...$parts);
    }

    /**
     * A path in pages/.
     *
     * @mutation-free
     */
    public function pages(string ...$parts): string
    {
        return self::join($this->root, 'pages', ...$parts);
    }

    /**
     * A path in components/.
     *
     * @mutation-free
     */
    public function components(string ...$parts): string
    {
        return self::join($this->root, 'components', ...$parts);
    }

    /**
     * A path in assets/.
     *
     * @mutation-free
     */
    public function assets(string ...$parts): string
    {
        return self::join($this->root, 'assets', ...$parts);
    }

    /**
     * A path in public/, the web server's document root.
     *
     * @mutation-free
     */
    public function public(string ...$parts): string
    {
        return self::join($this->root, 'public', ...$parts);
    }

    /**
     * A path in storage/ (a temporary folder in tests).
     *
     * @mutation-free
     */
    public function storage(string ...$parts): string
    {
        return self::join($this->storageRoot ?? self::join($this->root, 'storage'), ...$parts);
    }

    /** A path in storage/content. */
    public function content(string ...$parts): string
    {
        return $this->storage('content', ...$parts);
    }

    /** A path in storage/cache. */
    public function cache(string ...$parts): string
    {
        return $this->storage('cache', ...$parts);
    }

    /** A path in storage/uploads. */
    public function uploads(string ...$parts): string
    {
        return $this->storage('uploads', ...$parts);
    }

    /** A path in storage/forms (private form uploads, outside public/). */
    public function formFiles(string ...$parts): string
    {
        return $this->storage('forms', ...$parts);
    }

    /** A path in storage/logs. */
    public function logs(string ...$parts): string
    {
        return $this->storage('logs', ...$parts);
    }

    /**
     * Files shipped with the package itself (editor UI, internal views).
     *
     * @mutation-free
     */
    public function package(string ...$parts): string
    {
        return self::join(dirname(__DIR__), ...$parts);
    }

    /** Creates the storage folders. */
    public function ensureStorage(): void
    {
        foreach (['content', 'cache', 'uploads', 'logs'] as $dir) {
            create_directory($this->storage($dir), permissions: 0o775);
        }
    }

    /** Joins path parts with single slashes. */
    public static function join(string $base, string ...$parts): string
    {
        $parts = array_filter(array_map(static fn (string $p): string => trim($p, characters: '/'), $parts), static fn (string $p): bool => '' !== $p);

        return [] === $parts ? $base : rtrim($base, characters: '/') . '/' . implode('/', $parts);
    }
}
