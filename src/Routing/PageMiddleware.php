<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Closure;
use Lapis\Middleware\Maintenance;
use Lapis\Middleware\Redirects;
use Lapis\Middleware\Skip;
use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
use Lapis\SiteCodeWasInvalid;
use Lapis\Support\SiteFile;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function array_filter;
use function array_key_exists;
use function array_reverse;
use function array_values;
use function class_exists;
use function dirname;
use function explode;
use function fnmatch;
use function get_debug_type;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * File-based middleware: `_middleware.php` in a folder of /pages applies to
 * every URL under that folder, inherited from the root down (Next.js style).
 *
 *   pages/_middleware.php            every page
 *   pages/clients/_middleware.php    /clients and everything below it
 *
 * The file returns a list. An item is a Tempest HttpMiddleware (instance or
 * class name, resolved from the container) or a closure:
 *
 *   return [
 *       new BasicAuth('client', 'secret'),
 *       fn (Request $request, Closure $next) => $next($request)->addHeader('X-Robots-Tag', 'noindex'),
 *       'prices' => [new Cache(ttl: 600)],        // only /{folder}/prices
 *       'archive/*' => new Skip(NoIndex::class),   // drop an inherited middleware
 *   ];
 *
 * Outer folders run first. Middleware runs before the page cache, so a
 * password-protected page is never served from cache without the password.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect _middleware.php files: finding, loading and running them along a path.
final class PageMiddleware
{
    /** The middleware file of a page folder. */
    public const string FILE = '_middleware.php';

    /** @var array<string, list<array{0: ?string, 1: HttpMiddleware|Closure}>> file => [path pattern or null, middleware] */
    private array $loaded = [];

    /** The site's folders and the container middleware classes are made with. */
    public function __construct(
        private readonly Paths $paths,
        private readonly Container $container,
    ) {}

    /** @return list<string> middleware files for a URL path, outermost first */
    public function files(string $path): array
    {
        $segments = array_values(array_filter(explode('/', trim($path, characters: '/')), static fn (string $s): bool => '' !== $s));
        $files = [];
        $dir = $this->paths->pages();

        for ($i = 0;; $i++) {
            $file = $dir . '/' . self::FILE;

            $isFile = is_file($file);

            if ($isFile) {
                $files[] = $file;
            }

            // Only real folders: `_` folders are private, `[param]` folders are not entered.
            $next = $segments[$i] ?? null;

            $private = null === $next || str_starts_with($next, '_') || str_starts_with($next, '.');

            if ($private) {
                break;
            }

            $isDir = is_dir("{$dir}/{$next}");

            if (! $isDir) {
                break;
            }

            $dir .= "/{$next}";
        }

        return $files;
    }

    /**
     * @return list<HttpMiddleware|Closure>
     */
    public function for(string $path): array
    {
        // Collapse repeated slashes so relative path checks match folder traversal.
        $path = implode('/', array_values(array_filter(explode('/', trim($path, characters: '/')), static fn (string $s): bool => '' !== $s)));

        // Built in: `./lapis down` puts every page into maintenance.
        $stack = [$this->container->get(Maintenance::class), $this->container->get(Redirects::class)];

        // Plugins' middleware, before the site's own files.
        foreach ($this->container->get(PluginRegistry::class)->middleware as [$pattern, $middleware]) {
            if (null !== $pattern && ! self::matches($pattern, $path)) {
                continue;
            }

            $stack[] = $this->resolve($middleware, 'a plugin');
        }

        foreach ($this->files($path) as $file) {
            $folder = trim(substr(dirname($file), strlen($this->paths->pages())), characters: '/');
            $relative = '' === $folder ? $path : ltrim(substr($path, strlen($folder)), characters: '/');

            foreach ($this->load($file) as [$pattern, $middleware]) {
                if (null !== $pattern && ! self::matches($pattern, $relative)) {
                    continue;
                }

                // Skip removes middleware inherited from outer folders (or listed earlier).
                $stack = $middleware instanceof Skip
                    ? array_values(array_filter($stack, static fn (HttpMiddleware|Closure $m): bool => ! $middleware->skips($m)))
                    : [...$stack, $middleware];
            }
        }

        return $stack;
    }

    /**
     * `''` = the folder itself, `contact`, `blog/*` (`*` also matches `/`).
     *
     * @pure
     */
    private static function matches(string $pattern, string $relative): bool
    {
        $pattern = trim($pattern, characters: '/');

        return $pattern === $relative || '' !== $pattern && fnmatch($pattern, $relative);
    }

    /**
     * @param Closure(Request): Response $handler
     */
    public function run(Request $request, string $path, Closure $handler): Response
    {
        return $this->through($this->for($path), $request, $handler);
    }

    /**
     * Runs a request through the given middleware (instances, class names or closures).
     *
     * @param list<HttpMiddleware|Closure|string> $stack
     * @param Closure(Request): Response $handler
     */
    public function through(array $stack, Request $request, Closure $handler): Response
    {
        $next = $handler;

        $resolved = [];

        foreach ($stack as $item) {
            $resolved[] = $this->resolve($item, 'a page function');
        }

        /** @var HttpMiddleware|Closure(Request, Closure(Request): Response): Response $middleware */
        foreach (array_reverse($resolved) as $middleware) {
            $inner = $next;
            $next = $middleware instanceof Closure
                ? static fn (Request $request): Response => $middleware($request, $inner)
                : static fn (Request $request): Response => $middleware($request, new HttpMiddlewareCallable($inner));
        }

        return $next($request);
    }

    /**
     * @return list<array{0: ?string, 1: HttpMiddleware|Closure}> [path pattern or null, middleware]
     */
    private function load(string $file): array
    {
        if (array_key_exists($file, $this->loaded)) {
            return $this->loaded[$file];
        }

        /** @var mixed $items */
        $items = SiteFile::run($file);
        $name = substr($file, strlen($this->paths->root) + 1);

        if (! is_array($items)) {
            throw new SiteCodeWasInvalid("{$name} must return a list of middleware.");
        }

        $entries = [];

        /** @var mixed $item */
        foreach ($items as $key => $item) {
            // 'contact' => [...]: only for that path below this folder.
            if (is_string($key)) {
                /** @var mixed $inner */
                foreach (is_array($item) ? $item : [$item] as $inner) {
                    $entries[] = [$key, $this->resolve($inner, $name)];
                }

                continue;
            }

            $entries[] = [null, $this->resolve($item, $name)];
        }

        return $this->loaded[$file] = $entries;
    }

    /** A middleware entry of a file as a middleware or closure; anything else is a bug. */
    private function resolve(mixed $item, string $file): HttpMiddleware|Closure
    {
        $isClass = is_string($item) && class_exists($item);

        if ($isClass) {
            /** @var mixed $item */
            $item = $this->container->get($item);
        }

        if ($item instanceof HttpMiddleware || $item instanceof Closure) {
            return $item;
        }

        throw new SiteCodeWasInvalid(sprintf(
            'Invalid middleware in %s: expected a closure or %s, got %s.',
            $file,
            HttpMiddleware::class,
            get_debug_type($item),
        ));
    }
}
