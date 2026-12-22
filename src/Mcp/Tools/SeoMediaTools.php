<?php

declare(strict_types=1);

namespace Lapis\Mcp\Tools;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Content\MediaLibrary;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\Http\PageCache;
use Lapis\Locale\LocaleContext;
use Lapis\Mcp\McpArgs;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Lapis\Routing\FileRouter;
use Lapis\Routing\RouteFile;
use Lapis\Seo\AccessibilityChecker;
use Lapis\Seo\Redirects;
use Lapis\Seo\Sitemap;
use Lapis\Validation\ValueType;
use Lapis\View\PageRenderer;
use Throwable;

use function array_column;
use function array_map;
use function count;
use function mb_strlen;
use function trim;

/**
 * Built-in MCP tools for SEO audits, WCAG accessibility checks, redirects,
 * 404 logs, and media library inspection (including orphan detection).
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity SEO, WCAG accessibility, redirects, and media MCP tool provider.
final readonly class SeoMediaTools
{
    /** Autowired SEO, routing, rendering, and media services. */
    // @mago-expect lint:excessive-parameter-list autowired CMS services for SEO and media MCP tools.
    public function __construct(
        private Redirects $redirects,
        private Sitemap $sitemap,
        private Db $db,
        private AccessibilityChecker $accessibility,
        private FileRouter $router,
        private PageRenderer $renderer,
        private LocaleContext $locales,
        private PageRepository $pages,
        private MediaLibrary $media,
        private PageCache $cache,
        private AuditLog $audit,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'seo_overview',
                description: 'Returns duplicate page titles, configured redirects, recent 404 hits with suggested targets, and sitemap entry count.',
                properties: [],
                required: [],
                handler: $this->seoOverview(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'page_check',
                description: 'Renders a page and runs SEO metadata + WCAG accessibility & color contrast checks on it.',
                properties: [
                    'path' => ['type' => 'string', 'description' => 'URL path to check (e.g. "/", "/about", "/en/blog"). Defaults to "/".'],
                ],
                required: [],
                handler: $this->checkPage(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'redirect_add',
                description: 'Adds a 301 or 302 redirect (automatically collapses chains and flushes page cache).',
                properties: [
                    'from' => ['type' => 'string', 'description' => 'Old path to redirect from (e.g. "/old-page").'],
                    'to' => ['type' => 'string', 'description' => 'Destination path or https:// URL.'],
                    'status' => ['type' => 'integer', 'description' => 'HTTP status: 301 (default) or 302.'],
                ],
                required: ['from', 'to'],
                handler: $this->addRedirect(...),
                readOnly: false,
                idempotent: true,
                ability: 'redirects',
            ),
            new McpTool(
                name: 'media_list',
                description: 'Lists uploaded media files with usage counts; set unused_only=true to find orphaned uploads.',
                properties: [
                    'kind' => ['type' => 'string', 'description' => 'Optional filter: image or file.'],
                    'search' => ['type' => 'string', 'description' => 'Optional filename/alt text search query.'],
                    'unused_only' => ['type' => 'boolean', 'description' => 'Only return orphaned files with zero references (default false).'],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum files to return (1–200, default 50).'],
                ],
                required: [],
                handler: $this->listMedia(...),
                readOnly: true,
                idempotent: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException never: iterates configured locales
     */
    private function seoOverview(): array
    {
        $sitemapEntries = $this->sitemap->entries();
        $paths = array_column($sitemapEntries, 'path');

        return [
            'sitemap_count' => count($sitemapEntries),
            'duplicate_titles' => $this->db->all(
                "SELECT MIN(title) AS title, COUNT(*) AS count, {$this->db->groupConcat($this->db->concat("'/'", 'path'), ' ')} AS paths FROM pages
                 WHERE status = 'published' AND title != '' AND deleted_at IS NULL GROUP BY locale, LOWER(title) HAVING COUNT(*) > 1",
            ),
            'redirects' => $this->redirects->all(),
            'not_found' => array_map(
                /**
                 * @param array{path: string, hits: int, referrer: ?string, last_at: string} $row
                 * @return array{path: string, hits: int, referrer: ?string, last_at: string, suggestion: ?string}
                 */
                static fn (array $row): array => [...$row, 'suggestion' => Redirects::suggest($row['path'], $paths)],
                $this->redirects->notFound(),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when no route matches the path
     * @throws InvalidArgumentException never: stripPrefix only returns a configured locale
     */
    private function checkPage(array $args): array
    {
        $rawPath = McpArgs::optionalString($args, 'path') ?? '/';
        $rawPath = '' === trim($rawPath) ? '/' : trim($rawPath);
        ['locale' => $locale, 'path' => $innerPath] = $this->locales->stripPrefix($rawPath);

        return $this->locales->runInLocale(
            $locale,
            /**
             * @return array<string, mixed>
             * @throws McpException when no route matches the path
             */
            function () use ($rawPath, $locale, $innerPath): array {
                $page = $this->pages->findByPath($innerPath, $locale);
                $resolved = $this->router->resolve($innerPath);

                if (null === $resolved) {
                    throw McpException::tool("No route matches '{$rawPath}'.");
                }

                $a11y = [];
                $isRouteFile = RouteFile::is($resolved->template);

                if (! $isRouteFile) {
                    $file = $this->renderer->file($resolved);
                    $loader = $file->loader();

                    if (null === $loader) {
                        $html = $this->renderer->render($resolved, prepared: $file->prepared);
                        $a11y = $this->accessibility->analyze($html);
                    }
                }

                return [
                    'path' => $rawPath,
                    'locale' => $locale,
                    'seo' => self::seoSummary($page),
                    'accessibility' => $a11y,
                ];
            },
        );
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid redirect arguments
     */
    private function addRedirect(array $args, McpContext $ctx): array
    {
        $from = McpArgs::requiredString($args, 'from');
        $to = McpArgs::requiredString($args, 'to');
        $status = McpArgs::int($args, 'status', default: 301, min: 301, max: 302);

        try {
            $this->redirects->add($from, $to, $status);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->flush();
        $this->audit->record('mcp.redirect_add', "{$from} -> {$to}", detail: $ctx->auditDetail(['from' => $from, 'to' => $to, 'status' => $status]), userId: $ctx->userId);

        return ['from' => $from, 'to' => $to, 'status' => $status];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid media filter arguments
     */
    private function listMedia(array $args): array
    {
        $limit = McpArgs::int($args, 'limit', default: 50, min: 1, max: 200);
        $kind = McpArgs::optionalString($args, 'kind');
        $search = McpArgs::optionalString($args, 'search') ?? '';
        $unusedOnly = McpArgs::bool($args, 'unused_only', default: false);

        $items = $this->media->list($limit, $kind, $search);
        $usage = $this->media->usageCounts();
        $enriched = [];

        foreach ($items as $item) {
            $usageCount = $usage[$item['path']] ?? 0;

            if ($unusedOnly && 0 !== $usageCount) {
                continue;
            }

            $item['usage_count'] = $usageCount;
            $enriched[] = $item;
        }

        return ['count' => count($enriched), 'items' => $enriched];
    }

    /** @return array<string, mixed> */
    private static function seoSummary(?Page $page): array
    {
        if (null === $page) {
            return ['stored' => false, 'issues' => ['No stored page record yet (static template only).']];
        }

        $issues = [];
        $titleLen = mb_strlen($page->title);
        $descLen = mb_strlen($page->description);

        if (0 === $titleLen) {
            $issues[] = 'Missing page title.';
        }

        if ($titleLen > 60) {
            $issues[] = "Title is {$titleLen} characters (recommended <= 60).";
        }

        if (0 === $descLen) {
            $issues[] = 'Missing meta description.';
        }

        if ($descLen > 160) {
            $issues[] = "Meta description is {$descLen} characters (recommended <= 160).";
        }

        return [
            'stored' => true,
            'title' => $page->title,
            'title_length' => $titleLen,
            'description' => $page->description,
            'description_length' => $descLen,
            'status' => $page->status,
            'noindex' => ValueType::yes($page->meta('noindex')),
            'issues' => $issues,
        ];
    }
}
