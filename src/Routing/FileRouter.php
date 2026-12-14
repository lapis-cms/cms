<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Lapis\Auth\Auth;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Content\Preview;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
use Lapis\Support\Files;
use Tempest\Container\Singleton;

use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function preg_match;
use function serialize;
use function str_ends_with;
use function strcmp;
use function substr;
use function Tempest\Container\get;
use function trim;
use function ucfirst;
use function unserialize;
use function usort;

use const LOCK_EX;

/**
 * Maps URLs to template files in /pages (Next.js style).
 *
 * Resolution order for a request path:
 *   1. routes sorted by specificity (static > [param] > [...catchall]);
 *      dynamic routes only match when a page record exists for the path
 *      (published, or any status for logged in editors);
 *   2. a page record without a matching route, if `pages/_types/{type}.php` exists;
 *   3. otherwise 404 (`pages/_404.php`).
 *
 * For a page record matched by a dynamic route the template is picked as:
 *   `[slug].{type}.php` next to the route → `_types/{type}.php` → `[slug].php`.
 *
 * Files and folders starting with `_` are never routed.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods maps URLs to page files and records; the route table and its cache belong to it.
final class FileRouter
{
    /** A [param] or [...catchall] segment of a page file name, with an optional .type. */
    private const string PARAM = '/^\[(\.\.\.)?([a-zA-Z_][a-zA-Z0-9_]*)\](?:\.([a-z0-9][a-z0-9_-]*))?$/';

    /** @var list<FileRoute>|null */
    private ?array $routes = null;

    /** The site's folders, the pages, authentication, the config, the plugins (their pages) and the content language. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private readonly Paths $paths,
        private readonly PageRepository $pages,
        private readonly Auth $auth,
        private readonly LapisConfig $config,
        private readonly PluginRegistry $plugins,
        private readonly LocaleContext $locales,
    ) {}

    /** Whether a page file (not a route file) answers the path: a static page that needs no record. */
    public function hasStaticRoute(string $path): bool
    {
        $path = trim($path, characters: '/');
        $segments = '' === $path ? [] : explode('/', $path);

        foreach ($this->routes() as $route) {
            if (null === $route->match($segments) || ! $route->isStatic()) {
                continue;
            }

            return null !== $route->file && ! RouteFile::is($route->file);
        }

        return false;
    }

    /** The page file and record a URL path (without a language prefix) means in a language (default: the current one), null for none. */
    // @mago-expect lint:halstead the resolution order (route file, record, loader, type template) reads as one sequence.
    public function resolve(string $path, ?string $locale = null): ?ResolvedPage
    {
        // Tempest already URL-decodes the request path once; decoding again would diverge from PageMiddleware.
        $path = trim($path, characters: '/');
        $loc = $locale ?? $this->locales->current();
        $segments = '' === $path ? [] : explode('/', $path);
        $record = null;
        $recordLoaded = false;

        foreach ($this->routes() as $route) {
            $params = $route->match($segments);

            if (null === $params) {
                continue;
            }

            $isStatic = $route->isStatic();

            if ($isStatic) {
                $page = $this->pages->findByPath($path, $loc);

                $hidden = null !== $page && ! $this->visible($page);

                if ($hidden) {
                    return null;
                }

                if (null === $route->file) {
                    continue;
                }

                return new ResolvedPage($page ?? Page::virtual($path, '', $loc), $route->file, $params, $route);
            }

            // A route file (a function, no template) needs no page record.
            $routeFile = RouteFile::is($route->file);

            if ($routeFile && null !== $route->file) {
                return new ResolvedPage(Page::virtual($path, '', $loc), $route->file, $params, $route);
            }

            if (! $recordLoaded) {
                $record = $this->pages->findByPath($path, $loc);
                $recordLoaded = true;
            }

            // A template with a #[Get] loader decides itself whether the page exists.
            $loaderDecides = (null === $record || ! $this->visible($record)) && null !== $route->file && RouteFile::hasLoader($route->file);

            if ($loaderDecides) {
                return new ResolvedPage(Page::virtual($path, '', $loc), $route->file, $params, $route);
            }

            $hidden = null === $record || ! $this->visible($record);

            if ($hidden) {
                continue;
            }

            $template = $route->variants[$record->type] ?? $this->typeTemplate($record->type) ?? $route->file;

            if (null !== $template) {
                return new ResolvedPage($record, $template, $params, $route);
            }
        }

        $record = $recordLoaded ? $record : $this->pages->findByPath($path, $loc);

        if (null === $record) {
            return null;
        }

        $visible = $this->visible($record);
        $template = $visible ? $this->typeTemplate($record->type) : null;

        return null === $template ? null : new ResolvedPage($record, $template, []);
    }

    /** Which template would render the given page record (used to validate new pages). */
    public function templateFor(string $path, string $type): ?string
    {
        $validType = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $type);

        if (! $validType) {
            return null;
        }

        $path = trim($path, characters: '/');
        $segments = '' === $path ? [] : explode('/', $path);

        foreach ($this->routes() as $route) {
            if ($route->match($segments) === null) {
                continue;
            }

            $isStatic = $route->isStatic();

            if ($isStatic) {
                return $route->file;
            }

            $template = $route->variants[$type] ?? $this->typeTemplate($type) ?? $route->file;

            if (null !== $template) {
                return $template;
            }
        }

        return $this->typeTemplate($type);
    }

    /** The 404 template: the site's pages/_404.php, else Lapis's own. */
    public function notFoundTemplate(): string
    {
        $file = $this->paths->pages('_404.php');

        $exists = is_file($file);

        return $exists ? $file : $this->paths->package('resources/views/404.view.php');
    }

    /** @return array<string, string> type => label */
    public function pageTypes(): array
    {
        $types = [...$this->config->pageTypes, ...$this->plugins->pageTypes];

        foreach ($this->routes() as $route) {
            foreach (array_keys($route->variants) as $type) {
                $types[$type] ??= ucfirst($type);
            }
        }

        foreach (Files::glob($this->paths->pages('_types/*.php')) as $file) {
            $type = basename($file, suffix: '.php');
            $types[$type] ??= ucfirst($type);
        }

        return $types;
    }

    /** @return list<FileRoute> */
    public function routes(): array
    {
        if (null !== $this->routes) {
            return $this->routes;
        }

        $cache = $this->paths->cache('routes.php');

        $hasCache = $this->config->pageCacheEnabled() && is_file($cache);

        if ($hasCache) {
            /** @var mixed $cached */
            $cached = unserialize((string) file_get_contents($cache), ['allowed_classes' => [FileRoute::class]]);

            if (is_array($cached)) {
                /** @var list<FileRoute> $cached */
                return $this->routes = $cached;
            }
        }

        /** @var array<string, FileRoute> $routes */
        $routes = [];

        // Plugin folders first, so the site's own file wins for the same route.
        foreach ($this->plugins->pages as ['directory' => $directory, 'prefix' => $prefix]) {
            $base = array_map(
                /** @return array{0: 'static', 1: string} */
                static fn (string $part): array => ['static', $part],
                '' === $prefix ? [] : explode('/', $prefix),
            );
            $this->scan($directory, $base, $routes);
        }

        $this->scan($this->paths->pages(), [], $routes);

        $sorted = array_values($routes);
        usort($sorted, static fn (FileRoute $a, FileRoute $b): int => strcmp($a->rank(), $b->rank()));

        $pageCacheEnabled = $this->config->pageCacheEnabled();

        if ($pageCacheEnabled) {
            file_put_contents($cache, serialize($sorted), LOCK_EX);
        }

        return $this->routes = $sorted;
    }

    /**
     * @param list<array{0: 'static'|'param'|'catchall', 1: string}> $segments
     * @param array<string, FileRoute> $routes
     * @param-out array<string, FileRoute> $routes
     */
    private function scan(string $dir, array $segments, array &$routes): void
    {
        $isDir = is_dir($dir);

        if (! $isDir) {
            return;
        }

        $entries = Files::scan($dir);

        foreach ($entries as $entry) {
            if ('.' === $entry[0] || '_' === $entry[0]) {
                continue;
            }

            $full = "{$dir}/{$entry}";

            $isDir = is_dir($full);

            if ($isDir) {
                $this->scan($full, [...$segments, $this->segment($entry)], $routes);
                continue;
            }

            if (! str_ends_with($entry, '.php')) {
                continue;
            }

            $base = substr($entry, offset: 0, length: -4);

            if (str_ends_with($base, '.view')) {
                $base = substr($base, offset: 0, length: -5);
            }

            $type = null;
            $routeSegments = $segments;
            $m = [];

            $matched = 1 === preg_match(self::PARAM, $base, $m);

            if ($matched) {
                $routeSegments[] = ['' === ($m[1] ?? '') ? 'param' : 'catchall', $m[2] ?? ''];
                $type = $m[3] ?? null;
            }

            if (! $matched && 'index' !== $base) {
                $routeSegments[] = ['static', $base];
            }

            $key = implode(
                '/',
                array_map(
                    /** @param array{0: 'static'|'param'|'catchall', 1: string} $s */
                    static fn (array $s): string => 'static' === $s[0] ? "s:{$s[1]}" : $s[0],
                    $routeSegments,
                ),
            );
            $existing = $routes[$key] ?? new FileRoute($routeSegments, null);

            $routes[$key] =
                null === $type || '' === $type
                    ? new FileRoute($routeSegments, $full, $existing->variants)
                    : new FileRoute($existing->segments, $existing->file, [...$existing->variants, $type => $full]);
        }
    }

    /** @return array{0: 'static'|'param'|'catchall', 1: string} */
    private function segment(string $name): array
    {
        $m = [];

        $matched = 1 === preg_match(self::PARAM, $name, $m);

        if ($matched) {
            return ['' === ($m[1] ?? '') ? 'param' : 'catchall', $m[2] ?? ''];
        }

        return ['static', $name];
    }

    /** The site's template of a page type, null for none. */
    private function typeTemplate(string $type): ?string
    {
        $valid = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $type);

        if (! $valid) {
            return null;
        }

        $file = $this->paths->pages('_types', "{$type}.php");

        $exists = is_file($file);

        return $exists ? $file : null;
    }

    /** Whether a page record is shown: published, or to an editor, or in a preview. */
    private function visible(Page $page): bool
    {
        $signedIn = $this->auth->check();
        $previewed = get(Preview::class)->allows($page->path);

        return $page->isPublished() || $signedIn || $previewed;
    }
}
