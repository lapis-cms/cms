<?php

declare(strict_types=1);

namespace Lapis\Mcp\Tools;

use Lapis\Audit\AuditLog;
use Lapis\Console\Doctor;
use Lapis\Content\BlockRepository;
use Lapis\Data\DataRegistry;
use Lapis\Forms\FormRegistry;
use Lapis\Http\PageCache;
use Lapis\Lapis;
use Lapis\LapisConfig;
use Lapis\Mcp\McpArgs;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Lapis\Plugins\PluginRegistry;
use Lapis\Routing\FileRoute;
use Lapis\Routing\FileRouter;
use Lapis\Sections\SectionRegistry;
use Lapis\Settings\Field;
use Lapis\Settings\Settings;
use Throwable;

use function array_keys;
use function array_map;
use function count;
use function implode;

/**
 * Built-in MCP tools for site overview, doctor diagnostics, settings, cache,
 * and audit log inspection.
 *
 * @internal
 */
final readonly class SiteTools
{
    /** Autowired site services. */
    // @mago-expect lint:excessive-parameter-list autowired CMS services for site-level MCP tools.
    public function __construct(
        private LapisConfig $config,
        private Doctor $doctor,
        private Settings $settings,
        private PageCache $cache,
        private AuditLog $audit,
        private FileRouter $router,
        private PluginRegistry $plugins,
        private SectionRegistry $sections,
        private DataRegistry $data,
        private FormRegistry $forms,
        private BlockRepository $blocks,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'site_overview',
                description: 'Returns a high-level map of the Lapis site: version, locales, enabled plugins, routes, page types, section types, data tables, forms, settings keys, and pending draft count.',
                properties: [],
                required: [],
                handler: $this->overview(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'site_doctor',
                description: 'Runs Lapis doctor health diagnostics (PHP, extensions, database, storage, mail, backups, updates, plugin checks).',
                properties: [],
                required: [],
                handler: $this->doctorReport(...),
                readOnly: true,
                idempotent: true,
                ability: 'settings',
            ),
            new McpTool(
                name: 'site_settings',
                description: 'Reads global site settings (optionally for a specific locale on multilingual sites).',
                properties: [
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code (e.g. en, hu). Defaults to the active/default locale.'],
                ],
                required: [],
                handler: $this->readSettings(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'settings_save',
                description: 'Updates one or more declared global site settings and flushes the page cache.',
                properties: [
                    'values' => ['type' => 'object', 'description' => 'Map of setting key => new value.'],
                    'locale' => ['type' => 'string', 'description' => 'Optional locale code for localized settings.'],
                ],
                required: ['values'],
                handler: $this->saveSettings(...),
                readOnly: false,
                idempotent: true,
                ability: 'settings',
            ),
            new McpTool(
                name: 'cache_flush',
                description: 'Flushes the Lapis page cache (entire cache, or only entries matching the given cache tags).',
                properties: [
                    'tags' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Optional cache tags to invalidate (e.g. ["data:products"]). Omit to flush everything.',
                    ],
                ],
                required: [],
                handler: $this->flushCache(...),
                readOnly: false,
                idempotent: true,
                ability: 'settings',
            ),
            new McpTool(
                name: 'audit_log',
                description: 'Lists recent audit log entries (who published, edited, or changed pages, data, settings, or MCP actions).',
                properties: [
                    'action' => ['type' => 'string', 'description' => 'Optional action prefix/name filter (e.g. published, page.created, mcp.block_save_draft).'],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum rows to return (1–200, default 30).'],
                ],
                required: [],
                handler: $this->listAuditLog(...),
                readOnly: true,
                idempotent: true,
                ability: 'log',
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        return [
            'lapis_version' => Lapis::VERSION,
            'locale' => $this->config->locale,
            'locales' => $this->config->activeLocales(),
            'multilingual' => $this->config->isMultilingual(),
            'link_translations' => $this->config->linkTranslations,
            'require_approval' => $this->config->requireApproval,
            'page_cache_enabled' => $this->cache->enabled(),
            'pending_drafts' => $this->blocks->pendingCount(),
            'plugins' => array_keys($this->plugins->plugins),
            'page_types' => $this->router->pageTypes(),
            'routes' => $this->routeSummary(),
            'sections' => $this->sections->names(),
            'data_tables' => array_keys($this->data->all()),
            'forms' => array_keys($this->forms->all()),
            'settings_keys' => array_keys($this->settings->fields()),
        ];
    }

    /** @return array{ok: bool, counts: array{ok: int, warn: int, fail: int, info: int}, checks: list<array{status: string, label: string, detail: string}>} */
    public function doctorReport(): array
    {
        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0];
        $items = [];

        foreach ($this->doctor->checks() as [$status, $label, $detail]) {
            $counts[$status]++;
            $items[] = ['status' => $status, 'label' => $label, 'detail' => $detail];
        }

        return [
            'ok' => 0 === $counts['fail'],
            'counts' => $counts,
            'checks' => $items,
        ];
    }

    /** @return list<array{pattern: string, static: bool, variants: list<string>}> */
    public function routeSummary(): array
    {
        return array_map(
            /** @return array{pattern: string, static: bool, variants: list<string>} */
            static fn (FileRoute $route): array => [
                'pattern' => $route->pattern(),
                'static' => $route->isStatic(),
                'variants' => array_keys($route->variants),
            ],
            $this->router->routes(),
        );
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on unknown locale
     */
    private function readSettings(array $args): array
    {
        $locale = McpArgs::optionalString($args, 'locale');

        if (null !== $locale && ! $this->config->hasLocale($locale)) {
            throw McpException::tool("Unknown locale '{$locale}'.");
        }

        return [
            'locale' => $locale ?? $this->config->locale,
            'values' => $this->settings->all($locale),
            'fields' => array_map(
                /** @return array{type: string, label: string, translatable: bool} */
                static fn (Field $field): array => [
                    'type' => $field->type,
                    'label' => $field->label,
                    'translatable' => $field->translatable,
                ],
                $this->settings->fields(),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid values or locale
     */
    private function saveSettings(array $args, McpContext $ctx): array
    {
        $values = McpArgs::map($args, 'values');

        if ([] === $values) {
            throw McpException::tool("Argument 'values' must be a non-empty object.");
        }

        $locale = McpArgs::optionalString($args, 'locale');

        if (null !== $locale && ! $this->config->hasLocale($locale)) {
            throw McpException::tool("Unknown locale '{$locale}'.");
        }

        try {
            $this->settings->save($values, $locale);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->flush();
        $keys = array_keys($values);
        $this->audit->record('mcp.settings_save', implode(', ', $keys), detail: $ctx->auditDetail(['keys' => $keys, 'locale' => $locale]), userId: $ctx->userId);

        return ['saved' => $keys, 'locale' => $locale ?? $this->config->locale];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid tag list
     */
    private function flushCache(array $args, McpContext $ctx): array
    {
        $tags = McpArgs::stringList($args, 'tags');

        if ([] === $tags) {
            $this->cache->flush();
            $this->audit->record('mcp.cache_flush', 'all', detail: $ctx->auditDetail(), userId: $ctx->userId);

            return ['flushed' => 'all'];
        }

        $this->cache->invalidateTag(...$tags);
        $this->audit->record('mcp.cache_flush', implode(', ', $tags), detail: $ctx->auditDetail(['tags' => $tags, 'count' => count($tags)]), userId: $ctx->userId);

        return ['flushed' => 'tags', 'tags' => $tags];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{items: list<array<string, mixed>>, total: int}
     * @throws McpException on invalid filter arguments
     */
    private function listAuditLog(array $args): array
    {
        return $this->audit->list(
            action: McpArgs::optionalString($args, 'action'),
            limit: McpArgs::int($args, 'limit', default: 30, min: 1, max: 200),
        );
    }
}
