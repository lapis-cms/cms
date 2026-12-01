<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Closure;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Middleware\BasicAuth;
use Lapis\Middleware\NoIndex;
use Lapis\Middleware\RequireEditor;
use Lapis\Middleware\RequireRole;
use Lapis\Routing\FileRouter;
use Lapis\Routing\HandlerInvoker;
use Lapis\Routing\PageMiddleware;
use Lapis\Routing\Paths;
use Lapis\Routing\RouteFile;
use Lapis\Settings\Settings;
use Lapis\Support\SiteFile;
use Lapis\Support\Value;
use Lapis\Validation\ValueType;
use Lapis\View\Cms;
use Lapis\View\PageTemplate;
use ReflectionFunction;
use Tempest\Container\Singleton;

use function array_values;
use function filemtime;
use function gmdate;
use function in_array;
use function is_array;
use function is_iterable;
use function is_string;
use function ksort;
use function substr;
use function Tempest\Container\get;
use function trim;

/**
 * The pages a search engine may list: static routes and published page
 * records, except hidden, noindex, sitemap_exclude, and pages behind
 * BasicAuth / RequireEditor / RequireRole / NoIndex middleware.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect the pages a search engine may list, from page files, records and #[Paths] functions.
final readonly class Sitemap
{
    /** Middleware that keeps a page out of the sitemap. */
    private const array PRIVATE = [BasicAuth::class, RequireEditor::class, RequireRole::class, NoIndex::class];

    /** The router, the pages and the page middleware. */
    public function __construct(
        private FileRouter $router,
        private PageRepository $pages,
        private PageMiddleware $middleware,
    ) {}

    /** @return list<array{path: string, lastmod: ?string}> sorted by path */
    // @mago-expect lint:halstead page files, data-driven pages and records, merged in that order.
    public function entries(): array
    {
        $entries = [];

        foreach ($this->router->routes() as $route) {
            // Route files (feeds, APIs, webhooks) are not pages.
            $static = $route->isStatic();
            $routeFile = RouteFile::is($route->file);
            $skip = ! $static || null === $route->file || $routeFile;

            if ($skip) {
                continue;
            }

            $path = trim($route->pattern(), characters: '/');
            $record = $this->pages->findByPath($path);
            $entries[$path] = null === $record
                ? ['path' => $path, 'lastmod' => gmdate('Y-m-d', (int) filemtime($route->file))]
                : $this->fromRecord($record);
        }

        // Data-driven pages list their parameters with a #[Paths] function.
        foreach ($this->router->routes() as $route) {
            $file = $route->file;

            $static = $route->isStatic();
            $attributes = null === $file ? [] : RouteFile::attributes($file);
            $skip = $static || null === $file || ! in_array('Paths', $attributes, strict: true);

            if ($skip) {
                continue;
            }

            foreach ($this->pathsOf($file) as $params) {
                $path = $route->build($params);

                if (null === $path) {
                    continue;
                }

                /** @var mixed $lastmod */
                $lastmod = $params['lastmod'] ?? null;
                $entries[$path] ??= ['path' => $path, 'lastmod' => is_string($lastmod) ? substr($lastmod, offset: 0, length: 10) : null];
            }
        }

        foreach ($this->pages->query(limit: 50_000) as $page) {
            if (null !== ($entries[$page->path] ?? null)) {
                continue;
            }

            $resolved = $this->router->resolve($page->path);
            $entries[$page->path] = null === $resolved ? null : $this->fromRecord($page);
        }

        $visible = [];

        foreach ($entries as $path => $entry) {
            $skip = null === $entry || $this->isPrivate($entry['path']);

            if ($skip) {
                continue;
            }

            $visible[$path] = $entry;
        }

        ksort($visible);

        return array_values($visible);
    }

    /** @return list<array<string, mixed>> the parameters of each page a #[Paths] function lists */
    private function pathsOf(string $file): array
    {
        $cms = get(Cms::class);
        $data = ['page' => Page::virtual(''), 'params' => [], 'site' => get(Settings::class), 'cms' => $cms];

        $routeFile = RouteFile::is($file);
        /** @var mixed $returned */
        $returned = $routeFile ? SiteFile::run($file, $data) : get(PageTemplate::class)->prepare($file, $data)[1];
        $candidates = is_array($returned) ? $returned : [$returned];

        /** @var mixed $candidate */
        foreach ($candidates as $candidate) {
            $skip = ! $candidate instanceof Closure || new ReflectionFunction($candidate)->getAttributes(Paths::class) === [];

            if ($skip) {
                continue;
            }

            /** @var mixed $paths */
            $paths = get(HandlerInvoker::class)->call($candidate, $data);
            $list = [];

            /** @var mixed $params */
            foreach (is_iterable($paths) ? $paths : [] as $params) {
                if (! is_array($params)) {
                    continue;
                }

                $list[] = Value::named($params);
            }

            return $list;
        }

        return [];
    }

    /** @return array{path: string, lastmod: ?string}|null */
    private function fromRecord(Page $page): ?array
    {
        if (! $page->isPublished() || ValueType::yes($page->meta('noindex')) || ValueType::yes($page->meta('sitemap_exclude'))) {
            return null;
        }

        return ['path' => $page->path, 'lastmod' => null === $page->updatedAt ? null : substr($page->updatedAt, offset: 0, length: 10)];
    }

    /** Whether a path is behind sign-in or marked noindex. */
    private function isPrivate(string $path): bool
    {
        foreach ($this->middleware->for($path) as $middleware) {
            foreach (self::PRIVATE as $class) {
                if ($middleware instanceof $class) {
                    return true;
                }
            }
        }

        return false;
    }
}
