<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Closure;
use InvalidArgumentException;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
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

use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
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
 *
 * Multilingual sites list every language, each entry with its hreflang alternates.
 *
 * @phpstan-type Entry array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the pages a search engine may list, from page files, records and #[Paths] functions.
final readonly class Sitemap
{
    /** Middleware that keeps a page out of the sitemap. */
    private const array PRIVATE = [BasicAuth::class, RequireEditor::class, RequireRole::class, NoIndex::class];

    /** The router, the pages, the page middleware, the locales and the config. */
    public function __construct(
        private FileRouter $router,
        private PageRepository $pages,
        private PageMiddleware $middleware,
        private LocaleContext $locales,
        private LapisConfig $config,
    ) {}

    /** @return list<array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}> sorted by path
     *
     * @throws InvalidArgumentException
     */
    public function entries(): array
    {
        $multilingual = $this->locales->isMultilingual();
        $entries = $multilingual ? $this->multilingualEntries() : $this->singleEntries();
        $visible = [];

        foreach ($entries as $path => $entry) {
            $skip = null === $entry || $this->isPrivate($multilingual ? $this->locales->stripPrefix($entry['path'])['path'] : $entry['path']);

            if ($skip) {
                continue;
            }

            $visible[$path] = $entry;
        }

        ksort($visible);

        return array_values($visible);
    }

    /** @return array<string, array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}|null> */
    private function singleEntries(): array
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
                ? ['path' => $path, 'lastmod' => gmdate('Y-m-d', (int) filemtime($route->file)), 'alternates' => []]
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
                $entries[$path] ??= ['path' => $path, 'lastmod' => is_string($lastmod) ? substr($lastmod, offset: 0, length: 10) : null, 'alternates' => []];
            }
        }

        foreach ($this->pages->query(limit: 50_000) as $page) {
            if (null !== ($entries[$page->path] ?? null)) {
                continue;
            }

            $resolved = $this->router->resolve($page->path);
            $entries[$page->path] = null === $resolved ? null : $this->fromRecord($page);
        }

        return $entries;
    }

    /**
     * Every page in every language, keyed by its full URL path.
     *
     * @return array<string, array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}|null>
     *
     * @throws InvalidArgumentException
     */
    private function multilingualEntries(): array
    {
        $entries = $this->staticEntries();

        foreach (array_keys($this->locales->locales()) as $loc) {
            // #[Paths] functions run in each language; pages built by file are the same file in all of them.
            $this->locales->runInLocale($loc, function () use (&$entries, $loc): void {
                $entries += $this->pathEntries($loc);
            });

            foreach ($this->pages->query(limit: 50_000, locale: $loc) as $page) {
                $full = trim($page->url(), characters: '/');

                if (null !== ($entries[$full] ?? null)) {
                    continue;
                }

                $resolved = $this->router->resolve($page->path, $loc);
                $record = null === $resolved ? null : $this->fromRecord($page);
                $alternates = $this->config->linkTranslations || '' === $page->path ? $this->translationLinks($page) : [];
                $entries[$full] = null === $record ? null : [...$record, 'path' => $full, 'alternates' => $alternates];
            }
        }

        return $entries;
    }

    /**
     * Static file pages in every language where they are visible, linked to each other.
     *
     * @return array<string, array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}>
     */
    private function staticEntries(): array
    {
        $entries = [];

        foreach ($this->router->routes() as $route) {
            $static = $route->isStatic();
            $routeFile = RouteFile::is($route->file);
            $skip = ! $static || null === $route->file || $routeFile;

            if ($skip) {
                continue;
            }

            $inner = trim($route->pattern(), characters: '/');
            $found = [];

            foreach (array_keys($this->locales->locales()) as $loc) {
                $record = $this->pages->findByPath($inner, $loc);
                $fromRecord = null === $record ? null : $this->fromRecord($record);

                if (null !== $record && null === $fromRecord) {
                    continue;
                }

                $full = trim($this->locales->url($inner, $loc), characters: '/');
                $found[$loc] = ['path' => $full, 'lastmod' => $fromRecord['lastmod'] ?? gmdate('Y-m-d', (int) filemtime($route->file)), 'alternates' => []];
            }

            $paths = [];

            foreach ($found as $loc => $entry) {
                $paths[$loc] = $entry['path'];
            }

            $links = $this->config->linkTranslations || '' === $inner ? $this->links($paths) : [];

            foreach ($found as $entry) {
                $entry['alternates'] = $links;
                $entries[$entry['path']] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The #[Paths] pages of a language; call while it is the current one.
     *
     * @return array<string, array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}>
     */
    private function pathEntries(string $loc): array
    {
        $entries = [];

        foreach ($this->router->routes() as $route) {
            $file = $route->file;
            $attributes = null === $file || $route->isStatic() ? [] : RouteFile::attributes($file);
            $skip = null === $file || ! in_array('Paths', $attributes, strict: true);

            if ($skip) {
                continue;
            }

            foreach ($this->pathsOf($file, $loc) as $params) {
                $path = $route->build($params);

                if (null === $path) {
                    continue;
                }

                $full = trim($this->locales->url($path, $loc), characters: '/');
                /** @var mixed $lastmod */
                $lastmod = $params['lastmod'] ?? null;
                $entries[$full] ??= ['path' => $full, 'lastmod' => is_string($lastmod) ? substr($lastmod, offset: 0, length: 10) : null, 'alternates' => []];
            }
        }

        return $entries;
    }

    /**
     * The visible translations of a stored page as hreflang links.
     *
     * @return list<array{hreflang: string, path: string}>
     */
    private function translationLinks(Page $page): array
    {
        $paths = [];

        foreach ($this->pages->translations($page) as $code => $translation) {
            $visible = $this->fromRecord($translation);

            if (null === $visible) {
                continue;
            }

            $paths[$code] = trim($translation->url(), characters: '/');
        }

        return $this->links($paths);
    }

    /**
     * hreflang links with x-default (the default language's); none when the page exists in only one language.
     *
     * @param array<string, string> $paths locale => path
     *
     * @return list<array{hreflang: string, path: string}>
     */
    private function links(array $paths): array
    {
        if (count($paths) < 2) {
            return [];
        }

        $links = [];

        foreach ($paths as $code => $path) {
            $links[] = ['hreflang' => $code, 'path' => $path];
        }

        $default = $this->locales->default();

        if (array_key_exists($default, $paths)) {
            $links[] = ['hreflang' => 'x-default', 'path' => $paths[$default]];
        }

        return $links;
    }

    /** @return list<array<string, mixed>> the parameters of each page a #[Paths] function lists */
    private function pathsOf(string $file, ?string $locale = null): array
    {
        $cms = get(Cms::class);
        $data = ['page' => Page::virtual(''), 'params' => [], 'site' => get(Settings::class), 'cms' => $cms];

        if (null !== $locale) {
            $data['locale'] = $locale;
        }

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

    /** @return array{path: string, lastmod: ?string, alternates: list<array{hreflang: string, path: string}>}|null */
    private function fromRecord(Page $page): ?array
    {
        if (! $page->isPublished() || ValueType::yes($page->meta('noindex')) || ValueType::yes($page->meta('sitemap_exclude'))) {
            return null;
        }

        return ['path' => $page->path, 'lastmod' => null === $page->updatedAt ? null : substr($page->updatedAt, offset: 0, length: 10), 'alternates' => []];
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
