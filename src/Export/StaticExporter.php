<?php

declare(strict_types=1);

namespace Lapis\Export;

use FilesystemIterator;
use InvalidArgumentException;
use Lapis\Content\Page;
use Lapis\Mail\MailStatus;
use Lapis\Paths;
use Lapis\Routing\FileRouter;
use Lapis\Routing\ResolvedPage;
use Lapis\Routing\RouteFile;
use Lapis\Seo\Sitemap;
use Lapis\View\PageRenderer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tempest\Container\Singleton;
use Tempest\Http\GenericRequest;
use Tempest\Http\Method;
use Tempest\Http\Status;
use Tempest\Router\Router;
use Throwable;

use function array_any;
use function array_map;
use function basename;
use function copy;
use function count;
use function explode;
use function file_put_contents;
use function implode;
use function in_array;
use function is_dir;
use function is_string;
use function ltrim;
use function pathinfo;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function Tempest\Intl\translate;
use function Tempest\Support\Filesystem\create_directory;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function Tempest\Support\Filesystem\ensure_directory_empty;
use function trim;

use const PATHINFO_EXTENSION;

/**
 * Renders the public site into plain files: every page the sitemap lists
 * (all languages), the extension routes (feed.xml), sitemap.xml, robots.txt,
 * 404.html and the files of public/ and the uploads. Pages go through the
 * router as an anonymous visitor's GET request, so middleware, loaders and
 * templates behave as on the live site. Guide: docs/deploy.md.
 *
 * @phpstan-type Result array{pages: int, assets: int, skipped: list<array{path: string, reason: string}>, output: string}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect rendering, copying and the output folder's safety checks of one command.
final readonly class StaticExporter
{
    /** Never copied from public/: the editor's own files. */
    private const array EXCLUDED = ['_lapis'];

    /** The site's own folders: never an output (and never emptied by --clean). */
    private const array SITE_FOLDERS = ['app', 'assets', 'components', 'data', 'forms', 'lang', 'pages', 'public', 'storage', 'vendor'];

    /** Never copied: scripts and server settings. */
    private const array SCRIPTS = ['php', 'phtml', 'phar'];

    /** The site's folders, the page list, the router, the 404 renderer and the base address. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private Paths $paths,
        private Sitemap $sitemap,
        private FileRouter $router,
        private PageRenderer $renderer,
        private Router $http,
        private MailStatus $mail,
    ) {}

    /**
     * Writes the site into $output (default dist/), emptied first with $clean.
     *
     * @param string|null $baseUrl the address of the static host, used for canonicals and the sitemap instead of BASE_URI
     *
     * @return Result
     *
     * @throws InvalidArgumentException the output folder is not a safe place to write
     */
    // @mago-expect lint:no-boolean-flag-parameter the --clean option.
    public function export(?string $output = null, ?string $baseUrl = null, bool $clean = false): array
    {
        $target = $this->target($output ?? 'dist');

        $exists = is_dir($target);

        if ($clean && $exists) {
            ensure_directory_empty($target);
        }

        create_directory($target);

        $previous = $this->mail->baseUriOverride;
        $this->mail->baseUriOverride = null === $baseUrl ? $previous : rtrim($baseUrl, characters: '/');

        try {
            $result = $this->pages($target);
        } finally {
            $this->mail->baseUriOverride = $previous;
        }

        $copied = [...$this->copy($this->paths->public(), $target, ''), ...$this->copy($this->paths->uploads(), $target, 'uploads')];

        $compiled = is_dir($this->paths->public('assets'));
        $hasSources = is_dir($this->paths->assets());

        if (! $compiled && $hasSources) {
            $result['skipped'][] = ['path' => '/assets', 'reason' => 'not compiled: run ./lapis assets:compile first'];
        }

        return ['pages' => $result['pages'], 'assets' => count($copied), 'skipped' => $result['skipped'], 'output' => $target];
    }

    /**
     * Renders every public URL into the target.
     *
     * @return array{pages: int, skipped: list<array{path: string, reason: string}>}
     *
     * @throws InvalidArgumentException
     */
    private function pages(string $target): array
    {
        $paths = [];

        foreach ($this->sitemap->entries() as $entry) {
            $paths[] = $entry['path'];
        }

        // Route files named like a file (feed.xml, closed.json) are fetched too; those without a GET answer are skipped. API paths have no extension.
        foreach ($this->router->routes() as $route) {
            $isRoute = $route->isStatic() && RouteFile::is($route->file);

            $extension = str_contains(basename($route->pattern()), '.');

            if ($isRoute && $extension) {
                $paths[] = trim($route->pattern(), characters: '/');
            }
        }

        $pages = 0;
        $skipped = [];

        foreach ([...$paths, 'sitemap.xml', 'robots.txt'] as $path) {
            $body = in_array('..', explode('/', $path), strict: true) ? ['reason' => 'the path leaves the output folder'] : $this->fetch($path);

            if (is_string($body)) {
                $this->write($target, $path, $body);
                $pages++;

                continue;
            }

            $skipped[] = ['path' => "/{$path}", 'reason' => $body['reason']];
        }

        // Rendered directly: asking the router for a missing URL would count a visit in the 404 log.
        $notFound = new ResolvedPage(Page::virtual('', translate('lapis.view.page_not_found')), $this->router->notFoundTemplate());
        $this->write($target, '404.html', $this->renderer->render($notFound, notFound: true));

        return ['pages' => $pages + 1, 'skipped' => $skipped];
    }

    /** Writes a page's HTML to its file in the target. */
    private function write(string $target, string $path, string $html): void
    {
        $file = "{$target}/" . self::file($path);

        create_directory_for_file($file);
        file_put_contents($file, $html);
    }

    /**
     * The response body of an anonymous GET, or why there is none.
     *
     * @return string|array{reason: string}
     */
    private function fetch(string $path): string|array
    {
        $uri = '/' . implode('/', array_map(rawurlencode(...), explode('/', $path)));

        try {
            // A query keeps the page cache out: a page rendered for another base URL must not be served live.
            $response = $this->http->dispatch(new GenericRequest(Method::GET, "{$uri}?_lapis_export=1"));
        } catch (Throwable $error) {
            return ['reason' => "failed: {$error->getMessage()}"];
        }

        $body = $response->body;

        return match (true) {
            Status::OK !== $response->status => ['reason' => "answered {$response->status->value} (sign-in, redirect or missing)"],
            ! is_string($body) => ['reason' => 'the answer is not plain text'],
            default => $body,
        };
    }

    /** /about → about/index.html, /feed.xml → feed.xml, / → index.html. */
    private static function file(string $path): string
    {
        $path = trim($path, characters: '/');

        return match (true) {
            '' === $path => 'index.html',
            str_contains(basename($path), '.') => $path,
            default => "{$path}/index.html",
        };
    }

    /**
     * Copies a folder's files below $prefix of the target, except scripts and dotfiles.
     *
     * @return array<string, true> the written files, keyed by path in the target
     */
    private function copy(string $from, string $target, string $prefix): array
    {
        $copied = [];

        $exists = is_dir($from);

        if (! $exists) {
            return $copied;
        }

        // public/uploads may link to storage/uploads: follow links, as the web server does.
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $relative = ltrim(substr($file->getPathname(), strlen($from)), characters: '/');
            $first = explode('/', $relative)[0];
            $hidden = array_any(explode('/', $relative), static fn (string $part): bool => str_starts_with($part, '.'));
            $editor = '' === $prefix && in_array($first, self::EXCLUDED, strict: true);
            $script = in_array(pathinfo($relative, PATHINFO_EXTENSION), self::SCRIPTS, strict: true);
            $isFile = $file->isFile();

            if ($hidden || $editor || $script || ! $isFile) {
                continue;
            }

            $to = '' === $prefix ? $relative : "{$prefix}/{$relative}";
            create_directory_for_file("{$target}/{$to}");
            copy($file->getPathname(), "{$target}/{$to}");
            $copied[$to] = true;
        }

        return $copied;
    }

    /**
     * The absolute output folder; never the site, a folder above it, one of its folders, or a path with "..".
     *
     * @throws InvalidArgumentException
     */
    private function target(string $output): string
    {
        $absolute = str_starts_with($output, '/') ? $output : $this->paths->root($output);
        $parts = explode('/', $absolute);
        $root = rtrim($this->paths->root, characters: '/');
        $clean = rtrim($absolute, characters: '/');
        // The site itself or any folder above it: the site's path starts with the output's.
        $unsafe =
            in_array('..', $parts, strict: true)
            || '' === $clean
            || str_starts_with("{$root}/", "{$clean}/")
            || in_array(substr($clean, strlen($root) + 1), self::SITE_FOLDERS, strict: true);

        if ($unsafe) {
            throw new InvalidArgumentException("Refusing to export into {$output}: choose a folder of its own, such as dist.");
        }

        return $clean;
    }
}
