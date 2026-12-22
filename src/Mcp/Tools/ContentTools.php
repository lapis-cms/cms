<?php

declare(strict_types=1);

namespace Lapis\Mcp\Tools;

use Lapis\Audit\AuditLog;
use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Http\PageCache;
use Lapis\LapisConfig;
use Lapis\Mcp\McpArgs;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Throwable;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function is_string;

/**
 * Built-in MCP tools for managing pages, blocks (draft-first), publishing,
 * trash, content search, and multilingual translations.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods,cyclomatic-complexity cohesive page/block/translation tool provider for MCP.
final readonly class ContentTools
{
    /** Autowired content services. */
    public function __construct(
        private PageRepository $pages,
        private BlockRepository $blocks,
        private LapisConfig $config,
        private PageCache $cache,
        private AuditLog $audit,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        return [...$this->readTools(), ...$this->pageWriteTools(), ...$this->blockWriteTools()];
    }

    /** @return list<McpTool> */
    private function readTools(): array
    {
        return [
            new McpTool(
                name: 'pages_list',
                description: 'Lists pages with optional filters for locale, status, page type, parent path prefix, or trash.',
                properties: [
                    'locale' => ['type' => 'string', 'description' => "Locale code or 'all'. Defaults to all locales."],
                    'type' => ['type' => 'string', 'description' => 'Optional page type filter (e.g. page, post).'],
                    'under' => ['type' => 'string', 'description' => 'Optional path prefix filter (e.g. blog).'],
                    'include_drafts' => ['type' => 'boolean', 'description' => 'Include draft pages (default true).'],
                    'include_trashed' => ['type' => 'boolean', 'description' => 'Also include soft-deleted pages in Trash (default false).'],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum pages to return (1–200, default 100).'],
                ],
                required: [],
                handler: $this->listPages(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'pages_search',
                description: 'Searches across page titles, descriptions, and block content (published + draft) with matching snippets.',
                properties: [
                    'query' => ['type' => 'string', 'description' => 'Search query text.'],
                    'locale' => ['type' => 'string', 'description' => "Optional locale code or 'all'."],
                    'status' => ['type' => 'string', 'description' => 'Optional status filter: published or draft.'],
                ],
                required: ['query'],
                handler: $this->searchPages(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'page_get',
                description: 'Reads a single page by id or path (+ optional locale), including all its blocks (published and draft values), linked translations, and staleness status.',
                properties: [
                    'id' => ['type' => 'integer', 'description' => 'Page numeric ID.'],
                    'path' => ['type' => 'string', 'description' => 'Page path (e.g. "", "about", "blog/hello").'],
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code when looking up by path.'],
                ],
                required: [],
                handler: $this->getPage(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'blocks_pending',
                description: 'Lists all unpublished block drafts across the site.',
                properties: [],
                required: [],
                handler: $this->pendingBlocks(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'translations_stale',
                description: 'Lists translations that are outdated compared to their source-language counterpart.',
                properties: [
                    'group' => ['type' => 'string', 'description' => 'Optional translation group UUID to narrow to one page family.'],
                ],
                required: [],
                handler: $this->staleTranslations(...),
                readOnly: true,
                idempotent: true,
            ),
        ];
    }

    /** @return list<McpTool> */
    private function pageWriteTools(): array
    {
        return [
            new McpTool(
                name: 'page_create',
                description: 'Creates a new page record (defaults to status="draft" so a human can review before publishing).',
                properties: [
                    'path' => ['type' => 'string', 'description' => 'URL path without leading slash (e.g. "services", "blog/launch").'],
                    'title' => ['type' => 'string', 'description' => 'Page title.'],
                    'type' => ['type' => 'string', 'description' => 'Page type (default "page").'],
                    'status' => ['type' => 'string', 'description' => '"draft" (default) or "published".'],
                    'description' => ['type' => 'string', 'description' => 'Optional meta description.'],
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code for multilingual sites.'],
                ],
                required: ['path', 'title'],
                handler: $this->createPage(...),
                readOnly: false,
            ),
            new McpTool(
                name: 'page_update',
                description: 'Updates a page title, description, path, status (draft/published), meta fields, or scheduled unpublish timestamp.',
                properties: [
                    'id' => ['type' => 'integer', 'description' => 'Page ID (or provide path + optional locale).'],
                    'path' => ['type' => 'string', 'description' => 'Current page path (when id is omitted).'],
                    'locale' => ['type' => 'string', 'description' => 'Locale code (when looking up by path).'],
                    'changes' => ['type' => 'object', 'description' => 'Fields to update: title, description, path, status, type, meta, sort, unpublish_at.'],
                ],
                required: ['changes'],
                handler: $this->updatePage(...),
                readOnly: false,
                idempotent: true,
            ),
            new McpTool(
                name: 'page_duplicate_locale',
                description: 'Creates a draft translation of an existing page in another configured locale, copying its blocks into draft.',
                properties: [
                    'id' => ['type' => 'integer', 'description' => 'Source page ID (or provide path + optional locale).'],
                    'path' => ['type' => 'string', 'description' => 'Source page path (when id is omitted).'],
                    'locale' => ['type' => 'string', 'description' => 'Source locale code.'],
                    'target_locale' => ['type' => 'string', 'description' => 'Target locale code (must be configured in lapis.config.php).'],
                    'target_path' => ['type' => 'string', 'description' => 'Optional localized URL path for the new page.'],
                    'target_title' => ['type' => 'string', 'description' => 'Optional translated title for the new page.'],
                    'copy_blocks' => ['type' => 'boolean', 'description' => 'Copy blocks into the new draft (default true).'],
                ],
                required: ['target_locale'],
                handler: $this->duplicateToLocale(...),
                readOnly: false,
            ),
            new McpTool(
                name: 'page_trash',
                description: 'Moves a page into the Trash (reversible with page_restore).',
                properties: [
                    'id' => ['type' => 'integer', 'description' => 'Page ID (or provide path + optional locale).'],
                    'path' => ['type' => 'string', 'description' => 'Page path.'],
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code.'],
                ],
                required: [],
                handler: $this->trashPage(...),
                readOnly: false,
                destructive: true,
            ),
            new McpTool(
                name: 'page_restore',
                description: 'Restores a previously trashed page back to draft status.',
                properties: [
                    'id' => ['type' => 'integer', 'description' => 'Trashed page ID (or provide path + optional locale).'],
                    'path' => ['type' => 'string', 'description' => 'Trashed page path.'],
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code.'],
                ],
                required: [],
                handler: $this->restorePage(...),
                readOnly: false,
                idempotent: true,
            ),
        ];
    }

    /** @return list<McpTool> */
    private function blockWriteTools(): array
    {
        return [
            new McpTool(
                name: 'block_save_draft',
                description: 'Saves a block draft (text, richtext, image, link, repeat, sections, or custom block type) without changing the live published version.',
                properties: [
                    'scope' => ['type' => 'string', 'description' => 'Block scope: "page:<id>" for a page, "global" or "global:<locale>" for global blocks.'],
                    'name' => ['type' => 'string', 'description' => 'Block name (e.g. "title", "body", "body.<sectionId>.heading").'],
                    'type' => ['type' => 'string', 'description' => 'Block type (text, richtext, image, link, repeat, sections, or plugin block type).'],
                    'value' => ['description' => 'Block value (string for text/richtext, object/array for link/image/repeat/sections).'],
                ],
                required: ['scope', 'name', 'type', 'value'],
                handler: $this->saveBlockDraft(...),
                readOnly: false,
                idempotent: true,
            ),
            new McpTool(
                name: 'block_publish',
                description: 'Publishes pending block drafts (for specific scopes such as ["page:4"] or all pending drafts when scopes is omitted) and flushes page cache.',
                properties: [
                    'scopes' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Optional list of scopes to publish (e.g. ["page:1", "global"]). Omit to publish all pending drafts.',
                    ],
                ],
                required: [],
                handler: $this->publishBlocks(...),
                readOnly: false,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid filter arguments
     */
    private function listPages(array $args): array
    {
        $locale = McpArgs::optionalString($args, 'locale');
        $includeDrafts = McpArgs::bool($args, 'include_drafts', default: true);
        $includeTrashed = McpArgs::bool($args, 'include_trashed', default: false);
        $limit = McpArgs::int($args, 'limit', default: 100, min: 1, max: 200);

        $pages = $this->pages->query(
            under: McpArgs::optionalString($args, 'under'),
            type: McpArgs::optionalString($args, 'type'),
            includeDrafts: $includeDrafts,
            limit: $limit,
            locale: $locale ?? 'all',
        );

        $result = [
            'count' => count($pages),
            'pages' => array_map(self::serializePage(...), $pages),
        ];

        if ($includeTrashed) {
            $trashed = $this->pages->trashed('all' === $locale ? null : $locale);
            $result['trashed'] = array_map(self::serializePage(...), $trashed);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid search parameters
     */
    private function searchPages(array $args): array
    {
        $results = $this->pages->search(
            McpArgs::requiredString($args, 'query'),
            McpArgs::optionalString($args, 'locale'),
            McpArgs::optionalString($args, 'status'),
        );

        return ['count' => count($results), 'items' => $results];
    }

    /** @return array{count: int, items: list<array<string, mixed>>} */
    private function pendingBlocks(): array
    {
        return [
            'count' => $this->blocks->pendingCount(),
            'items' => $this->blocks->pendingWithValues(),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{items: array<int, array{stale: bool, sourceUpdatedAt: ?int}>}
     * @throws McpException on invalid group argument
     */
    private function staleTranslations(array $args): array
    {
        return ['items' => $this->pages->staleness(McpArgs::optionalString($args, 'group'))];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when the page cannot be found
     */
    private function getPage(array $args): array
    {
        $page = $this->resolvePage($args);
        $scope = $page->scope();
        $blocksByScope = $this->pages->blocksForScopes([$scope]);
        $translations = $this->pages->translations($page);
        $staleness = null === $page->translationGroup ? [] : $this->pages->staleness($page->translationGroup);

        return [
            'page' => self::serializePage($page),
            'scope' => $scope,
            'blocks' => $blocksByScope[$scope] ?? [],
            'translations' => array_map(self::serializePage(...), array_values($translations)),
            'staleness' => $staleness,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on validation or path conflict errors
     */
    private function createPage(array $args, McpContext $ctx): array
    {
        $path = McpArgs::optionalString($args, 'path') ?? '';
        $title = McpArgs::requiredString($args, 'title');
        $type = McpArgs::optionalString($args, 'type') ?? 'page';
        $status = McpArgs::optionalString($args, 'status') ?? 'draft';
        $description = McpArgs::optionalString($args, 'description') ?? '';
        $locale = McpArgs::optionalString($args, 'locale');

        if ('published' === $status && $this->config->requireApproval && $ctx->isEditor()) {
            throw McpException::tool('Approval workflow is enabled: editors must create pages in draft status for admin review.');
        }

        try {
            $page = $this->pages->create($path, $title, $type, $status, $description, locale: $locale);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->audit->record(
            'mcp.page_create',
            $page->title,
            $page->url(),
            $ctx->auditDetail(['page_id' => $page->id, 'locale' => $page->locale, 'status' => $page->status]),
            $ctx->userId,
        );

        return ['page' => self::serializePage($page), 'scope' => $page->scope()];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on missing page or invalid changes
     */
    private function updatePage(array $args, McpContext $ctx): array
    {
        $page = $this->resolvePage($args);
        $typed = self::extractPageChanges(McpArgs::map($args, 'changes'));

        if ([] === $typed) {
            throw McpException::tool("Argument 'changes' must contain at least one valid field (title, description, path, status, type, meta, sort, unpublish_at).");
        }

        if ('published' === ($typed['status'] ?? null) && $this->config->requireApproval && $ctx->isEditor()) {
            throw McpException::tool('Approval workflow is enabled: editors cannot publish pages directly without admin approval.');
        }

        try {
            $updated = $this->pages->update($page, $typed);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->flush();
        $this->audit->record('mcp.page_update', $updated->title, $updated->url(), $ctx->auditDetail(['page_id' => $updated->id, 'fields' => array_keys($typed)]), $ctx->userId);

        return ['page' => self::serializePage($updated), 'scope' => $updated->scope()];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid locale or missing source page
     */
    private function duplicateToLocale(array $args, McpContext $ctx): array
    {
        $source = $this->resolvePage($args);
        $targetLocale = McpArgs::requiredString($args, 'target_locale');

        if (! $this->config->hasLocale($targetLocale)) {
            throw McpException::tool("Unknown target locale '{$targetLocale}'.");
        }

        try {
            $created = $this->pages->duplicateToLocale(
                $source,
                $targetLocale,
                McpArgs::optionalString($args, 'target_path'),
                McpArgs::optionalString($args, 'target_title'),
                McpArgs::bool($args, 'copy_blocks', default: true),
            );
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->audit->record(
            'mcp.page_duplicate_locale',
            $created->title,
            $created->url(),
            $ctx->auditDetail(['source_id' => $source->id, 'target_id' => $created->id, 'target_locale' => $targetLocale]),
            $ctx->userId,
        );

        return ['page' => self::serializePage($created), 'scope' => $created->scope()];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when the page cannot be trashed
     */
    private function trashPage(array $args, McpContext $ctx): array
    {
        $page = $this->resolvePage($args);

        try {
            $trashed = $this->pages->trash($page, deletedBy: $ctx->userId);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->flush();
        $this->audit->record('mcp.page_trash', $trashed->title, $trashed->url(), $ctx->auditDetail(['page_id' => $trashed->id]), $ctx->userId);

        return ['page' => self::serializePage($trashed)];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when the trashed page is missing
     */
    private function restorePage(array $args, McpContext $ctx): array
    {
        $page = $this->resolveTrashedPage($args);

        try {
            $restored = $this->pages->restore($page);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->audit->record('mcp.page_restore', $restored->title, $restored->url(), $ctx->auditDetail(['page_id' => $restored->id]), $ctx->userId);

        return ['page' => self::serializePage($restored)];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid block arguments
     */
    private function saveBlockDraft(array $args, McpContext $ctx): array
    {
        $scope = McpArgs::requiredString($args, 'scope');
        $name = McpArgs::requiredString($args, 'name');
        $type = McpArgs::requiredString($args, 'type');

        if (! array_key_exists('value', $args)) {
            throw McpException::tool("Missing required argument 'value'.");
        }

        try {
            $version = $this->blocks->saveDraft($scope, $name, $type, $args['value'], $ctx->userId);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->audit->record(
            'mcp.block_save_draft',
            "{$scope} / {$name}",
            detail: $ctx->auditDetail(['scope' => $scope, 'name' => $name, 'type' => $type, 'version' => $version]),
            userId: $ctx->userId,
        );

        return ['scope' => $scope, 'name' => $name, 'type' => $type, 'version' => $version, 'draft' => true];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid scopes list
     */
    private function publishBlocks(array $args, McpContext $ctx): array
    {
        if ($this->config->requireApproval && $ctx->isEditor()) {
            throw McpException::tool('Approval workflow is enabled: drafts are saved and must be approved by an administrator before publishing.');
        }

        $scopes = McpArgs::stringList($args, 'scopes');
        $targetScopes = [] === $scopes ? null : $scopes;
        $published = $this->blocks->publish($targetScopes, $ctx->userId);
        $this->cache->flush();
        $this->audit->record('mcp.block_publish', "{$published} block(s)", detail: $ctx->auditDetail(['scopes' => $targetScopes, 'count' => $published]), userId: $ctx->userId);

        return ['published' => $published, 'scopes' => $targetScopes ?? 'all'];
    }

    /**
     * Resolves an active page by numeric `id` or `path` (+ optional `locale`).
     *
     * @param array<string, mixed> $args
     * @throws McpException when neither identifier is given or the page is missing
     */
    private function resolvePage(array $args): Page
    {
        if (array_key_exists('id', $args) && null !== $args['id']) {
            return $this->pages->find(McpArgs::requiredInt($args, 'id')) ?? throw McpException::tool('Page not found.');
        }

        if (array_key_exists('path', $args) && is_string($args['path'])) {
            return $this->pages->findByPath($args['path'], McpArgs::optionalString($args, 'locale')) ?? throw McpException::tool('Page not found.');
        }

        throw McpException::tool("Provide either 'id' or 'path'.");
    }

    /**
     * Resolves a trashed page by numeric `id` or `path` (+ optional `locale`).
     *
     * @param array<string, mixed> $args
     * @throws McpException when the trashed page cannot be found
     */
    private function resolveTrashedPage(array $args): Page
    {
        if (array_key_exists('id', $args) && null !== $args['id']) {
            return $this->pages->findTrashed(McpArgs::requiredInt($args, 'id')) ?? throw McpException::tool('Trashed page not found.');
        }

        if (array_key_exists('path', $args) && is_string($args['path'])) {
            return $this->pages->findTrashedByPath($args['path'], McpArgs::optionalString($args, 'locale')) ?? throw McpException::tool('Trashed page not found.');
        }

        throw McpException::tool("Provide either 'id' or 'path' to restore a trashed page.");
    }

    /**
     * Filters and narrows raw MCP `changes` into the typed array accepted by `PageRepository::update()`.
     *
     * @param array<string, mixed> $raw
     * @return array{title?: string, description?: string, path?: string, status?: string, type?: string, sort?: int, meta?: array<array-key, mixed>, unpublish_at?: ?int}
     * @throws McpException on invalid field value types
     */
    private static function extractPageChanges(array $raw): array
    {
        $typed = [];

        foreach (['title', 'description', 'path', 'status', 'type'] as $key) {
            if (! array_key_exists($key, $raw)) {
                continue;
            }

            $val = McpArgs::optionalString($raw, $key);

            if (null !== $val) {
                $typed[$key] = $val;
            }
        }

        if (array_key_exists('sort', $raw)) {
            $typed['sort'] = McpArgs::requiredInt($raw, 'sort');
        }

        if (array_key_exists('meta', $raw)) {
            $typed['meta'] = McpArgs::map($raw, 'meta');
        }

        if (array_key_exists('unpublish_at', $raw)) {
            $typed['unpublish_at'] = null === $raw['unpublish_at'] ? null : McpArgs::requiredInt($raw, 'unpublish_at');
        }

        return $typed;
    }

    /** @return array<string, mixed> */
    private static function serializePage(Page $page): array
    {
        $data = $page->jsonSerialize();
        $data['url'] = $page->url();

        return $data;
    }
}
