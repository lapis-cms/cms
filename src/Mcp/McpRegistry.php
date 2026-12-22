<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use Lapis\Events\McpRegistering;
use Lapis\Mcp\Tools\ContentTools;
use Lapis\Mcp\Tools\SchemaTools;
use Lapis\Mcp\Tools\SeoMediaTools;
use Lapis\Mcp\Tools\SiteTools;
use Tempest\Container\Singleton;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function json_encode;
use function Tempest\EventBus\event;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Collects all built-in Lapis MCP tools, resources, and prompts, then dispatches
 * `McpRegistering` so plugins and site code can add their own.
 *
 * @internal
 */
#[Singleton]
// @mago-expect lint:too-many-methods built-in MCP tool, resource, and prompt registry.
final readonly class McpRegistry
{
    /** Autowired built-in tool providers. */
    public function __construct(
        private SiteTools $site,
        private ContentTools $content,
        private SchemaTools $schema,
        private SeoMediaTools $seoMedia,
    ) {}

    /**
     * All registered tools (filtered to read-only tools when $readOnly is true).
     *
     * @return array<string, McpTool>
     */
    // @mago-expect lint:no-boolean-flag-parameter enforces read-only filtering consistently across tools/list and tools/call.
    public function tools(bool $readOnly = false): array
    {
        $tools = $this->collect()->tools;

        if (! $readOnly) {
            return $tools;
        }

        return array_filter($tools, static fn (McpTool $tool): bool => $tool->readOnly);
    }

    /**
     * All registered tools filtered for the given context (read-only and role abilities).
     *
     * @return array<string, McpTool>
     */
    public function toolsFor(McpContext $context): array
    {
        return array_filter(
            $this->collect()->tools,
            static fn (McpTool $tool): bool => (! $context->readOnly || $tool->readOnly) && (null === $tool->ability || $context->can($tool->ability)),
        );
    }

    /**
     * Lists all tool schemas visible to $context for `tools/list`.
     *
     * @return list<array<string, mixed>>
     */
    public function toolSchemasFor(McpContext $context): array
    {
        return array_values(array_map(
            /** @return array<string, mixed> */
            static fn (McpTool $tool): array => $tool->toSchema(),
            $this->toolsFor($context),
        ));
    }

    /** @return array<string, McpResource> */
    public function resources(): array
    {
        return $this->collect()->resources;
    }

    /** @return array<string, McpPrompt> */
    public function prompts(): array
    {
        return $this->collect()->prompts;
    }

    /** Builds a fresh registry snapshot including plugin/site listeners. */
    private function collect(): McpRegistering
    {
        $event = new McpRegistering();

        foreach ([...$this->site->tools(), ...$this->content->tools(), ...$this->schema->tools(), ...$this->seoMedia->tools()] as $tool) {
            $event->tool($tool);
        }

        foreach ($this->builtInResources() as $resource) {
            $event->resource($resource);
        }

        foreach ($this->builtInPrompts() as $prompt) {
            $event->prompt($prompt);
        }

        event($event);

        return $event;
    }

    /** @return list<McpResource> */
    private function builtInResources(): array
    {
        return [
            new McpResource(
                uri: 'lapis://site/overview',
                name: 'Site Overview',
                description: 'Lapis version, locales, enabled plugins, routes, sections, data tables, forms, and settings keys.',
                reader: fn (): string => self::json($this->site->overview()),
            ),
            new McpResource(
                uri: 'lapis://site/routes',
                name: 'Site Routes',
                description: 'All discovered file-based routes and page type variants.',
                reader: fn (): string => self::json($this->site->routeSummary()),
            ),
            new McpResource(
                uri: 'lapis://site/sections',
                name: 'Section Types',
                description: 'All <x-sections> section types in components/sections/ with labels and descriptions.',
                reader: fn (): string => self::json($this->schema->listSections()),
            ),
            new McpResource(
                uri: 'lapis://site/tables',
                name: 'Data Tables',
                description: 'All declared data tables and column definitions.',
                reader: fn (): string => self::json($this->schema->listTables()),
            ),
            new McpResource(
                uri: 'lapis://site/forms',
                name: 'Forms',
                description: 'All code-defined and visual Form Builder forms with fields and submission counts.',
                reader: fn (): string => self::json($this->schema->listForms()),
            ),
            new McpResource(
                uri: 'lapis://site/doctor',
                name: 'Doctor Report',
                description: 'Current Lapis doctor health diagnostic checks.',
                reader: fn (): string => self::json($this->site->doctorReport()),
            ),
        ];
    }

    /** @return list<McpPrompt> */
    private function builtInPrompts(): array
    {
        return [
            new McpPrompt(
                name: 'build-page',
                description: "Draft a new Lapis page using the site's existing sections and blocks, then run SEO & accessibility checks.",
                arguments: [
                    ['name' => 'topic', 'description' => 'What the page is about and its target audience.', 'required' => true],
                    ['name' => 'path', 'description' => 'URL path without leading slash (e.g. "services").', 'required' => true],
                    ['name' => 'locale', 'description' => 'Optional locale code on multilingual sites.', 'required' => false],
                ],
                builder: self::buildPagePrompt(...),
            ),
            new McpPrompt(
                name: 'audit-site',
                description: 'Run a full technical, SEO, accessibility, translation, and orphan-media audit of the site.',
                arguments: [],
                builder: self::auditSitePrompt(...),
            ),
            new McpPrompt(
                name: 'translate-missing',
                description: 'Find pages missing a translation or marked stale in a target locale, and prepare draft translations.',
                arguments: [
                    ['name' => 'target_locale', 'description' => 'Target locale code (e.g. en, de, hu).', 'required' => true],
                ],
                builder: self::translateMissingPrompt(...),
            ),
        ];
    }

    /**
     * Builds the `build-page` prompt messages.
     *
     * @param array<string, string> $args
     * @return list<array{role: 'user', content: array{type: 'text', text: string}}>
     */
    private static function buildPagePrompt(array $args): array
    {
        $topic = $args['topic'] ?? 'the requested topic';
        $path = $args['path'] ?? 'new-page';
        $locale = array_key_exists('locale', $args) ? $args['locale'] : '';
        $localeLine = '' === $locale ? '' : " in locale '{$locale}'";

        return [[
            'role' => 'user',
            'content' => [
                'type' => 'text',
                'text' =>
                    "Build a draft Lapis CMS page at path '{$path}'{$localeLine} about: {$topic}.\n\n"
                        . "1. Inspect site_overview and sections_list to see available routes, page types, and section components.\n"
                        . "2. Create the page in draft status with page_create (include a concise SEO title <= 60 chars and meta description <= 160 chars).\n"
                        . "3. Populate its blocks with block_save_draft (leaving live content untouched so an editor can review).\n"
                        . "4. Run page_check on '/{$path}' and summarize the draft ready for review.",
            ],
        ]];
    }

    /**
     * Builds the `audit-site` prompt messages.
     *
     * @return list<array{role: 'user', content: array{type: 'text', text: string}}>
     */
    private static function auditSitePrompt(): array
    {
        return [[
            'role' => 'user',
            'content' => [
                'type' => 'text',
                'text' =>
                    "Audit this Lapis CMS site thoroughly:\n"
                        . "1. Call site_overview and site_doctor.\n"
                        . "2. Call seo_overview and page_check on '/' (plus any key landing pages).\n"
                        . "3. Call translations_stale (if multilingual) and media_list with unused_only=true.\n"
                        . '4. Report prioritized, actionable findings grouped by critical / warning / cleanup.',
            ],
        ]];
    }

    /**
     * Builds the `translate-missing` prompt messages.
     *
     * @param array<string, string> $args
     * @return list<array{role: 'user', content: array{type: 'text', text: string}}>
     */
    private static function translateMissingPrompt(array $args): array
    {
        $target = $args['target_locale'] ?? 'en';

        return [[
            'role' => 'user',
            'content' => [
                'type' => 'text',
                'text' =>
                    "Review translations for target locale '{$target}':\n"
                        . "1. Call site_overview, pages_list (locale='all'), and translations_stale.\n"
                        . "2. Identify published source pages missing a '{$target}' version or marked stale.\n"
                        . '3. Propose or create draft translations with page_duplicate_locale and block_save_draft, preserving HTML and links, without publishing live.',
            ],
        ]];
    }

    /** Encodes structured data as readable UTF-8 JSON. */
    private static function json(mixed $data): string
    {
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
