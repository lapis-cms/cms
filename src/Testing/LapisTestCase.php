<?php

declare(strict_types=1);

namespace Lapis\Testing;

use DirectoryIterator;
use InvalidArgumentException;
use Laminas\Diactoros\UploadedFile;
use Lapis\Assets\HttpFetcher;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Content\BlockRepository;
use Lapis\Content\BlockTypes;
use Lapis\Content\MediaLibrary;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Data\Records;
use Lapis\Database\DatabaseFromEnv;
use Lapis\Database\Db;
use Lapis\Forms\SpamGuard;
use Lapis\Forms\Submissions;
use Lapis\Http\PageCache;
use Lapis\Kernel\Configuration;
use Lapis\Kernel\DiscoveryLocations;
use Lapis\Mail\MailStatus;
use Lapis\Media\ImageProcessor;
use Lapis\Media\Variants;
use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
use Lapis\Routing\FileRouter;
use Lapis\Settings\Settings;
use Lapis\Support\Files;
use Lapis\View\BlockView;
use Lapis\View\Cms;
use Lapis\View\EditorInjector;
use Override;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use RuntimeException;
use SensitiveParameter;
use Tempest\Container\GenericContainer;
use Tempest\Core\FrameworkKernel;
use Tempest\Database\Config\MysqlConfig;
use Tempest\Database\Config\PostgresConfig;
use Tempest\Database\Connection\Connection;
use Tempest\Framework\Testing\Http\TestResponseHelper;
use Tempest\Framework\Testing\IntegrationTest;
use Tempest\Http\Upload;
use Tempest\Mail\Mailer;
use Tempest\Mail\Testing\TestingMailer;

use function array_any;
use function array_filter;
use function array_key_exists;
use function array_map;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function class_exists;
use function constant;
use function copy;
use function defined;
use function dirname;
use function file_put_contents;
use function getcwd;
use function getimagesize;
use function getmypid;
use function html_entity_decode;
use function imagecreatetruecolor;
use function imagefilledrectangle;
use function imagejpeg;
use function imagepng;
use function imagewebp;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function md5;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function rawurldecode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function Tempest\env;
use function Tempest\Support\Filesystem\delete_directory;
use function tempnam;
use function time;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_PATH;
use const PREG_SET_ORDER;
use const UPLOAD_ERR_OK;

// Only defined where PHPUnit is installed (require-dev). On a live site Tempest's
// discovery scans this package too; without this guard it would fail on the
// missing parent class instead of skipping the file.
// @mago-expect lint:no-side-effects-with-declarations
$classExists = class_exists(TestCase::class);

if (! $classExists) {
    return;
}

/**
 * Base class for testing a Lapis site (or Lapis itself).
 *
 * @api
 *
 * Boots the site in $siteRoot (default: the current working directory)
 * on temporary storage. SQLite uses a fresh file. Server tests reset
 * the disposable database explicitly named in the test bootstrap.
 *
 *   final class BlogTest extends LapisTestCase
 *   {
 *       public function test_post_page(): void
 *       {
 *           $this->page('blog/first', 'First', type: 'post')->withBlocks(['body' => '<p>Hello</p>']);
 *
 *           $this->visit('/blog/first')->assertOk()->assertSee('Hello');
 *       }
 *   }
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the public base class of site tests: one small builder or assertion per need, as Tempest's IntegrationTest.
abstract class LapisTestCase extends IntegrationTest
{
    /** The site under test; null = current working directory. */
    protected ?string $siteRoot = null;

    /**
     * Run on a temporary copy of the site, for tests that write site files
     * (importmap.php, assets/vendor, public/). Vendor and storage are not copied.
     */
    protected bool $copySite = false;

    /** The test's own copy of the site's folders. */
    protected Paths $paths;

    /** The client of the editor API, made on first use. */
    private ?ApiClient $apiClient = null;

    /**
     * @throws RuntimeException|ContainerExceptionInterface the site cannot boot
     */
    #[Override]
    protected function setupKernel(): self
    {
        $root = rtrim($this->siteRoot ?? (string) getcwd(), characters: '/');
        $tmp = sys_get_temp_dir() . '/lapis-test-' . (int) getmypid() . '-' . bin2hex(random_bytes(4));

        // Tempest's own root is the composer project (for package discovery);
        // for a regular site that is the site itself.
        $this->root = self::composerRoot($root);

        if ($this->copySite) {
            self::copyDirectory($root, "{$tmp}/site");
            $root = "{$tmp}/site";
        }

        $this->paths = new Paths($root, storageRoot: "{$tmp}/storage");
        $this->paths->ensureStorage();
        // Shared between tests so Tempest's discovery cache can be reused.
        $this->internalStorage = sys_get_temp_dir() . '/lapis-test-tempest-' . md5($root);

        // Sessions are encrypted and Tempest reads .env on boot. Without one
        // (e.g. a package's own CI), write a testing .env with a throwaway key.
        $isFile = is_file("{$this->root}/.env");

        if (! $isFile) {
            Files::writePrivate("{$this->root}/.env", "ENVIRONMENT=local\nSIGNING_KEY=" . base64_encode(random_bytes(32)) . "\n");
        }

        $this->kernel = FrameworkKernel::boot(
            root: $this->root,
            discoveryLocations: DiscoveryLocations::of($this->paths, $this->root),
            internalStorage: $this->internalStorage,
        );
        $container = $this->kernel->container;
        $this->container = $container instanceof GenericContainer ? $container : throw new RuntimeException('Tempest booted without its GenericContainer.');

        // Check the effective configuration after dotenv has loaded. Reset and migrate exactly that database.
        $database = DatabaseFromEnv::config($this->paths);

        if ($database instanceof MysqlConfig || $database instanceof PostgresConfig) {
            TestDatabase::guard($database->database, defined('LAPIS_TEST_DATABASE') ? constant('LAPIS_TEST_DATABASE') : null, (string) env('ENVIRONMENT', default: 'local'));
            self::emptyServerDatabase($database);
        }

        Configuration::apply($this->container, $this->paths, $database);

        // The test process itself uses a lot of memory (PHPUnit); image checks
        // assume a web request's free memory. Tests that need less set it lower.
        ImageProcessor::$availableOverride = 256 * 1024 * 1024;

        // Tests never reach the network (webhooks, IndexNow, downloads); fakeHttp() sets answers.
        $this->container->singleton(HttpFetcher::class, new FakeHttpFetcher());

        return $this;
    }

    /**
     * On MySQL or PostgreSQL (DB_CONNECTION, e.g. from phpunit.mysql.xml or
     * phpunit.pgsql.xml) every test starts from an empty database, as it does
     * from an empty SQLite file. The database is DB_DATABASE (lapis_test).
     *
     * @throws \PDOException the server cannot be reached
     */
    private static function emptyServerDatabase(MysqlConfig|PostgresConfig $config): void
    {
        $name = $config->database;

        if ($config instanceof MysqlConfig) {
            $pdo = new PDO("mysql:host={$config->host};port={$config->port}", $config->username, $config->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);

            // Connections a failed test left open (its tearDown did not run).
            $open = $pdo->prepare('SELECT id FROM information_schema.processlist WHERE db = ? AND id <> CONNECTION_ID()');
            $open->execute([$name]);

            /** @var int|string $id */
            foreach ($open->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $pdo->exec('KILL ' . (int) $id);
            }

            $pdo->exec("DROP DATABASE IF EXISTS `{$name}`");
            $pdo->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

            return;
        }

        $connect = /** @throws \PDOException */ static fn (string $database): PDO => new PDO(
            "pgsql:host={$config->host};port={$config->port};dbname={$database}",
            $config->username,
            $config->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin = $connect('postgres');
        $exists = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $exists->execute([$name]);

        $missing = false === $exists->fetchColumn();

        if ($missing) {
            $admin->exec("CREATE DATABASE \"{$name}\"");
        }

        // Connections a failed test left open (its tearDown did not run).
        $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()')->execute([$name]);
        $connect($name)->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
    }

    /** Closes the database connection and removes the test's folders. */
    #[Override]
    protected function tearDown(): void
    {
        $tmp = dirname($this->paths->storage());
        $this->apiClient = null;
        ImageProcessor::$availableOverride = null;
        // One connection per test: closed, or a MySQL/PostgreSQL server runs out of them.
        $this->container->get(Connection::class)->close();

        parent::tearDown();

        self::removeDirectory($tmp);
    }

    // State builders -------------------------------------------------------

    /**
     * Creates (or returns) a published page record.
     *
     * @throws InvalidArgumentException never: uses the active locale
     */
    protected function page(string $path, string $title = '', string $type = 'page', string $status = 'published'): PageBuilder
    {
        $pages = $this->container->get(PageRepository::class);
        $page = $pages->findByPath(PageRepository::normalizePath($path)) ?? $pages->create(PageRepository::normalizePath($path), '' === $title ? $path : $title, $type, $status);

        return new PageBuilder($page, $pages, $this->container->get(BlockRepository::class));
    }

    /**
     * Records of a data table (data/{name}.php): $this->table('products')->create([...]).
     *
     * @throws InvalidArgumentException no such table
     */
    protected function table(string $name): Records
    {
        return $this->container->get(Cms::class)->data($name);
    }

    /**
     * Published global blocks (`<x-block global>`).
     *
     * @param array<string, mixed> $blocks name => text, or a link's ['href' => …, 'label' => …]
     */
    protected function globals(array $blocks): self
    {
        $repository = $this->container->get(BlockRepository::class);

        /** @var mixed $value */
        foreach ($blocks as $name => $value) {
            $repository->saveDraft(BlockRepository::GLOBAL, $name, is_array($value) ? 'link' : 'text', $value);
        }

        $repository->publish([BlockRepository::GLOBAL]);

        return $this;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @throws InvalidArgumentException never: uses the active locale
     */
    protected function settings(array $values): self
    {
        $this->container->get(Settings::class)->save($values);

        return $this;
    }

    /**
     * Stores a file in the media library as if an editor uploaded it.
     * Without $contents a 1×1 PNG is used.
     *
     * @return array{id: int, url: string, path: string, name: string, mime: string, size: int, width: ?int, height: ?int, alt: string, caption: string, focus: array{float, float}, created_at: string, updated_at: ?string}
     *
     * @throws RuntimeException|InvalidArgumentException the media library refuses the file
     */
    protected function upload(string $filename = 'image.png', ?string $contents = null): array
    {
        return $this->container->get(MediaLibrary::class)->store(self::makeUpload($filename, $contents));
    }

    /** A real image (GD) for upload tests: $this->upload('photo.jpg', self::image(1600, 1000)). */
    protected static function image(int $width, int $height, string $format = 'jpeg'): string
    {
        $image = imagecreatetruecolor($width, $height);

        // Four colored quarters, so crops are visible.
        foreach ([[0, 0, 0xc0_392b], [1, 0, 0x29_80b9], [0, 1, 0x27_ae60], [1, 1, 0xf1_c40f]] as [$x, $y, $color]) {
            imagefilledrectangle(
                $image,
                $x * intdiv($width, num2: 2),
                $y * intdiv($height, num2: 2),
                ($x + 1) * intdiv($width, num2: 2),
                ($y + 1) * intdiv($height, num2: 2),
                $color,
            );
        }

        ob_start();
        match ($format) {
            'png' => imagepng($image),
            'webp' => imagewebp($image),
            default => imagejpeg($image, file: null, quality: 90),
        };

        return (string) ob_get_clean();
    }

    /**
     * [width, height] of a stored variant (or upload), from its URL.
     *
     * @return array{int, int}
     */
    protected function variantSize(string $url): array
    {
        $file = $this->paths->uploads(rawurldecode(substr((string) parse_url($url, PHP_URL_PATH), strlen('/uploads/'))));
        $this->assertFileExists($file, "No file behind {$url}");
        $size = getimagesize($file);

        return false === $size ? [0, 0] : [$size[0], $size[1]];
    }

    /** The URL is an image variant of this size. */
    protected function assertVariant(string $url, int $width, int $height): self
    {
        $this->assertStringStartsWith('/uploads/' . Variants::DIR . '/', $url, 'Not a variant URL');
        $this->assertSame([$width, $height], $this->variantSize($url));

        return $this;
    }

    /**
     * Puts an uploaded image into an image block of a page (published).
     *
     * @param array{url: string, ...} $upload what upload() gave
     *
     * @throws InvalidArgumentException never: uses the active locale
     */
    protected function useImage(string $pagePath, string $block, array $upload, string $alt = ''): self
    {
        $this->page($pagePath)->withBlocks([$block => ['type' => 'image', 'value' => ['src' => $upload['url'], 'alt' => $alt]]]);

        return $this;
    }

    /**
     * The <img> of a block in a rendered page, as attributes.
     *
     * @return array<string, string>
     */
    protected function imageTag(TestResponseHelper $response, string $alt): array
    {
        $tags = [];
        preg_match_all('/<img\b[^>]*>/', self::body($response), $tags);

        foreach ($tags[0] ?? [] as $tag) {
            $m = [];
            preg_match_all('/([a-z-]+)(?:="([^"]*)")?/', substr($tag, offset: 4), $m, PREG_SET_ORDER);
            $attributes = [];

            foreach ($m as $attribute) {
                $attributes[$attribute[1] ?? ''] = html_entity_decode($attribute[2] ?? '', ENT_QUOTES);
            }

            if (($attributes['alt'] ?? null) === $alt) {
                return $attributes;
            }
        }

        $this->fail("No <img alt=\"{$alt}\"> on the page");
    }

    /** @throws RuntimeException|InvalidArgumentException no temporary file, or Diactoros refuses it */
    protected static function makeUpload(string $filename, ?string $contents = null): Upload
    {
        $contents ??= (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', strict: true);
        $tmp = tempnam(sys_get_temp_dir(), prefix: 'lapis-upload-');

        if (false === $tmp) {
            throw new RuntimeException('Cannot create a temporary file.');
        }

        file_put_contents($tmp, $contents);

        return new Upload(new UploadedFile($tmp, strlen($contents), UPLOAD_ERR_OK, $filename));
    }

    // Actors ---------------------------------------------------------------

    /**
     * Signs in a user (an admin unless a role is given): actingAsEditor(role: Role::Editor).
     *
     * @throws InvalidArgumentException
     */
    protected function actingAsEditor(string $email = 'editor@example.com', Role $role = Role::Admin): self
    {
        $auth = $this->container->get(Auth::class);
        $id = (int) (
            $this->container->get(Db::class)->value('SELECT id FROM users WHERE email = ?', [$email]) ?? $auth->createUser($email, bin2hex(random_bytes(8)), 'Test Editor', $role)
        );

        $auth->loginAs($id);

        return $this;
    }

    /** Signs out. */
    protected function asGuest(): self
    {
        $this->container->get(Auth::class)->logout();

        return $this;
    }

    /** Turns edit mode on (or off) for the signed-in editor. */
    protected function withEditMode(bool $on = true): self
    {
        $this->container->get(Auth::class)->setEditMode($on);

        return $this;
    }

    /**
     * Replaces network downloads (importmap:require) with canned responses.
     *
     * @param array<string, string> $responses URL pattern (fnmatch) => body
     */
    protected function fakeHttp(array $responses = []): FakeHttpFetcher
    {
        $fake = new FakeHttpFetcher($responses);
        $this->container->singleton(HttpFetcher::class, $fake);

        return $fake;
    }

    /**
     * Pretends e-mail is configured and catches outgoing mail:
     * $mail = $this->fakeMail(); … $mail->sent[0]->subject
     */
    protected function fakeMail(string $baseUri = 'https://example.test'): TestingMailer
    {
        $status = $this->container->get(MailStatus::class);
        $status->override = true;
        $status->baseUriOverride = $baseUri;

        $mailer = new TestingMailer();
        $this->container->singleton(Mailer::class, $mailer);

        return $mailer;
    }

    /**
     * The hidden fields of a form as a person sends them: an empty honeypot
     * and a time-trap token from $age seconds ago.
     *
     * @return array<string, string>
     */
    protected function formToken(int $age = 10): array
    {
        return [
            SpamGuard::STAMP => $this->container->get(SpamGuard::class)->token(time() - $age),
            SpamGuard::HONEYPOT => '',
        ];
    }

    // HTTP -----------------------------------------------------------------

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    protected function visit(string $uri, array $query = [], array $headers = []): TestResponseHelper
    {
        return $this->http->get($uri, $query, $headers);
    }

    /**
     * A request as htmx sends it, aimed at the element with id $target.
     *
     * @param array<string, mixed> $query
     */
    protected function htmx(string $uri, ?string $target = null, array $query = []): TestResponseHelper
    {
        return $this->http->get($uri, $query, array_filter(['HX-Request' => 'true', 'HX-Target' => $target]));
    }

    /** Posts the login form (as a browser would). */
    protected function attemptLogin(string $email, #[SensitiveParameter] string $password, string $redirect = '/'): TestResponseHelper
    {
        return $this->http->post(EditorInjector::PREFIX . '/login', ['email' => $email, 'password' => $password, 'redirect' => $redirect]);
    }

    /**
     * Submits a form (with a valid spam token and empty honeypot) as a visitor would.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $headers
     */
    protected function submitForm(string $formName, array $fields = [], string $from = '/', array $headers = []): TestResponseHelper
    {
        $referer = str_starts_with($from, 'http://') || str_starts_with($from, 'https://')
            ? $from
            : 'https://example.test/' . ltrim($from, characters: '/');

        return $this->http->post(
            '/_lapis/forms/' . rawurlencode($formName),
            [...$this->formToken(), ...$fields],
            headers: [
                'Host' => 'example.test',
                'Referer' => $referer,
                ...$headers,
            ],
        );
    }

    /** The editor API as the signed-in editor (token included). */
    protected function api(): ApiClient
    {
        return $this->apiClient ??= new ApiClient($this->http, $this->container->get(Auth::class));
    }

    /**
     * HTML of a block as a template would render it, e.g. a plugin block type:
     * $this->renderBlock('hours', [['days' => 'Monday', 'open' => '08:00', 'close' => '16:00']]).
     *
     * @param array<string, mixed> $attributes
     */
    protected function renderBlock(string $type, mixed $value, array $attributes = []): string
    {
        $kind = $this->container->get(BlockTypes::class)->forTemplate($type);
        $view = new BlockView('preview', $kind, 'global', null === $value ? null : $kind->clean($value), false, false, $attributes);

        return $view->open() . $view->html() . $view->close();
    }

    /** The plugin is configured and booted. */
    protected function assertPluginLoaded(string $name): self
    {
        $registry = $this->container->get(PluginRegistry::class);

        $this->assertArrayHasKey(
            $name,
            $registry->plugins,
            "Plugin {$name} is not loaded" . (array_key_exists($name, $registry->disabled) ? ' (disabled in lapis.config.php)' : ''),
        );

        return $this;
    }

    /**
     * The editor's initial state (lapis-state JSON) on a page, as the signed-in editor sees it.
     *
     * @return array<string, mixed>
     */
    protected function editorState(string $uri): array
    {
        $body = self::body($this->visit($uri));
        $m = [];

        $this->assertMatchesRegularExpression('#<script type="application/json" id="lapis-state">#', $body, 'No editor on the page');
        preg_match('#<script type="application/json" id="lapis-state">(.*?)</script>#s', $body, $m);
        // Asserted, not JSON_THROW_ON_ERROR: Mago 1.62 and 1.66 disagree on whether json_decode() needs @throws.
        /** @var mixed $state */
        $state = json_decode($m[1] ?? '', associative: true);
        $this->assertIsArray($state, 'The editor state is no JSON object');

        /** @var array<string, mixed> the editor's state is a JSON object */
        return $state;
    }

    // Assertions -----------------------------------------------------------

    /** The published (or, with $draft, the draft) value of a block. */
    protected function assertBlock(string $pagePath, string $name, mixed $expected, bool $draft = false): self
    {
        $this->assertSame($expected, $this->blockValue($pagePath, $name, $draft), "Block {$name} on /{$pagePath}");

        return $this;
    }

    /** The block's draft value on a page. */
    protected function assertDraft(string $pagePath, string $name, mixed $expected): self
    {
        $this->assertTrue($this->blocks()->hasDraft($this->scopeOf($pagePath), $name), "Block {$name} on /{$pagePath} has no draft");

        return $this->assertBlock($pagePath, $name, $expected, draft: true);
    }

    /** The block's published value on a page. */
    protected function assertPublished(string $pagePath, string $name, mixed $expected): self
    {
        $this->assertFalse($this->blocks()->hasDraft($this->scopeOf($pagePath), $name), "Block {$name} on /{$pagePath} still has a draft");

        return $this->assertBlock($pagePath, $name, $expected);
    }

    /** $template is relative to pages/, e.g. 'blog/[slug].php'. */
    protected function assertRouteResolves(string $path, string $template): self
    {
        $resolved = $this->container->get(FileRouter::class)->resolve($path);

        $this->assertNotNull($resolved, "/{$path} did not resolve");
        $this->assertSame($this->paths->pages($template), $resolved->template, "/{$path} resolved to another template");

        return $this;
    }

    /** No page or route answers the path. */
    protected function assertRouteMissing(string $path): self
    {
        $this->assertNull($this->container->get(FileRouter::class)->resolve($path), "/{$path} should not resolve");

        return $this;
    }

    /** Like assertSee(), but on the text with HTML entities decoded (Tempest escapes with htmlentities). */
    protected function assertSeeText(TestResponseHelper $response, string $text): self
    {
        $this->assertStringContainsString($text, self::text($response));

        return $this;
    }

    /** Like assertDontSee(), but on the text with HTML entities decoded. */
    protected function assertDontSeeText(TestResponseHelper $response, string $text): self
    {
        $this->assertStringNotContainsString($text, self::text($response));

        return $this;
    }

    /** The header is present and one of its values contains $part. */
    protected function assertHeaderContains(TestResponseHelper $response, string $name, string $part): self
    {
        $header = $response->response->getHeader($name);

        $this->assertNotNull($header, "Missing response header {$name}");
        $this->assertStringContainsString($part, implode(', ', array_map(strval(...), $header->values)), "Header {$name}");

        return $this;
    }

    /** The editor's script is on the page. */
    protected function assertSeeEditor(TestResponseHelper $response): self
    {
        $this->assertStringContainsString('id="lapis-state"', self::body($response), 'The editor is not on the page');

        return $this;
    }

    /** The editor's script is not on the page. */
    protected function assertDontSeeEditor(TestResponseHelper $response): self
    {
        $this->assertStringNotContainsString('id="lapis-state"', self::body($response), 'The editor is on the page');

        return $this;
    }

    /** The page is in the page cache. */
    protected function assertCached(string $path): self
    {
        $this->assertNotNull($this->container->get(PageCache::class)->get(trim($path, characters: '/')), "/{$path} is not in the page cache");

        return $this;
    }

    /** The page is not in the page cache. */
    protected function assertNotCached(string $path): self
    {
        $this->assertNull($this->container->get(PageCache::class)->get(trim($path, characters: '/')), "/{$path} is in the page cache");

        return $this;
    }

    /**
     * A submission for $formName was stored (and, when $matching is given, at least one matches every field => value).
     *
     * @param array<string, mixed>|null $matching
     */
    protected function assertFormSubmitted(string $formName, ?array $matching = null): self
    {
        $submissions = $this->container->get(Submissions::class)->list($formName, limit: 500);

        $this->assertNotEmpty($submissions, "Form '{$formName}' has no submissions.");

        if (null !== $matching && [] !== $matching) {
            $matched = array_any(
                $submissions,
                /** @param array{id: int, form: string, data: array<array-key, mixed>, created_at: string, read: bool} $submission */
                static fn (array $submission): bool => self::matchesArray($submission['data'], $matching),
            );

            $this->assertTrue($matched, "No submission for form '{$formName}' matched the expected fields.");
        }

        return $this;
    }

    /** No submission for $formName was stored. */
    protected function assertFormNotSubmitted(string $formName): self
    {
        $actual = $this->container->get(Submissions::class)->counts()[$formName]['total'] ?? 0;

        $this->assertSame(0, $actual, "Expected no submissions for form '{$formName}', found {$actual}.");

        return $this;
    }

    /** Exactly $expected submissions for $formName were stored. */
    protected function assertSubmissionCount(string $formName, int $expected): self
    {
        $actual = $this->container->get(Submissions::class)->counts()[$formName]['total'] ?? 0;

        $this->assertSame($expected, $actual, "Expected {$expected} submission(s) for form '{$formName}', found {$actual}.");

        return $this;
    }

    /**
     * At least one record in data table $table matches all column => value conditions.
     *
     * @param array<string, mixed> $where
     *
     * @throws InvalidArgumentException no such table or column
     */
    protected function assertRecordExists(string $table, array $where): self
    {
        $this->assertGreaterThan(0, $this->queryRecords($table, $where)->count(), "No record in table '{$table}' matched the given conditions.");

        return $this;
    }

    /**
     * No record in data table $table matches all column => value conditions.
     *
     * @param array<string, mixed> $where
     *
     * @throws InvalidArgumentException no such table or column
     */
    protected function assertRecordMissing(string $table, array $where): self
    {
        $this->assertSame(0, $this->queryRecords($table, $where)->count(), "Unexpected record found in table '{$table}' matching the given conditions.");

        return $this;
    }

    /**
     * Data table $table has exactly $expected records.
     *
     * @throws InvalidArgumentException no such table
     */
    protected function assertRecordCount(string $table, int $expected): self
    {
        $actual = $this->table($table)->count();

        $this->assertSame($expected, $actual, "Expected {$expected} record(s) in table '{$table}', found {$actual}.");

        return $this;
    }

    // Internals ------------------------------------------------------------

    /**
     * Builds a Records query filtered by all column => value conditions.
     *
     * @param array<string, mixed> $where
     *
     * @throws InvalidArgumentException no such table or column
     */
    private function queryRecords(string $table, array $where): Records
    {
        $query = $this->table($table);

        /** @var mixed $value */
        foreach ($where as $column => $value) {
            $query = $query->where($column, $value);
        }

        return $query;
    }

    /**
     * Whether $data contains every key => value pair in $expected (strict comparison).
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $expected
     *
     * @pure
     */
    private static function matchesArray(array $data, array $expected): bool
    {
        /** @var mixed $value */
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $data) || $data[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /** A fresh block repository, without the singleton's cached rows. */
    private function blocks(): BlockRepository
    {
        // Fresh instance: the singleton caches rows per request.
        return new BlockRepository($this->container->get(Db::class));
    }

    /** A block's value on a page, the draft or the published one. */
    private function blockValue(string $pagePath, string $name, bool $draft): mixed
    {
        return $this->blocks()->value($this->scopeOf($pagePath), $name, $draft);
    }

    /** The block scope of a page path (or the global scope). */
    private function scopeOf(string $pagePath): string
    {
        if (BlockRepository::GLOBAL === $pagePath) {
            return BlockRepository::GLOBAL;
        }

        $page = $this->container->get(PageRepository::class)->findByPath(PageRepository::normalizePath($pagePath));
        $this->assertInstanceOf(Page::class, $page, "No page record for /{$pagePath}");

        return $page->scope();
    }

    /** The body as text (a JSON body encoded). */
    private static function body(TestResponseHelper $response): string
    {
        $body = $response->body;

        return is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE);
    }

    /** The body as text, HTML entities decoded. */
    private static function text(TestResponseHelper $response): string
    {
        return html_entity_decode(self::body($response), ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
    }

    /** The nearest folder above $dir with composer.json and vendor, else the working directory. */
    private static function composerRoot(string $dir): string
    {
        for ($current = $dir; dirname($current) !== $current; $current = dirname($current)) {
            $isRoot = is_file("{$current}/composer.json") && is_dir("{$current}/vendor");

            if ($isRoot) {
                return $current;
            }
        }

        return (string) getcwd();
    }

    /** Copies a site folder, without vendor, node_modules, storage and .git. */
    private static function copyDirectory(string $from, string $to): void
    {
        $skip = ['vendor', 'node_modules', 'storage', '.git'];
        mkdir($to, permissions: 0o775, recursive: true);

        foreach (new DirectoryIterator($from) as $item) {
            $dot = $item->isDot();
            $fileName = $item->getFilename();
            $skipped = $dot || in_array($fileName, $skip, strict: true);

            if ($skipped) {
                continue;
            }

            $target = "{$to}/{$item->getFilename()}";
            $isDir = $item->isDir();
            $isDir ? self::copyDirectory($item->getPathname(), $target) : copy($item->getPathname(), $target);
        }
    }

    /** Removes a test folder (only one of ours). */
    private static function removeDirectory(string $dir): void
    {
        $isDir = is_dir($dir);
        $notOurs = ! $isDir || ! str_contains($dir, 'lapis-test-');

        if ($notOurs) {
            return;
        }

        delete_directory($dir);
    }
}
