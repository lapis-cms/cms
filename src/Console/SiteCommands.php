<?php

declare(strict_types=1);

namespace Lapis\Console;

use FilesystemIterator;
use Lapis\Content\ScheduledPublishing;
use Lapis\Database\Db;
use Lapis\Http\PageCache;
use Lapis\Middleware\Maintenance;
use Lapis\Paths;
use Lapis\Routing\FileRouter;
use Lapis\Routing\LoaderCache;
use Lapis\Routing\PageMiddleware;
use Lapis\Routing\RouteFile;
use Lapis\Support\Files;
use Lapis\View\CompiledViews;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_unique;
use function array_values;
use function base64_encode;
use function basename;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function gmdate;
use function implode;
use function in_array;
use function is_file;
use function json_encode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;
use function symlink;
use function Tempest\Clock\now;
use function Tempest\Container\get;
use function Tempest\internal_storage_path;
use function trim;
use function unlink;

use const JSON_UNESCAPED_UNICODE;

// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods setup, routes, cache, maintenance and storage commands, each short; grouped as Tempest groups commands.
final readonly class SiteCommands
{
    /** The console, the site's folders and the services the commands use. */
    public function __construct(
        private Console $console,
        private FileRouter $router,
        private PageCache $cache,
        private Paths $paths,
        private Db $db,
    ) {}

    /**
     * Prepares a fresh checkout: .env with a signing key, storage, vendor assets, first editor.
     *
     * @throws RuntimeException if the signing key cannot be saved
     */
    #[ConsoleCommand(name: 'setup', description: 'Prepares a fresh checkout: .env with a signing key, storage, vendor assets, first editor')]
    public function setup(): void
    {
        $this->signingKey();
        $this->paths->ensureStorage();
        $this->console->writeln('  storage/{content,cache,uploads,logs} ok');
        $this->console->call('importmap:install');
        $this->firstEditor();
        $this->console->success('Done. Sign in: /_lapis/login');
    }

    /**
     * Writes a SIGNING_KEY into .env (created if missing), unless it has one.
     *
     * @throws RuntimeException if the file cannot be written
     */
    private function signingKey(): void
    {
        $env = $this->paths->root('.env');
        $hasEnv = is_file($env);
        $contents = $hasEnv ? (string) file_get_contents($env) : "ENVIRONMENT=local\n";
        $matched = 1 === preg_match('/^SIGNING_KEY=.+$/m', $contents);

        if ($matched) {
            $this->console->writeln('  .env ok');

            return;
        }

        $contents = rtrim((string) preg_replace('/^SIGNING_KEY=.*$\n?/m', replacement: '', subject: $contents)) . "\nSIGNING_KEY=" . base64_encode(random_bytes(32)) . "\n";
        Files::writePrivate($env, ltrim($contents));
        $this->console->success('.env: SIGNING_KEY created');
    }

    /** Without any user: creates the first one, or says how in a non-interactive shell. */
    private function firstEditor(): void
    {
        $users = (int) $this->db->value('SELECT COUNT(*) FROM users');

        if (0 !== $users) {
            return;
        }

        $interactive = $this->console->supportsPrompting();

        if (! $interactive) {
            $this->console->info('There is no editor yet: ./lapis user:create');

            return;
        }

        $this->console->info('There is no editor yet; let us create one.');
        $this->console->call('user:create');
    }

    /** Lists the routes derived from /pages. */
    #[ConsoleCommand(name: 'routes', description: 'Lists the routes derived from /pages')]
    public function routes(): void
    {
        foreach ($this->router->routes() as $route) {
            $files = array_filter([$route->file, ...array_values($route->variants)]);
            $label = implode(', ', array_map($this->relative(...), $files));
            $isRouteFile = RouteFile::is($route->file);
            $static = $route->isStatic();
            $loader = RouteFile::hasLoader($route->file);
            $kind = match (true) {
                $isRouteFile => '  (route file)',
                $static => '',
                $loader => '  (loader)',
                default => '  (needs a page record)',
            };
            $this->console->keyValue($route->pattern() . $kind . '  ' . self::methods($route->file, $isRouteFile), $label);
        }

        foreach (Files::glob($this->paths->pages('_types/*.php')) as $file) {
            $this->console->keyValue('type: ' . basename($file, suffix: '.php'), substr($file, strlen($this->paths->root) + 1));
        }

        $middleware = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->paths->pages(), FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($middleware as $file) {
            $other = $file->getFilename() !== PageMiddleware::FILE;

            if ($other) {
                continue;
            }

            $folder = trim(substr($file->getPath(), strlen($this->paths->pages())), characters: '/');
            $this->console->keyValue('middleware: /' . ('' === $folder ? '*' : "{$folder}/*"), substr($file->getPathname(), strlen($this->paths->root) + 1));
        }
    }

    /** The HTTP methods a page file answers, read from its attributes without running it. */
    // @mago-expect lint:no-boolean-flag-parameter whether the path is a route file, already known to the caller.
    private static function methods(?string $file, bool $isRouteFile): string
    {
        $names = null === $file ? [] : RouteFile::attributes($file);
        $methods = array_map(strtoupper(...), array_values(array_intersect(['Get', 'Post', 'Put', 'Patch', 'Delete', 'Query'], $names)));

        if (! $isRouteFile || [] === $methods && ! in_array('Method', $names, strict: true)) {
            $methods = array_values(array_unique(['GET', ...$methods])); // a template always renders on GET
        }

        if (in_array('Method', $names, strict: true)) {
            $methods[] = '#[Method]';
        }

        return implode(' ', $methods);
    }

    /** A file's path from the site's root. */
    private function relative(string $file): string
    {
        return str_starts_with($file, "{$this->paths->root}/") ? substr($file, strlen($this->paths->root) + 1) : $file;
    }

    /**
     * Clears page, loader (#[Cached]), route and view caches.
     *
     * @throws RuntimeException if the view cache cannot be written
     */
    #[ConsoleCommand(name: 'cache:clear', description: 'Clears page, loader (#[Cached]), route and view caches')]
    public function clearCache(): void
    {
        $this->cache->flush();
        get(LoaderCache::class)->flush();

        Files::deleteDirectory($this->paths->cache('tempest/cache'));
        new CompiledViews(internal_storage_path('views'))->clear();
        $this->console->success('Cache cleared.');
    }

    /** Publishes drafts whose scheduled time has come and hides expired pages (runs every minute with schedule:run). */
    #[Schedule(Every::MINUTE)]
    #[ConsoleCommand(name: 'publish:scheduled', description: 'Publishes drafts whose scheduled time has come and hides expired pages (runs every minute with schedule:run)')]
    public function publishScheduled(): void
    {
        $count = get(ScheduledPublishing::class)->runDue();
        $this->console->writeln($count > 0 ? "{$count} drafts published." : 'Nothing is scheduled for now.');
    }

    /** Maintenance mode: visitors get a 503 page, editors keep working. */
    #[ConsoleCommand(name: 'down', description: 'Maintenance mode: visitors get a 503 page, editors keep working')]
    public function down(?string $message = null, int $retry = 600): void
    {
        file_put_contents(
            $this->paths->storage(Maintenance::FLAG),
            json_encode(['message' => $message, 'retry' => $retry, 'since' => gmdate('c', now()->getTimestamp()->getSeconds())], JSON_UNESCAPED_UNICODE),
        );

        $this->console->success('Maintenance mode on. Editors still see the site. End it: ./lapis up');
    }

    /** Ends maintenance mode. */
    #[ConsoleCommand(name: 'up', description: 'Ends maintenance mode')]
    public function up(): void
    {
        $flag = $this->paths->storage(Maintenance::FLAG);

        $isFile = is_file($flag);

        if ($isFile) {
            unlink($flag);
        }

        $this->console->success('The site is available again.');
    }

    /** Links public/uploads to storage/uploads so the web server can serve uploads directly. */
    #[ConsoleCommand(name: 'storage:link', description: 'Links public/uploads to storage/uploads so the web server can serve uploads directly')]
    public function link(): void
    {
        $link = $this->paths->public('uploads');

        $exists = file_exists($link);

        if (! $exists) {
            symlink('../storage/uploads', $link);
        }

        $this->console->success('public/uploads → storage/uploads');
    }
}
